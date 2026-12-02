<?php

use App\Ai\Agents\ReleaseChangelogAgent;
use App\Ai\Agents\ReleaseDiffSummaryAgent;
use App\Ai\Agents\ReleaseNotesAgent;
use App\Ai\Agents\ReleaseVersionAgent;
use App\Commands\Versioning\CreateReleaseCommand;
use App\Support\Ai\ReleaseChangeAnalyzer;
use App\Support\BrowserLauncher;
use App\Support\Configuration\MaintainerConfiguration;
use App\Support\Git\CommitMessageMode;
use App\Support\Git\CommitMessageReviewer;
use App\Support\Git\CommitWorkflowPrompts;
use App\Support\Git\GitFileSelector;
use App\Support\Quality\QualityCheckPrompt;
use App\Support\Quality\QualityCommand;
use App\Support\Quality\QualityCommandAvailability;
use App\Support\Quality\QualityCommitPrompt;
use App\Support\Quality\QualityTool;
use App\Support\Release\GitCliReleaseRepository;
use App\Support\Release\GitHubReleaseGate;
use App\Support\Release\GitHubReleasePublisher;
use App\Support\Release\GitHubReleaseSource;
use App\Support\Release\PreparedReleaseStore;
use App\Support\Release\ReleaseChangeSet;
use App\Support\Release\ReleaseDiffReviewer;
use App\Support\Release\ReleaseGitRepository;
use App\Support\Release\ReleaseTitleReviewer;
use App\Support\Release\ReleaseVersionSelector;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Prompts\ConfirmPrompt;
use Laravel\Prompts\MultiSearchPrompt;
use Laravel\Prompts\SelectPrompt;
use Laravel\Prompts\TextareaPrompt;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Process\Process;
use Tests\Fakes\FakeBrowserLauncher;
use Tests\Fakes\FakeGitHubReleasePublisher;
use Tests\Fakes\FakeGitHubReleaseSource;
use Tests\Fakes\FakeReleaseDiffReviewer;
use Tests\Fakes\FakeReleaseGitRepository;
use Tests\Fakes\FakeReleaseVersionSelector;

final class ReleaseFixCommandFixture implements QualityCommand
{
    /** @var list<int> */
    private static array $exitCodes = [0];

    private static int $invocations = 0;

    public static function returnExitCodes(int ...$exitCodes): void
    {
        self::$exitCodes = $exitCodes;
        self::$invocations = 0;
    }

    public function name(): string
    {
        return 'release-fix';
    }

    public function label(): string
    {
        return 'Release formatter';
    }

    public function availability(string $projectRoot): QualityCommandAvailability
    {
        return QualityCommandAvailability::available();
    }

    public function configurationTool(): ?QualityTool
    {
        return null;
    }

    public function command(
        string $projectRoot,
        ?string $configurationPath,
        MaintainerConfiguration $configuration,
    ): array {
        $exitCode = self::$exitCodes[self::$invocations] ?? 0;
        self::$invocations++;

        return [
            PHP_BINARY,
            '-r',
            '$path = $argv[1].\'/CHANGELOG.md\'; $contents = file_get_contents($path); if (str_contains($contents, \'<!-- formatted before release commit -->\')) { echo "CHECKED_FORMATTED_CHANGELOG\\n"; } else { file_put_contents($path, rtrim($contents)."\\n\\n<!-- formatted before release commit -->\\n"); } exit((int) $argv[2]);',
            $projectRoot,
            (string) $exitCode,
        ];
    }
}

/**
 * @param  Closure(string, Filesystem): void  $callback
 */
function withinTemporaryReleaseProject(Closure $callback): void
{
    $files = new Filesystem;
    $originalWorkingDirectory = getcwd();
    $temporaryDirectory = temporaryTestDirectory('maintainer-release-');
    $hadComposerAutoloadPath = array_key_exists('_composer_autoload_path', $GLOBALS);
    $originalComposerAutoloadPath = $GLOBALS['_composer_autoload_path'] ?? null;

    $files->makeDirectory($temporaryDirectory.'/vendor', recursive: true);
    $files->makeDirectory($temporaryDirectory.'/src', recursive: true);
    $files->put($temporaryDirectory.'/composer.json', <<<'JSON'
{
    "autoload": {
        "psr-4": {
            "Fixture\\": "src/"
        }
    }
}
JSON
    );
    $files->put($temporaryDirectory.'/src/ProjectVersion.php', <<<'PHP'
<?php

namespace Fixture;

use ArtisanToolbox\Maintainer\Versionable\Contracts\Versionable;

final class ProjectVersion implements Versionable
{
    public const string VERSION = '1.0.0';
}
PHP
    );
    $files->put($temporaryDirectory.'/.gitignore', "/vendor/\nconfig/dev_maintainer_secrets.php\n");
    $files->put($temporaryDirectory.'/example.txt', "committed\n");
    $files->put($temporaryDirectory.'/README.md', "# Fixture\n\nFixture documentation.\n");
    $files->put($temporaryDirectory.'/vendor/autoload.php', "<?php\n");
    putPhpConfiguration($files, $temporaryDirectory.'/config/dev_maintainer_secrets.php', [
        'ai_providers' => [
            'openai' => [
                'key' => 'test-key',
            ],
        ],
    ]);

    foreach ([
        ['init', '--initial-branch=1.x'],
        ['config', 'user.name', 'Maintainer Tests'],
        ['config', 'user.email', 'maintainer@example.com'],
        ['config', 'core.autocrlf', 'false'],
        ['add', '.'],
        ['commit', '-m', 'Create fixture'],
        ['tag', '1.0.0'],
    ] as $arguments) {
        new Process(['git', ...$arguments], $temporaryDirectory)->mustRun();
    }

    $GLOBALS['_composer_autoload_path'] = $temporaryDirectory.'/vendor/autoload.php';
    $releaseSource = new FakeGitHubReleaseSource;
    app()->instance(GitHubReleaseSource::class, $releaseSource);
    app()->instance(FakeGitHubReleaseSource::class, $releaseSource);
    $git = new FakeReleaseGitRepository;
    $publisher = new FakeGitHubReleasePublisher;
    app()->instance(ReleaseGitRepository::class, $git);
    app()->instance(FakeReleaseGitRepository::class, $git);
    app()->instance(GitHubReleasePublisher::class, $publisher);
    app()->instance(FakeGitHubReleasePublisher::class, $publisher);
    $diffReviewer = new FakeReleaseDiffReviewer;
    app()->instance(ReleaseDiffReviewer::class, $diffReviewer);
    app()->instance(FakeReleaseDiffReviewer::class, $diffReviewer);
    app()->instance(QualityCheckPrompt::class, new QualityCheckPrompt(
        static fn (): bool => false,
    ));
    $versionSelector = new FakeReleaseVersionSelector;
    app()->instance(ReleaseVersionSelector::class, $versionSelector);
    app()->instance(FakeReleaseVersionSelector::class, $versionSelector);
    app()->instance(ReleaseTitleReviewer::class, new ReleaseTitleReviewer(
        static fn (TextareaPrompt $prompt): string => $prompt->default,
    ));
    $browser = new FakeBrowserLauncher;
    app()->instance(BrowserLauncher::class, $browser);
    app()->instance(FakeBrowserLauncher::class, $browser);
    ReleaseVersionAgent::fake([[
        'recommended_version' => '1.0.1',
        'reasons' => [
            '1.0.1' => 'The diff contains maintenance.',
            '1.1.0' => 'The diff adds no public capability.',
            '1.1.0-alpha.1' => 'The change needs no experimental preview.',
            '1.1.0-beta.1' => 'The change needs no stabilization release.',
        ],
        'public_change_evidence' => '',
    ]]);
    ReleaseDiffSummaryAgent::fake([[
        'summary' => 'The release workflow changes project versioning behavior.',
    ]]);
    ReleaseNotesAgent::fake([[
        'title' => 'Improve the release workflow',
        'sections' => [['type' => 'changed', 'heading' => 'Changed', 'items' => ['Improved the release workflow.']]],
    ]]);
    ReleaseChangelogAgent::fake([[
        'entries' => [[
            'type' => 'feat',
            'hash' => 'abc1234',
            'title' => 'Improve the release workflow',
            'description' => 'Adds a complete and documented release workflow.',
        ]],
    ]]);
    chdir($temporaryDirectory);

    try {
        $callback($temporaryDirectory, $files);
    } finally {
        chdir($originalWorkingDirectory);

        if ($hadComposerAutoloadPath) {
            $GLOBALS['_composer_autoload_path'] = $originalComposerAutoloadPath;
        } else {
            unset($GLOBALS['_composer_autoload_path']);
        }

        deleteTemporaryDirectory($temporaryDirectory);
    }
}

