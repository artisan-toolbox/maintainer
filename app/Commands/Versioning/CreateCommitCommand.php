<?php

namespace App\Commands\Versioning;

use App\Support\Ai\AiConsoleProgress;
use App\Support\Ai\CommitMessageGenerator;
use App\Support\Ai\ConfiguredAiProvider;
use App\Support\Configuration\MaintainerConfiguration;
use App\Support\Git\CommitMessageMode;
use App\Support\Git\CommitMessageReviewer;
use App\Support\Git\CommitWorkflowPrompts;
use App\Support\Git\GitCommitRepository;
use App\Support\Git\GitFileSelector;
use App\Support\Git\ReleaseBranch;
use App\Support\ProjectPath;
use App\Support\Release\GitHubReleaseWorkflow;
use App\Support\Release\PreparedReleaseStore;
use App\Support\Release\ReleaseCommit;
use App\Support\Release\ReleaseGitRepository;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use LaravelZero\Framework\Commands\Command;
use Symfony\Component\Console\Input\InputOption;
use Throwable;

use function Laravel\Prompts\note;
use function Laravel\Prompts\pause;
use function Laravel\Prompts\spin;
use function Laravel\Prompts\textarea;

#[Signature('commit')]
#[Description('Create a Git commit from selected project changes')]
final class CreateCommitCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('release', null, InputOption::VALUE_NEGATABLE, 'Start the release workflow after creating the commit');
    }

    /**
     * Execute the console command.
     */
    public function handle(
        ProjectPath $projectPath,
        GitCommitRepository $repository,
        GitFileSelector $fileSelector,
        CommitMessageReviewer $messageReviewer,
        CommitWorkflowPrompts $workflowPrompts,
        ConfiguredAiProvider $configuredAiProvider,
        CommitMessageGenerator $messageGenerator,
        AiConsoleProgress $aiProgress,
        MaintainerConfiguration $configuration,
        ReleaseBranch $releaseBranch,
        ReleaseGitRepository $releaseGit,
        PreparedReleaseStore $preparedReleases,
    ): int {
        if (! $this->input->isInteractive()) {
            $this->components->error('The commit command requires interactive input to review changes, select files, and create a commit message.');

            return self::FAILURE;
        }

        $projectRoot = $projectPath->root();

        if ($projectRoot === null) {
            $this->components->error('Unable to locate the project root. Run Maintainer inside a Composer project.');

            return self::FAILURE;
        }

        try {
            $changes = $repository->changes($projectRoot);

            if ($changes === []) {
                $this->components->warn('There are no changed files to commit.');

                return self::SUCCESS;
            }

            $withRelease = ($this->option('release') ?? $workflowPrompts->shouldRelease()) === true;

            if ($workflowPrompts->shouldReviewDiff()) {
                if ($this->call('diff:html') !== self::SUCCESS) {
                    return self::FAILURE;
                }

                pause('Return to this terminal and press enter to continue...');
            }

            $selectedFiles = $fileSelector->select($changes);

            spin(
                function () use ($repository, $projectRoot, $selectedFiles): void {
                    $repository->stageOnly($projectRoot, $selectedFiles);
                },
                'Preparing the selected files...',
            );

            $status = $repository->stagedStatus($projectRoot);
            $diff = $repository->stagedDiff($projectRoot);

            if ($diff === '') {
                $this->components->error('The selected files did not produce a staged diff.');

                return self::FAILURE;
            }

            $mode = $workflowPrompts->messageMode();

            $message = $this->commitMessage(
                $mode,
                $status,
                $diff,
                $messageReviewer,
                $configuredAiProvider,
                $messageGenerator,
                $aiProgress,
            );

            note("Commit message:\n\n{$message}");

            $commitOutput = spin(
                fn (): string => $repository->commit($projectRoot, $message),
                'Creating the Git commit...',
            );

            $this->components->twoColumnDetail('Commit', $this->commitSummary($commitOutput));
            $this->components->success('Created the Git commit.');

            if (! $withRelease && $workflowPrompts->shouldPushCommit()) {
                spin(
                    fn (): string => $repository->pushToOrigin($projectRoot),
                    'Pushing the commit to origin...',
                );

                $this->components->success('Pushed the commit to origin.');
            }
        } catch (Throwable $exception) {
            $this->components->error("Unable to create the Git commit: {$exception->getMessage()}");

            return self::FAILURE;
        }

        if (! $withRelease) {
            return self::SUCCESS;
        }

        try {
            $configuration->refresh();
            $selectors = GitHubReleaseWorkflow::configuredSelectors($configuration->get('release.workflow'));

            if ($selectors === []) {
                $this->components->error('The work commit was kept locally. Configure release.workflow with the required GitHub Actions workflows before creating a release.');

                return self::FAILURE;
            }

            $major = $releaseBranch->major($projectRoot);
            $preparedReleases->write($projectRoot, new ReleaseCommit(
                $releaseGit->githubOrigin($projectRoot),
                array_map(static fn (string $selector): GitHubReleaseWorkflow => new GitHubReleaseWorkflow($selector), $selectors),
                "{$major}.x",
                $releaseGit->head($projectRoot),
            ));
        } catch (Throwable $exception) {
            $this->components->error('The work commit was kept. Unable to start the release: '.$exception->getMessage());

            return self::FAILURE;
        }

        return $this->call('release:create', ['--resume' => true]);
    }

    private function commitMessage(
        CommitMessageMode $mode,
        string $status,
        string $diff,
        CommitMessageReviewer $messageReviewer,
        ConfiguredAiProvider $configuredAiProvider,
        CommitMessageGenerator $messageGenerator,
        AiConsoleProgress $aiProgress,
    ): string {
        $generatedMessage = '';

        if ($mode !== CommitMessageMode::Manual) {
            $context = $mode === CommitMessageMode::AiWithContext
                ? textarea(
                    label: 'What additional context should the AI consider?',
                    placeholder: 'Explain the intent, trade-offs, tests, issue references, or breaking changes.',
                    required: 'Context is required for this option.',
                    validate: static fn (string $value): ?string => trim($value) === ''
                        ? 'Context is required for this option.'
                        : null,
                    hint: 'Press Ctrl+D to finish editing.',
                    rows: 8,
                )
                : null;
            $provider = $configuredAiProvider->for('commit_message');
            $generatedMessage = $aiProgress->run(
                $this->components,
                'Generating the commit message',
                fn (): string => $messageGenerator->generate($provider, $status, $diff, $context),
            );
        }

        return $messageReviewer->review($generatedMessage, $mode !== CommitMessageMode::Manual);
    }

    private function commitSummary(string $output): string
    {
        $firstLine = strtok($output, "\n");

        return $firstLine === false ? 'Created' : $firstLine;
    }
}
