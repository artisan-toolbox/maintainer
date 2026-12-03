<?php

use App\Ai\Agents\CommitMessageAgent;
use App\Support\Git\CommitMessageMode;
use App\Support\Git\CommitMessageReviewer;
use App\Support\Git\CommitWorkflowPrompts;
use App\Support\Git\GitFileSelector;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Laravel\Prompts\MultiSearchPrompt;
use Laravel\Prompts\SelectPrompt;
use Laravel\Prompts\TextareaPrompt;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Process\Process;

it('registers the create commit command', function () {
    $commands = $this->app->make(Kernel::class)->all();

    expect($commands)
        ->toHaveKey('commit')
        ->and($commands['commit']->getDescription())
        ->toBe('Create a Git commit from selected project changes');
});

it('rejects non-interactive commit creation', function () {
    $this->artisan('commit', ['--no-interaction' => true])
        ->expectsOutputToContain('requires interactive input')
        ->assertFailed();
});

it('runs the chosen action after creating a standalone commit', function (string $entryPoint, string $action, int $releaseExitCode, bool $workflowConfigured = true) {
    SelectPrompt::fallbackWhen(true);

    withinTemporaryProject(function (string $directory, Filesystem $files) use ($entryPoint, $action, $releaseExitCode, $workflowConfigured): void {
        $files->put($directory.'/example.txt', "original\n");

        if ($action === 'release' && $workflowConfigured) {
            putPhpConfiguration($files, $directory.'/config/dev_maintainer.php', [
                'release' => ['workflow' => 'tests.yml'],
            ]);
        }

        foreach ([
            ['init', '--initial-branch=1.x'],
            ['remote', 'add', 'origin', 'https://github.com/example/project.git'],
            ['config', 'user.name', 'Maintainer Tests'],
            ['config', 'user.email', 'maintainer@example.com'],
            ['add', '.'],
            ['commit', '-m', 'Create fixture'],
        ] as $arguments) {
            new Process(['git', ...$arguments], $directory)->mustRun();
        }

        $files->put($directory.'/example.txt', "updated\n");
        $pushOffered = false;
        $releaseStarted = false;
        app()->instance(CommitWorkflowPrompts::class, new CommitWorkflowPrompts(
            reviewDiff: static fn (): bool => false,
            messageMode: static fn (): CommitMessageMode => CommitMessageMode::Manual,
            pushCommit: static function () use (&$pushOffered): bool {
                $pushOffered = true;

                return false;
            },
        ));
        app()->instance(CommitMessageReviewer::class, new CommitMessageReviewer(static fn (): string => 'fix: update fixture'));
        app()->instance(GitFileSelector::class, new GitFileSelector(static fn (MultiSearchPrompt $prompt): array => array_keys($prompt->values)));
        Artisan::registerCommand(new Command('release:create')->addOption('resume')->setCode(function () use ($directory, &$releaseStarted, $releaseExitCode): int {
            $releaseStarted = true;
            expect(new Process(['git', 'show', 'HEAD:example.txt'], $directory)->mustRun()->getOutput())->toBe("updated\n");

            return $releaseExitCode;
        }));

        $command = match ($entryPoint) {
            'menu' => $this->artisan('maintainer')
                ->expectsQuestion('What would you like to manage?', 'versioning')
                ->expectsQuestion('Choose a versioning workflow', 'commit'),
            '--release', '--no-release' => $this->artisan('commit', [$entryPoint => true]),
            default => $this->artisan('commit'),
        };

        if (in_array($entryPoint, ['cli', 'menu'], true)) {
            $command->expectsChoice('What would you like to do after creating the commit?', $action, [
                'commit' => 'Commit',
                'release' => 'Commit and release',
            ]);
        }

        if (! $workflowConfigured) {
            $command->expectsOutputToContain('Configure release.workflow');
        }

        $command->assertExitCode($releaseExitCode)->run();

        expect(new Process(['git', 'show', 'HEAD:example.txt'], $directory)->mustRun()->getOutput())->toBe("updated\n")
            ->and($pushOffered)->toBe($action === 'commit')
            ->and($releaseStarted)->toBe($action === 'release' && $workflowConfigured);
    });
})->with([
    'standalone commit' => ['cli', 'commit', 0],
    'missing workflow keeps the commit' => ['--release', 'release', 1, false],
    'standalone commit and release' => ['cli', 'release', 0],
    'release failure from the menu' => ['menu', 'release', 8],
    'explicit release' => ['--release', 'release', 0],
    'explicit commit only' => ['--no-release', 'commit', 0],
]);

it('lets the user edit an AI-generated commit message before committing', function () {
    withinTemporaryProject(function (string $directory, Filesystem $files): void {
        $files->put($directory.'/example.txt', "original\n");
        putPhpConfiguration($files, $directory.'/config/dev_maintainer.php', [
            'ai' => ['providers' => ['commit_message' => 'anthropic']],
        ]);
        putPhpConfiguration($files, $directory.'/config/dev_maintainer_secrets.php', [
            'ai_providers' => [
                'anthropic' => [
                    'key' => 'test-key',
                ],
            ],
        ]);
        config()->set('ai.providers.anthropic.models.text', [
            'default' => 'anthropic-default-model',
            'cheapest' => 'anthropic-cheapest-model',
        ]);

        foreach ([
            ['init', '--initial-branch=main'],
            ['config', 'user.name', 'Maintainer Tests'],
            ['config', 'user.email', 'maintainer@example.com'],
            ['add', '.'],
            ['commit', '-m', 'Create fixture'],
        ] as $arguments) {
            new Process(['git', ...$arguments], $directory)->mustRun();
        }

        $files->put($directory.'/example.txt', "updated\n");
        app()->instance(GitFileSelector::class, new GitFileSelector(
            static fn (MultiSearchPrompt $prompt): array => array_keys($prompt->values),
        ));
        app()->instance(CommitWorkflowPrompts::class, new CommitWorkflowPrompts(
            reviewDiff: static fn (): bool => false,
            messageMode: static fn (): CommitMessageMode => CommitMessageMode::Ai,
            pushCommit: static fn (): bool => false,
        ));
        app()->instance(CommitMessageReviewer::class, new CommitMessageReviewer(
            static function (TextareaPrompt $prompt): string {
                expect($prompt->label)->toBe('Review the generated commit message')
                    ->and($prompt->default)->toBe("fix(example): update the sample\n\n- fix: Replace the original sample text");

                return 'fix: edited commit message';
            },
        ));
        CommitMessageAgent::fake([[
            'type' => 'fix',
            'scope' => 'example',
            'title' => 'update the sample',
            'breaking_change' => null,
            'changes' => [['type' => 'fix', 'description' => 'Replace the original sample text']],
            'trailers' => [],
        ]]);

        $this->withoutMockingConsoleOutput();
        expect(Artisan::call('commit', ['--no-release' => true]))->toBe(0)
            ->and(Artisan::output())->toMatch('~Generating the commit message[^\n]*anthropic / anthropic-cheapest-model~');

        $message = new Process(['git', 'log', '-1', '--pretty=%B'], $directory)->mustRun()->getOutput();

        expect(trim($message))->toBe('fix: edited commit message');
    });
});