it('registers the create release command', function () {
    $commands = $this->app->make(Kernel::class)->all();

    expect($commands)
        ->toHaveKey('release:create')
        ->and($commands['release:create']->getDescription())
        ->toBe('Create a new GitHub release for the project');

    expect($commands['release:create'])->toBeInstanceOf(SignalableCommandInterface::class)
        ->and($commands['release:create']->getSubscribedSignals())->toBe(
            defined('SIGTERM') && function_exists('pcntl_signal') ? [15] : [],
        );
});

it('continues when the Git working tree is clean', function () {
    withinTemporaryReleaseProject(function (string $directory, Filesystem $files): void {
        $this->artisan('release:create')
            ->expectsOutputToContain('Versionable class')
            ->expectsOutputToContain('Current version')
            ->expectsOutputToContain('Release branch')
            ->expectsOutputToContain('Latest GitHub version')
            ->expectsOutputToContain('Selected version')
            ->expectsOutputToContain('Summarizing release changes')
            ->expectsOutputToContain('Building the changelog')
            ->expectsOutputToContain('Writing GitHub release notes')
            ->doesntExpectOutputToContain('CI checks completed successfully')
            ->assertSuccessful();

        expect($files->get($directory.'/src/ProjectVersion.php'))
            ->toContain("public const string VERSION = '1.0.1';")
            ->and($files->get($directory.'/CHANGELOG.md'))->toContain('## [1.0.1] - ')
            ->and(resolve(FakeReleaseGitRepository::class)->staged)->toBeTrue()
            ->and(resolve(FakeReleaseGitRepository::class)->ensuredReferences)->toBe(['1.0.0'])
            ->and(resolve(FakeReleaseGitRepository::class)->committed)->toBeTrue()
            ->and(resolve(FakeReleaseGitRepository::class)->pushed)->toBeTrue()
            ->and(resolve(FakeGitHubReleasePublisher::class)->published)->toMatchArray([
                'version' => '1.0.1',
                'target' => '1.x',
                'title' => '1.0.1 - Improve the release workflow',
                'prerelease' => false,
            ]);

        ReleaseChangelogAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'Fragment 1: The release workflow changes project versioning behavior.'));
        ReleaseNotesAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, '[feat] abc1234 Improve the release workflow'));
    });
});

it('offers to deploy the published tag when a local recipe exists', function (string $recipe, string $answer, int $deployExitCode) {
    ConfirmPrompt::fallbackWhen(true);

    withinTemporaryReleaseProject(function (string $directory, Filesystem $files) use ($recipe, $answer, $deployExitCode): void {
        $files->put($directory.'/'.$recipe, "Fixture recipe\n");
        new Process(['git', 'add', $recipe], $directory)->mustRun();
        new Process(['git', 'commit', '-m', 'Add deployment recipe'], $directory)->mustRun();
        $deployStarted = false;

        Artisan::registerCommand(new Command('deploy')
            ->addOption('file', null, InputOption::VALUE_REQUIRED)
            ->addOption('tag', null, InputOption::VALUE_REQUIRED)
            ->setCode(function (InputInterface $input) use ($recipe, &$deployStarted, $deployExitCode): int {
                $deployStarted = true;
                expect($input->getOption('file'))->toBe($recipe)
                    ->and($input->getOption('tag'))->toBe('1.0.1')
                    ->and(resolve(FakeGitHubReleasePublisher::class)->published['version'])->toBe('1.0.1');

                return $deployExitCode;
            }));

        $release = $this->artisan('release:create')
            ->expectsOutputToContain('Published GitHub release 1.0.1.')
            ->expectsConfirmation('Deploy release 1.0.1 now?', $answer)
            ->assertExitCode($deployExitCode);

        if ($deployExitCode !== 0) {
            $release->expectsOutputToContain('GitHub release 1.0.1 is published. The deployment failed.');
        }

        $release->run();

        expect($deployStarted)->toBe($answer === 'yes')
            ->and(resolve(FakeReleaseGitRepository::class)->rolledBack)->toBeFalse();
    });
})->with([
    'declined' => ['deploy.php', 'no', 0],
    'PHP recipe' => ['deploy.php', 'yes', 0],
    'YAML deployment failed' => ['deploy.yaml', 'yes', 7],
]);

it('keeps the work commit and waits for its CI before preparing a combined release', function (string $entryPoint, string $resumeEntryPoint): void {
    withinTemporaryReleaseProject(function (string $directory, Filesystem $files) use ($entryPoint, $resumeEntryPoint): void {
        putPhpConfiguration($files, $directory.'/config/dev_maintainer.php', [
            'release' => ['workflow' => 'tests.yml'],
        ]);
        $files->put($directory.'/example.txt', "Change to release\n");
        SelectPrompt::fallbackWhen(true);
        ConfirmPrompt::fallbackWhen(true);
        app()->instance(CommitWorkflowPrompts::class, new CommitWorkflowPrompts(
            reviewDiff: static fn (): bool => false,
            messageMode: static fn (): CommitMessageMode => CommitMessageMode::Manual,
        ));
        app()->instance(GitFileSelector::class, new GitFileSelector(static fn (MultiSearchPrompt $prompt): array => array_keys($prompt->values)));
        app()->instance(CommitMessageReviewer::class, new CommitMessageReviewer(static fn (): string => 'fix: update the example'));

        $git = resolve(FakeReleaseGitRepository::class);
        $git->useRealHeadForWork = true;
        $publisher = resolve(FakeGitHubReleasePublisher::class);
        $versionFile = $directory.'/src/ProjectVersion.php';
        $workChecks = 0;
        $releaseChecks = 0;
        app()->instance(GitHubReleaseGate::class, new GitHubReleaseGate(
            function (array $command) use ($directory, $git, $publisher, $files, $versionFile, &$workChecks, &$releaseChecks): Process {
                if ($command[1] === 'api') {
                    return new Process([PHP_BINARY, '-r', 'echo $argv[1];', json_encode([['workflows' => [
                        ['id' => 42, 'name' => 'Tests', 'path' => '.github/workflows/tests.yml', 'state' => 'active'],
                    ]]], flags: JSON_THROW_ON_ERROR)]);
                }

                $commit = $command[array_search('--commit', $command, true) + 1];
                if ($git->committed) {
                    $releaseChecks++;
                    expect($commit)->toBe($git->pushedRelease?->commit)
                        ->and($files->get($versionFile))->toContain("VERSION = '1.0.1'");
                    $conclusion = 'success';
                } else {
                    $workChecks++;
                    $head = trim(new Process(['git', 'rev-parse', 'HEAD'], $directory)->mustRun()->getOutput());
                    expect($files->get($versionFile))->toContain("VERSION = '1.0.0'")
                        ->and($git->pushedWorkCommit?->commit)->toBe($head)
                        ->and($commit)->toBe($head);
                    $conclusion = $workChecks === 1 ? 'failure' : 'success';
                }

                expect($git->taggedRelease)->toBeNull()
                    ->and($publisher->published)->toBeNull();

                return new Process([PHP_BINARY, '-r', 'echo $argv[1];', json_encode([[
                    'headSha' => $commit,
                    'headBranch' => '1.x',
                    'event' => 'push',
                    'status' => 'completed',
                    'conclusion' => $conclusion,
                    'url' => 'https://github.com/example/project/actions/runs/42',
                    'workflowDatabaseId' => 42,
                ]], flags: JSON_THROW_ON_ERROR)]);
            },
        ));

        $start = $entryPoint === 'menu'
            ? $this->artisan('maintainer')
                ->expectsQuestion('What would you like to manage?', 'versioning')
                ->expectsQuestion('Choose a versioning workflow', 'commit')
                ->expectsQuestion('What would you like to do after creating the commit?', 'release')
            : $this->artisan('commit', ['--release' => true]);

        $start->expectsOutputToContain('release:create --resume')->assertFailed()->run();

        $head = trim(new Process(['git', 'rev-parse', 'HEAD'], $directory)->mustRun()->getOutput());
        expect(new Process(['git', 'show', 'HEAD:example.txt'], $directory)->mustRun()->getOutput())->toBe("Change to release\n")
            ->and($workChecks)->toBe(1)
            ->and($releaseChecks)->toBe(0)
            ->and($git->taggedRelease)->toBeNull()
            ->and($publisher->published)->toBeNull()
            ->and($files->get($versionFile))->toContain("VERSION = '1.0.0'");

        $this->artisan('release:create', ['--resume' => true, '--no-interaction' => true])
            ->expectsOutputToContain('Resuming a release from the work commit requires interactive input.')
            ->assertFailed()
            ->run();

        $resume = $resumeEntryPoint === 'menu'
            ? $this->artisan('maintainer')
                ->expectsQuestion('What would you like to manage?', 'versioning')
                ->expectsQuestion('Choose a versioning workflow', 'release:create')
                ->expectsConfirmation("Resume the release from work commit {$head}?", 'yes')
            : $this->artisan('release:create', ['--resume' => true]);

        $resume->assertSuccessful()->run();

        expect($workChecks)->toBe(2)
            ->and($releaseChecks)->toBe(1)
            ->and($git->taggedRelease)->toEqual($git->pushedRelease)
            ->and($publisher->published['target'])->toBe($git->taggedRelease?->commit)
            ->and(resolve(PreparedReleaseStore::class)->read($directory))->toBeNull();
    });
})->with([
    'combined CLI, resume from the release menu' => ['cli', 'menu'],
    'combined menu, resume from the CLI' => ['menu', 'cli'],
]);

it('keeps a failed prepared release and publishes the exact same commit after all required CI passes', function (string $entryPoint, string|array $workflow) {
    withinTemporaryReleaseProject(function (string $directory, Filesystem $files) use ($entryPoint, $workflow): void {
        putPhpConfiguration($files, $directory.'/config/dev_maintainer.php', [
            'release' => ['workflow' => $entryPoint === 'quality' ? null : $workflow],
        ]);
        $files->put($directory.'/deploy.php', "<?php\n");
        new Process(['git', 'add', 'config/dev_maintainer.php', 'deploy.php'], $directory)->mustRun();
        new Process(['git', 'commit', '-m', 'Require release CI'], $directory)->mustRun();

        $git = resolve(FakeReleaseGitRepository::class);
        $git->useRealHeadForWork = $entryPoint === 'quality';
        $runs = is_array($workflow)
            ? [42 => ['success', 'success'], 43 => ['failure', 'success']]
            : [42 => ['failure', 'success']];
        app()->instance(GitHubReleaseGate::class, new GitHubReleaseGate(
            function (array $command) use ($git, &$runs): Process {
                if ($command[1] === 'api') {
                    $catalog = json_encode([['workflows' => [
                        ['id' => 42, 'name' => 'Tests', 'path' => '.github/workflows/tests.yml', 'state' => 'active'],
                        ['id' => 43, 'name' => 'Coverage', 'path' => '.github/workflows/coverage.yml', 'state' => 'active'],
                    ]]], flags: JSON_THROW_ON_ERROR);

                    return new Process([PHP_BINARY, '-r', 'echo $argv[1];', $catalog]);
                }

                $release = $git->committed ? $git->pushedRelease : $git->pushedWorkCommit;
                expect($release)->not->toBeNull();
                expect($git->taggedRelease)->toBeNull();
                expect($command)->toContain('--commit', $release->commit);
                $workflowId = (int) $command[array_search('--workflow', $command, true) + 1];

                $run = json_encode([[
                    'headSha' => $release->commit,
                    'headBranch' => $release->branch,
                    'event' => 'push',
                    'status' => 'completed',
                    'conclusion' => $git->committed ? array_shift($runs[$workflowId]) : 'success',
                    'url' => "https://github.com/example/project/actions/runs/{$workflowId}",
                    'workflowDatabaseId' => $workflowId,
                ]], flags: JSON_THROW_ON_ERROR);

                return new Process([PHP_BINARY, '-r', 'echo $argv[1];', $run]);
            },
        ));

        if ($entryPoint === 'quality') {
            SelectPrompt::fallbackWhen(true);
            $files->put($directory.'/phpunit.xml', "<phpunit/>\n");
            $files->ensureDirectoryExists($directory.'/vendor/bin');
            if (PHP_OS_FAMILY === 'Windows') {
                $files->put($directory.'/vendor/bin/pest.bat', "@exit /b 0\r\n");
            } else {
                $files->put($directory.'/vendor/bin/pest', "<?php exit(0);\n");
            }

            app()->instance(QualityCommitPrompt::class, new QualityCommitPrompt(function () use ($files, $directory, $workflow): bool {
                putPhpConfiguration($files, $directory.'/config/dev_maintainer.php', [
                    'release' => ['workflow' => $workflow],
                ]);

                return true;
            }));
            app()->instance(CommitWorkflowPrompts::class, new CommitWorkflowPrompts(
                reviewDiff: static fn (): bool => false,
                messageMode: static fn (): CommitMessageMode => CommitMessageMode::Manual,
            ));
            app()->instance(GitFileSelector::class, new GitFileSelector(static fn (MultiSearchPrompt $prompt): array => array_keys($prompt->values)));
            app()->instance(CommitMessageReviewer::class, new CommitMessageReviewer(static fn (): string => 'test: add PHPUnit configuration'));
            $start = $this->artisan('quality:check', ['--tool' => ['pest']])
                ->expectsQuestion('What would you like to do after creating the commit?', 'release');
        } else {
            $start = $this->artisan('release:create');
        }

        $start
            ->expectsOutputToContain('Waiting for GitHub Actions on 1.x.')
            ->expectsOutputToContain('Completed (failure)')
            ->expectsOutputToContain('concluded failure')
            ->expectsOutputToContain('release:create --resume')
            ->assertFailed()
            ->run();

        $store = resolve(PreparedReleaseStore::class);
        $pending = $store->read($directory);
        $publisher = resolve(FakeGitHubReleasePublisher::class);
        expect($pending)->toEqual($git->pushedRelease)
            ->and($git->taggedRelease)->toBeNull()
            ->and($git->rolledBack)->toBeFalse()
            ->and($publisher->published)->toBeNull();

        new Process(['git', 'add', '--all'], $directory)->mustRun();
        new Process(['git', 'commit', '-m', 'Record prepared files for retry'], $directory)->mustRun();
        $this->artisan('release:create', ['--no-interaction' => true])
            ->expectsOutputToContain('A release is already prepared at HEAD.')
            ->assertFailed();

        if ($entryPoint === 'menu') {
            ConfirmPrompt::fallbackWhen(true);
            SelectPrompt::fallbackWhen(true);
            $selectRelease = fn () => $this->artisan('maintainer')
                ->expectsQuestion('What would you like to manage?', 'versioning')
                ->expectsQuestion('Choose a versioning workflow', 'release:create');
            $question = "Resume the prepared GitHub release {$pending->version}?";

            $selectRelease()
                ->expectsConfirmation($question, 'no')
                ->expectsOutputToContain('The prepared release remains available.')
                ->assertSuccessful();

            expect($runs)->toBe(array_fill_keys(array_keys($runs), ['success']))
                ->and($publisher->published)->toBeNull()
                ->and($store->read($directory))->toEqual($pending);

            $command = $selectRelease()
                ->expectsConfirmation($question, 'yes')
                ->expectsConfirmation("Deploy release {$pending->version} now?", 'no');
        } else {
            $command = $this->artisan('release:create', ['--resume' => true, '--no-interaction' => true]);
        }

        $command
            ->expectsOutputToContain('Completed (success)')
            ->expectsOutputToContain('https://github.com/example/project/actions/runs/42')
            ->expectsOutputToContain(is_array($workflow) ? 'All required workflows passed for the release commit.' : 'The tests.yml workflow passed for the release commit.')
            ->assertSuccessful()
            ->run();

        expect($git->taggedRelease)->toEqual($pending)
            ->and($publisher->verifiedTagRepository)->toBe($pending->repository)
            ->and($publisher->published)->toMatchArray([
                'version' => $pending->version,
                'target' => $pending->commit,
                'title' => $pending->title,
                'body' => $pending->body,
            ])
            ->and($store->read($directory))->toBeNull()
            ->and($runs)->toBe(array_fill_keys(array_keys($runs), []));
    });
})->with([
    'direct command with one workflow' => ['cli', 'tests.yml'],
    'versioning menu with one workflow' => ['menu', 'tests.yml'],
    'direct command with tests and coverage' => ['cli', ['tests.yml', 'coverage.yml']],
    'CI commit and release with workflows enabled after the local checks' => ['quality', ['tests.yml', 'coverage.yml']],
]);

it('requires interactive input for a new gated release before contacting GitHub', function (): void {
    withinTemporaryReleaseProject(function (string $directory, Filesystem $files): void {
        putPhpConfiguration($files, $directory.'/config/dev_maintainer.php', [
            'release' => ['workflow' => ['tests.yml', 'coverage.yml']],
        ]);
        new Process(['git', 'add', 'config/dev_maintainer.php'], $directory)->mustRun();
        new Process(['git', 'commit', '-m', 'Require release CI'], $directory)->mustRun();
        app()->instance(GitHubReleaseGate::class, new GitHubReleaseGate(
            static fn (): never => throw new LogicException('A new non-interactive release should exit before calling GitHub.'),
        ));

        $this->artisan('release:create', ['--no-interaction' => true])
            ->expectsOutputToContain('The release:create command requires interactive input')
            ->assertFailed();
    });
});

it('runs configured fixes after writing the changelog and before staging the release', function () {
    withinTemporaryReleaseProject(function (string $directory, Filesystem $files): void {
        ReleaseFixCommandFixture::returnExitCodes(0);
        putPhpConfiguration($files, $directory.'/config/dev_maintainer.php', [
            'quality' => [
                'fix' => [ReleaseFixCommandFixture::class],
            ],
        ]);
        new Process(['git', 'add', 'config/dev_maintainer.php'], $directory)->mustRun();
        new Process(['git', 'commit', '-m', 'Configure release formatter'], $directory)->mustRun();

        $this->artisan('release:create')
            ->expectsOutputToContain('Running Release formatter')
            ->expectsOutputToContain('Code quality fixes completed successfully: 1 run, 0 skipped.')
            ->assertSuccessful();

        expect(resolve(FakeReleaseGitRepository::class)->changelogWhenStaged)
            ->toContain('<!-- formatted before release commit -->');
    });
});

it('aborts and rolls back the release when a configured fix fails', function () {
    try {
        withinTemporaryReleaseProject(function (string $directory, Filesystem $files): void {
            ReleaseFixCommandFixture::returnExitCodes(7);
            putPhpConfiguration($files, $directory.'/config/dev_maintainer.php', [
                'quality' => [
                    'fix' => [ReleaseFixCommandFixture::class],
                ],
            ]);
            new Process(['git', 'add', 'config/dev_maintainer.php'], $directory)->mustRun();
            new Process(['git', 'commit', '-m', 'Configure failing release formatter'], $directory)->mustRun();

            $this->artisan('release:create')
                ->expectsOutputToContain('Release formatter failed with exit code 7.')
                ->expectsOutputToContain('Unable to apply automatic code-quality fixes')
                ->assertFailed();

            expect(resolve(FakeReleaseGitRepository::class)->committed)->toBeFalse()
                ->and(resolve(FakeReleaseGitRepository::class)->rolledBack)->toBeTrue();
        });
    } finally {
        ReleaseFixCommandFixture::returnExitCodes(0);
    }
});

it('runs configured checks after fixes when the user confirms', function () {
    withinTemporaryReleaseProject(function (string $directory, Filesystem $files): void {
        ReleaseFixCommandFixture::returnExitCodes(0, 0);
        app()->instance(QualityCheckPrompt::class, new QualityCheckPrompt(
            static fn (): bool => true,
        ));
        putPhpConfiguration($files, $directory.'/config/dev_maintainer.php', [
            'quality' => [
                'fix' => [ReleaseFixCommandFixture::class],
                'test' => [ReleaseFixCommandFixture::class],
            ],
        ]);
        new Process(['git', 'add', 'config/dev_maintainer.php'], $directory)->mustRun();
        new Process(['git', 'commit', '-m', 'Configure release quality workflows'], $directory)->mustRun();

        $this->artisan('release:create')
            ->expectsOutputToContain('CHECKED_FORMATTED_CHANGELOG')
            ->expectsOutputToContain('CI checks completed successfully: 1 run, 0 skipped.')
            ->assertSuccessful();

        expect(resolve(FakeReleaseGitRepository::class)->committed)->toBeTrue();
    });
});

it('aborts and rolls back the release when an accepted quality check fails', function () {
    try {
        withinTemporaryReleaseProject(function (string $directory, Filesystem $files): void {
            ReleaseFixCommandFixture::returnExitCodes(0, 8);
            app()->instance(QualityCheckPrompt::class, new QualityCheckPrompt(
                static fn (): bool => true,
            ));
            putPhpConfiguration($files, $directory.'/config/dev_maintainer.php', [
                'quality' => [
                    'fix' => [ReleaseFixCommandFixture::class],
                    'test' => [ReleaseFixCommandFixture::class],
                ],
            ]);
            new Process(['git', 'add', 'config/dev_maintainer.php'], $directory)->mustRun();
            new Process(['git', 'commit', '-m', 'Configure failing release check'], $directory)->mustRun();

            $this->artisan('release:create')
                ->expectsOutputToContain('Release formatter failed with exit code 8.')
                ->expectsOutputToContain('Unable to run code-quality checks')
                ->assertFailed();

            expect(resolve(FakeReleaseGitRepository::class)->committed)->toBeFalse()
                ->and(resolve(FakeReleaseGitRepository::class)->rolledBack)->toBeTrue();
        });
    } finally {
        ReleaseFixCommandFixture::returnExitCodes(0);
    }
});

it('lets the user edit the generated GitHub release title before publishing', function () {
    withinTemporaryReleaseProject(function (): void {
        app()->instance(ReleaseTitleReviewer::class, new ReleaseTitleReviewer(
            static function (TextareaPrompt $prompt): string {
                expect($prompt->label)->toBe('Review the GitHub release title')
                    ->and($prompt->default)->toBe('1.0.1 - Improve the release workflow');

                return '1.0.1 - Let users polish generated release titles';
            },
        ));

        $this->artisan('release:create')->assertSuccessful();

        expect(resolve(FakeGitHubReleasePublisher::class)->published)->toMatchArray([
            'version' => '1.0.1',
            'title' => '1.0.1 - Let users polish generated release titles',
        ]);
    });
});

it('identifies release change analysis failures and rolls back the worktree', function () {
    withinTemporaryReleaseProject(function (): void {
        app()->instance(ReleaseChangeAnalyzer::class, new class implements ReleaseChangeAnalyzer
        {
            public function analyze(string $provider, ReleaseChangeSet $changes): ReleaseChangeSet
            {
                throw new RuntimeException('The provider context window was exceeded.');
            }
        });

        $this->artisan('release:create')
            ->expectsOutputToContain('Unable to analyze release changes with AI: The provider context window was exceeded.')
            ->assertFailed();

        expect(resolve(FakeReleaseGitRepository::class)->rolledBack)->toBeTrue();
    });
});

it('resumes completed changelog batches after a provider timeout', function () {
    withinTemporaryReleaseProject(function (string $directory, Filesystem $files): void {
        $git = static fn (string ...$arguments): string => trim(new Process(['git', ...$arguments], $directory)->mustRun()->getOutput());
        $git('init', '--bare', 'vendor/origin.git');
        $git('remote', 'add', 'origin', 'vendor/origin.git');
        $git('push', '-u', 'origin', 'HEAD');

        for ($number = 1; $number <= 18; $number++) {
            $files->append($directory.'/example.txt', "Fixture change {$number}\n");
            $git('add', 'example.txt');
            $git('commit', '-m', "fix: Describe fixture change {$number}");
        }

        $head = $git('rev-parse', 'HEAD');
        $hashes = explode("\n", $git('log', '--format=%h', '1.0.0..HEAD'));
        $timeoutHash = $hashes[9];
        $providerTimesOut = true;
        $completed = [];
        ReleaseChangelogAgent::fake(function (string $prompt) use ($hashes, $timeoutHash, &$providerTimesOut, &$completed): array {
            $batch = array_filter($hashes, fn (string $hash): bool => str_contains($prompt, $hash));

            throw_if($providerTimesOut && in_array($timeoutHash, $batch, true), ConnectionException::class, 'cURL error 28: Operation timed out');

            array_push($completed, ...$batch);

            return ['entries' => []];
        });

        app()->instance(ReleaseGitRepository::class, resolve(GitCliReleaseRepository::class));

        $this->artisan('release:create')
            ->expectsOutputToContain('Operation timed out')
            ->expectsOutputToContain('Run release:create again to reuse completed AI requests.')
            ->assertFailed();

        expect($completed)->not->toBeEmpty()
            ->and($git('rev-parse', 'HEAD'))->toBe($head)
            ->and($git('status', '--porcelain'))->toBe('')
            ->and(resolve(FakeGitHubReleasePublisher::class)->published)->toBeNull();

        $providerTimesOut = false;
        $this->artisan('release:create')
            ->expectsOutputToContain('Reusing completed AI requests')
            ->assertSuccessful();

        $changelog = $files->get($directory.'/CHANGELOG.md');
        foreach ($hashes as $hash) {
            expect(substr_count($changelog, "(`{$hash}`)"))->toBe(1)
                ->and(count(array_keys($completed, $hash, true)))->toBe(1);
        }
    });
});

it('rolls back prepared release changes when SIGTERM is handled', function () {
    withinTemporaryReleaseProject(function (): void {
        $command = resolve(Kernel::class)->all()['release:create'];

        expect($command)->toBeInstanceOf(CreateReleaseCommand::class);

        $interruption = new class($command) implements ReleaseChangeAnalyzer
        {
            public ?int $exitCode = null;

            public function __construct(private readonly CreateReleaseCommand $command) {}

            public function analyze(string $provider, ReleaseChangeSet $changes): ReleaseChangeSet
            {
                $exitCode = $this->command->handleSignal(15);
                $this->exitCode = is_int($exitCode) ? $exitCode : null;

                throw new RuntimeException('Release interrupted for the signal regression test.');
            }
        };
        app()->instance(ReleaseChangeAnalyzer::class, $interruption);

        $this->artisan('release:create')
            ->expectsOutputToContain('SIGTERM received. Rolled back all release changes in the Git working tree.')
            ->assertFailed();

        expect($interruption->exitCode)->toBe(143)
            ->and(resolve(FakeReleaseGitRepository::class)->rolledBack)->toBeTrue();
    });
});

it('opens the proposed diff and waits for the user when review is requested', function () {
    withinTemporaryReleaseProject(function (): void {
        $reviewer = resolve(FakeReleaseDiffReviewer::class);
        $reviewer->review = true;

        $this->artisan('release:create')->assertSuccessful();

        expect(resolve(FakeBrowserLauncher::class)->opened)
            ->not->toBeNull()
            ->toEndWith('.html')
            ->and($reviewer->waited)->toBeTrue();
    });
});

it('uses the structured AI recommendation as the default for a stable release', function () {
    withinTemporaryReleaseProject(function (string $directory, Filesystem $files): void {
        putPhpConfiguration($files, $directory.'/config/dev_maintainer_secrets.php', [
            'ai_providers' => [
                'openai' => [
                    'key' => 'test-key',
                ],
            ],
        ]);
        $files->put($directory.'/src/Export.php', "<?php\nfunction exportCsv(): string { return 'CSV'; }\n");
        $files->append($directory.'/README.md', "\nLearn how to export CSV.\n");
        new Process(['git', 'add', 'README.md', 'src/Export.php'], $directory)->mustRun();
        new Process(['git', 'commit', '-m', 'Add CSV exports'], $directory)->mustRun();
        ReleaseVersionAgent::fake([[
            'recommended_version' => '1.0.1',
            'reasons' => [
                '1.0.1' => 'The README documents CSV export.',
                '1.1.0' => 'The README alone adds no API.',
                '1.1.0-alpha.1' => 'The README needs no experimental preview.',
                '1.1.0-beta.1' => 'The README needs no beta release.',
            ],
            'public_change_evidence' => '',
        ], [
            'recommended_version' => '1.1.0',
            'reasons' => [
                '1.0.1' => 'A patch would omit the new API from the version signal.',
                '1.1.0' => 'The diff adds a backward-compatible CSV export. Consumers can now export records through the public exportCsv function while existing callers can continue using their current exports.',
                '1.1.0-alpha.1' => 'The export has no experimental designation.',
                '1.1.0-beta.1' => 'The export does not introduce a beta cycle.',
            ],
            'public_change_evidence' => "+function exportCsv(): string { return 'CSV'; }",
        ]]);
        $this->withoutMockingConsoleOutput();
        $originalWidth = getenv('COLUMNS');
        putenv('COLUMNS=54');
        try {
            $result = Artisan::call('release:create');
            $output = Artisan::output();
        } finally {
            putenv($originalWidth === false ? 'COLUMNS' : 'COLUMNS='.$originalWidth);
        }
        $rationales = Str::between($output, 'Minor — 1.1.0', 'Selected version');
        foreach (explode("\n", $rationales) as $line) {
            expect(mb_strwidth(rtrim($line)))->toBeLessThanOrEqual(54);
        }
        expect($result)->toBe(Command::SUCCESS);
        expect(preg_replace('/\s+/', ' ', $output))
            ->toContain('AI recommendation', 'The diff adds a backward-compatible CSV export', 'Other release options',
                'A patch would omit the new API', 'The export has no experimental designation', 'The export does not introduce a beta cycle');
        expect($output)
            ->toMatch('~Analyzing the release diff \(1/2, 1 left\)[^\n]*openai / gpt-6\.2-sol~')
            ->toMatch('~Analyzing the release diff \(2/2, 0 left\)[^\n]*openai / gpt-6\.2-sol~');
        foreach (['Summarizing release changes (1/1, 0 left)', 'Building the changelog', 'Writing GitHub release notes'] as $activity) {
            expect($output)->toMatch('~'.preg_quote($activity, '~').'[^\n]*openai / gpt-6\.2-sol~');
        }

        expect($files->get($directory.'/src/ProjectVersion.php'))
            ->toContain("public const string VERSION = '1.1.0';");
    });
});

it('warns when none of the offered versions fits a demonstrated breaking change', function () {
    withinTemporaryReleaseProject(function (string $directory, Filesystem $files): void {
        $files->put($directory.'/src/Exports.php', "<?php\nfunction export(): string {}\n");
        new Process(['git', 'add', 'src/Exports.php'], $directory)->mustRun();
        new Process(['git', 'commit', '-m', 'Add the original export API'], $directory)->mustRun();
        new Process(['git', 'tag', '1.0.1'], $directory)->mustRun();
        resolve(FakeGitHubReleaseSource::class)->releases = ['1.0.1'];

        $files->put($directory.'/src/Exports.php', "<?php\nfunction export(string \$requiredFormat): string {}\n");
        new Process(['git', 'add', 'src/Exports.php'], $directory)->mustRun();
        new Process(['git', 'commit', '-m', 'Require an export format'], $directory)->mustRun();
        ReleaseVersionAgent::fake([[
            'recommended_version' => null,
            'reasons' => [
                '1.0.2' => 'Callers must supply the export format.',
                '1.1.0' => 'A minor release promises compatibility.',
                '1.1.0-alpha.1' => 'The alpha belongs to the current major.',
                '1.1.0-beta.1' => 'The beta belongs to the current major.',
            ],
            'public_change_evidence' => '+function export(string $requiredFormat): string {}',
        ]]);

        $this->withoutMockingConsoleOutput();
        expect(Artisan::call('release:create'))->toBe(Command::SUCCESS);
        expect(preg_replace('/\s+/', ' ', Artisan::output()))
            ->toContain('A breaking change requires a new major version', 'Available release options',
                'Callers must supply the export format', 'The beta belongs to the current major')
            ->not->toContain('AI recommendation');
    });
});

it('keeps the manual version selection available when the AI omits alternatives', function () {
    withinTemporaryReleaseProject(function (string $directory, Filesystem $files): void {
        $files->append($directory.'/README.md', "Updated contributor notes.\n");
        new Process(['git', 'commit', '-am', 'Update contributor notes'], $directory)->mustRun();
        ReleaseVersionAgent::fake([[
            'recommended_version' => '1.0.1',
            'reasons' => ['1.0.1' => 'Updated guidance.'],
            'public_change_evidence' => '',
        ]]);
        resolve(FakeReleaseVersionSelector::class)->selected = '1.1.0-alpha.1';

        $this->artisan('release:create')
            ->expectsOutputToContain('Patch remains the default')
            ->assertSuccessful();

        expect($files->get($directory.'/src/ProjectVersion.php'))->toContain("VERSION = '1.1.0-alpha.1'");
    });
});

it('uses the version selected by the user instead of the suggested default', function () {
    withinTemporaryReleaseProject(function (string $directory, Filesystem $files): void {
        resolve(FakeReleaseVersionSelector::class)->selected = '1.1.0';

        $this->artisan('release:create')->assertSuccessful();

        expect($files->get($directory.'/src/ProjectVersion.php'))
            ->toContain("public const string VERSION = '1.1.0';");
    });
});

it('offers to set the root package.json version to the selected release version', function (string $answer, string $expectedVersion) {
    ConfirmPrompt::fallbackWhen(true);

    withinTemporaryReleaseProject(function (string $directory, Filesystem $files) use ($answer, $expectedVersion): void {
        $manifest = <<<'JSON'
{
  "name": "@fixture/client",
  "config": {
    "version": "independent"
  },
  "dependencies": {},
  "version": "0.1.0"
}
JSON;
        $path = $directory.'/package.json';
        $files->put($path, $manifest."\n");
        new Process(['git', 'add', 'package.json'], $directory)->mustRun();
        new Process(['git', 'commit', '-m', 'Add frontend manifest'], $directory)->mustRun();
        resolve(FakeReleaseVersionSelector::class)->selected = '1.1.0-beta.1';

        $this->artisan('release:create')
            ->expectsOutputToContain('set maintainer.syncVersion to true in package.json. See https://atb.dev.br/docs/maintainer/versioning/releases#release-workflow')
            ->expectsConfirmation('Update package.json to 1.1.0-beta.1?', $answer)
            ->assertSuccessful();

        expect($files->get($path))->toBe(str_replace('0.1.0', $expectedVersion, $manifest)."\n")
            ->and($files->get($directory.'/src/ProjectVersion.php'))
            ->toContain("public const string VERSION = '1.1.0-beta.1';");
    });
})->with([
    'accepted' => ['yes', '1.1.0-beta.1'],
    'declined' => ['no', '0.1.0'],
]);

it('adds the first package.json version at the top of the manifest', function (bool|string|null $syncSetting) {
    ConfirmPrompt::fallbackWhen(true);

    withinTemporaryReleaseProject(function (string $directory, Filesystem $files) use ($syncSetting): void {
        $properties = ["\t\"name\": \"@fixture/client\","];

        if ($syncSetting !== null) {
            $properties[] = "\t\"maintainer\": {";
            $properties[] = "\t\t\"syncVersion\": ".json_encode($syncSetting, JSON_THROW_ON_ERROR);
            $properties[] = "\t},";
        }

        $properties[] = "\t\"private\": true";
        $path = $directory.'/package.json';
        $files->put($path, implode("\r\n", ['{', ...$properties, '}', '']));
        new Process(['git', 'add', 'package.json'], $directory)->mustRun();
        new Process(['git', 'commit', '-m', 'Add frontend manifest'], $directory)->mustRun();

        $release = $this->artisan('release:create');

        if ($syncSetting === true) {
            $release->doesntExpectOutputToContain('To sync automatically');
        } else {
            $release->expectsConfirmation('Update package.json to 1.0.1?', 'yes');
        }

        $release->assertSuccessful()->run();

        $expected = implode("\r\n", [
            '{',
            "\t\"version\": \"1.0.1\",",
            ...$properties,
            '}',
            '',
        ]);

        expect($files->get($path))->toBe($expected);
    });
})->with(['after confirmation' => [null], 'string needs confirmation' => ['true'], 'automatic sync' => [true]]);

it('does not ask AI for a release recommendation during a prerelease flow', function () {
    withinTemporaryReleaseProject(function (): void {
        resolve(FakeGitHubReleaseSource::class)->releases = ['1.1.0-beta.1'];
        new Process(['git', 'tag', '1.1.0-beta.1'], getcwd())->mustRun();
        ReleaseVersionAgent::fake()->preventStrayPrompts();
        $this->artisan('release:create')
            ->assertSuccessful();

        ReleaseVersionAgent::assertNeverPrompted();

        expect(resolve(FakeGitHubReleasePublisher::class)->published)->toMatchArray([
            'version' => '1.1.0-beta.2',
            'prerelease' => true,
        ]);
    });
});

it('runs lifecycle callbacks without changing the README when no head is configured', function () {
    withinTemporaryReleaseProject(function (string $directory, Filesystem $files): void {
        $files->put($directory.'/src/ProjectVersion.php', <<<'PHP'
<?php

namespace Fixture;

use ArtisanToolbox\Maintainer\Versionable\Contracts\AfterVersioning;
use ArtisanToolbox\Maintainer\Versionable\Contracts\BeforeVersioning;
use ArtisanToolbox\Maintainer\Versionable\Contracts\Versionable;

final class ProjectVersion implements Versionable, BeforeVersioning, AfterVersioning
{
    public const string VERSION = '1.0.0';

    public static function beforeVersioning(string $current, string $next): void
    {
        file_put_contents(getcwd().'/before-versioning.txt', "{$current}->{$next}:".self::VERSION);
    }

    public static function afterVersioning(string $current, string $next): void
    {
        file_put_contents(getcwd().'/after-versioning.txt', "{$current}->{$next}");
    }
}
PHP
        );
        new Process(['git', 'add', '--all'], $directory)->mustRun();
        new Process(['git', 'commit', '-m', 'Add versioning lifecycle'], $directory)->mustRun();
        $this->artisan('release:create')
            ->expectsOutputToContain('Before versioning')
            ->expectsOutputToContain('After versioning')
            ->assertSuccessful();

        expect($files->get($directory.'/before-versioning.txt'))->toBe('1.0.0->1.0.1:1.0.1')
            ->and($files->get($directory.'/after-versioning.txt'))->toBe('1.0.0->1.0.1')
            ->and($files->get($directory.'/README.md'))->toBe("# Fixture\n\nFixture documentation.\n");
    });
});

it('writes the configured README head during release creation', function () {
    withinTemporaryReleaseProject(function (string $directory, Filesystem $files): void {
        $files->put($directory.'/src/ProjectVersion.php', <<<'PHP'
<?php

namespace Fixture;

use ArtisanToolbox\Maintainer\Versionable\Contracts\Versionable;
use ArtisanToolbox\Maintainer\Versionable\Contracts\WithReadmeHead;
use ArtisanToolbox\Maintainer\Versionable\Readme\Badge;
use ArtisanToolbox\Maintainer\Versionable\Readme\Head;

final class ReadmeHeadProjectVersion implements Versionable, WithReadmeHead
{
    public const string VERSION = '1.0.0';

    public function readmeHead(): Head
    {
        return (new Head)
            ->withTitle('Fixture Package')
            ->addBadge(Badge::releaseVersion('https://example.com/releases'));
    }
}
PHP
        );
        new Process(['git', 'add', 'src/ProjectVersion.php'], $directory)->mustRun();
        new Process(['git', 'commit', '-m', 'Configure the README head'], $directory)->mustRun();
        resolve(FakeReleaseVersionSelector::class)->selected = '1.1.0-beta.1';

        $this->artisan('release:create')
            ->expectsOutputToContain('README header')
            ->assertSuccessful();

        expect($files->get($directory.'/README.md'))
            ->toContain('<h1>Fixture Package</h1>', 'https://img.shields.io/badge/version-1.1.0--beta.1-blue')
            ->not->toContain('maintainer-description')
            ->toEndWith("# Fixture\n\nFixture documentation.\n")
            ->and(resolve(FakeReleaseGitRepository::class)->staged)->toBeTrue();
    });
});

it('rolls back the complete working tree when the before callback fails', function () {
    ConfirmPrompt::fallbackWhen(true);

    withinTemporaryReleaseProject(function (string $directory, Filesystem $files): void {
        $manifest = "{\"name\":\"@fixture/client\"}\n";
        $files->put($directory.'/package.json', $manifest);
        $files->put($directory.'/composer.json', <<<'JSON'
{
    "autoload": {
        "psr-4": {
            "FixtureRollback\\": "src/"
        }
    }
}
JSON
        );
        $files->put($directory.'/src/ProjectVersion.php', <<<'PHP'
<?php

namespace FixtureRollback;

use ArtisanToolbox\Maintainer\Versionable\Contracts\BeforeVersioning;
use ArtisanToolbox\Maintainer\Versionable\Contracts\Versionable;
use RuntimeException;

final class ProjectVersion implements Versionable, BeforeVersioning
{
    public const string VERSION = '1.0.0';

    public static function beforeVersioning(string $current, string $next): void
    {
        file_put_contents(getcwd().'/callback-change.txt', 'rollback me');

        $manifest = json_decode(file_get_contents(getcwd().'/package.json'));

        throw new RuntimeException("Preparation failed for frontend version {$manifest->version}.");
    }
}
PHP
        );
        new Process(['git', 'add', '--all'], $directory)->mustRun();
        new Process(['git', 'commit', '-m', 'Add failing lifecycle'], $directory)->mustRun();
        app()->instance(ReleaseGitRepository::class, new GitCliReleaseRepository);
        resolve(FakeReleaseVersionSelector::class)->selected = '1.0.1';

        $this->artisan('release:create')
            ->expectsConfirmation('Update package.json to 1.0.1?', 'yes')
            ->expectsOutputToContain('Rolled back all release changes')
            ->expectsOutputToContain('Preparation failed for frontend version 1.0.1.')
            ->assertFailed();

        expect($directory.'/callback-change.txt')->not->toBeFile()
            ->and($files->get($directory.'/package.json'))->toBe($manifest)
            ->and(new Process(['git', 'status', '--porcelain'], $directory)->mustRun()->getOutput())->toBe('');
    });
});

it('rejects a dirty Git working tree', function (string $change) {
    withinTemporaryReleaseProject(function (string $directory, Filesystem $files) use ($change): void {
        if ($change === 'untracked') {
            $files->put($directory.'/untracked.txt', "untracked\n");
        } else {
            $files->put($directory.'/example.txt', "{$change}\n");

            if ($change === 'staged') {
                new Process(['git', 'add', 'example.txt'], $directory)->mustRun();
            }
        }

        $this->artisan('release:create')
            ->expectsOutputToContain('The Git working tree is not clean.')
            ->assertFailed();
    });
})->with(['staged', 'unstaged', 'untracked']);

it('rejects a project without a versionable class in its base namespace', function () {
    withinTemporaryReleaseProject(function (string $directory, Filesystem $files): void {
        $files->delete($directory.'/src/ProjectVersion.php');
        new Process(['git', 'add', '--all'], $directory)->mustRun();
        new Process(['git', 'commit', '-m', 'Remove version class'], $directory)->mustRun();

        $this->artisan('release:create')
            ->expectsOutputToContain('No class exposed by the production Composer autoloader implements')
            ->assertFailed();
    });
});

it('rejects a versionable class in a nested namespace', function () {
    withinTemporaryReleaseProject(function (string $directory, Filesystem $files): void {
        $files->put($directory.'/src/ProjectVersion.php', <<<'PHP'
<?php

namespace Fixture\Maintainer;

use ArtisanToolbox\Maintainer\Versionable\Contracts\Versionable;

final class ProjectVersion implements Versionable
{
    public const string VERSION = '1.0.0';
}
PHP
        );
        new Process(['git', 'add', '--all'], $directory)->mustRun();
        new Process(['git', 'commit', '-m', 'Move version class'], $directory)->mustRun();

        $this->artisan('release:create')
            ->expectsOutputToContain('No class exposed by the production Composer autoloader implements')
            ->assertFailed();
    });
});

it('rejects a versionable class without a public typed version constant', function (string $declaration) {
    withinTemporaryReleaseProject(function (string $directory, Filesystem $files) use ($declaration): void {
        $files->put($directory.'/src/ProjectVersion.php', <<<PHP
<?php

namespace Fixture;

use ArtisanToolbox\Maintainer\Versionable\Contracts\Versionable;

final class ProjectVersion implements Versionable
{
    {$declaration}
}
PHP
        );
        new Process(['git', 'add', '--all'], $directory)->mustRun();
        new Process(['git', 'commit', '-m', 'Change version constant'], $directory)->mustRun();

        $this->artisan('release:create')
            ->expectsOutputToContain('Fixture\\ProjectVersion must declare public const string VERSION.')
            ->assertFailed();
    });
})->with([
    'untyped' => "public const VERSION = '1.0.0';",
    'private' => "private const string VERSION = '1.0.0';",
    'wrong type' => 'public const int VERSION = 1;',
]);

it('creates the version constant when the versionable class does not declare one', function () {
    withinTemporaryReleaseProject(function (string $directory, Filesystem $files): void {
        $files->put($directory.'/src/ProjectVersion.php', <<<'PHP'
<?php

namespace Fixture;

use ArtisanToolbox\Maintainer\Versionable\Contracts\Versionable;

final class ProjectVersion implements Versionable
{
    //
}
PHP
        );
        new Process(['git', 'add', '--all'], $directory)->mustRun();
        new Process(['git', 'commit', '-m', 'Remove version constant'], $directory)->mustRun();
        $this->artisan('release:create')
            ->expectsOutputToContain('Current version')
            ->expectsOutputToContain('Version file')
            ->assertSuccessful();

        expect($files->get($directory.'/src/ProjectVersion.php'))
            ->toContain("public const string VERSION = '1.0.1';");
    });
});

it('accepts a valid versionable class when another implementation is incomplete', function () {
    withinTemporaryReleaseProject(function (string $directory, Filesystem $files): void {
        $files->put($directory.'/src/IncompleteVersion.php', <<<'PHP'
<?php

namespace Fixture;

use ArtisanToolbox\Maintainer\Versionable\Contracts\Versionable;

final class IncompleteVersion implements Versionable
{
    //
}
PHP
        );
        new Process(['git', 'add', '--all'], $directory)->mustRun();
        new Process(['git', 'commit', '-m', 'Add incomplete version class'], $directory)->mustRun();
        $this->artisan('release:create')
            ->assertSuccessful();
    });
});

it('rejects a versionable class with an unsupported semantic version', function () {
    withinTemporaryReleaseProject(function (string $directory, Filesystem $files): void {
        $files->put($directory.'/src/ProjectVersion.php', <<<'PHP'
<?php

namespace Fixture;

use ArtisanToolbox\Maintainer\Versionable\Contracts\Versionable;

final class ProjectVersion implements Versionable
{
    public const string VERSION = '1.0.0-rc.1';
}
PHP
        );
        new Process(['git', 'add', '--all'], $directory)->mustRun();
        new Process(['git', 'commit', '-m', 'Use unsupported prerelease'], $directory)->mustRun();

        $this->artisan('release:create')
            ->expectsOutputToContain('VERSION must use MAJOR.MINOR.PATCH with an optional alpha or beta prerelease.')
            ->assertFailed();
    });
});

it('rejects a branch outside the major release pattern', function () {
    withinTemporaryReleaseProject(function (string $directory): void {
        new Process(['git', 'branch', '-m', 'main'], $directory)->mustRun();

        $this->artisan('release:create')
            ->expectsOutputToContain('The branch main is not a release branch.')
            ->assertFailed();
    });
});

it('supports the SemVer initial-development lifecycle on a zero-major branch', function () {
    withinTemporaryReleaseProject(function (string $directory, Filesystem $files): void {
        new Process(['git', 'branch', '-m', '0.x'], $directory)->mustRun();
        resolve(FakeGitHubReleaseSource::class)->releases = [];
        $this->artisan('release:create')
            ->expectsOutputToContain('Release branch')
            ->expectsOutputToContain('Selected version')
            ->assertSuccessful();

        expect($files->get($directory.'/src/ProjectVersion.php'))
            ->toContain("public const string VERSION = '0.1.0';")
            ->and(resolve(FakeGitHubReleasePublisher::class)->published)->toMatchArray([
                'version' => '0.1.0',
                'target' => '0.x',
                'prerelease' => false,
            ]);
    });
});

it('starts a major at zero when GitHub has no valid release for the branch', function () {
    withinTemporaryReleaseProject(function (string $directory, Filesystem $files): void {
        resolve(FakeGitHubReleaseSource::class)->releases = [];
        $files->put(
            $directory.'/src/ProjectVersion.php',
            str_replace("    public const string VERSION = '1.0.0';\n", '', $files->get($directory.'/src/ProjectVersion.php')),
        );
        new Process(['git', 'add', '--all'], $directory)->mustRun();
        new Process(['git', 'commit', '-m', 'Remove initial version'], $directory)->mustRun();
        $this->artisan('release:create')
            ->expectsOutputToContain('No valid release found')
            ->assertSuccessful();

        expect($files->get($directory.'/src/ProjectVersion.php'))
            ->toContain("public const string VERSION = '1.0.0';");
    });
});

it('rejects non-interactive version selection', function () {
    withinTemporaryReleaseProject(function (): void {
        $this->artisan('release:create', ['--no-interaction' => true])
            ->expectsOutputToContain('requires interactive input to select the next GitHub release version')
            ->assertFailed();
    });
});
