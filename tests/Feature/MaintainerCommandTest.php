<?php

use App\Commands\MaintainerCommand;
use App\Support\MaintainerBanner;
use ArtisanToolbox\Maintainer\Maintainer;
use ArtisanToolbox\Maintainer\Quality\Contracts\RunsPestCheck;
use ArtisanToolbox\Maintainer\Quality\Contracts\RunsPhpStanCheck;
use ArtisanToolbox\Maintainer\Quality\Contracts\RunsPintCheck;
use ArtisanToolbox\Maintainer\Quality\Contracts\RunsVitePlusCheck;
use ArtisanToolbox\Maintainer\Quality\Contracts\RunsVitePlusTest;
use ArtisanToolbox\Maintainer\Quality\Contracts\RunsVueTscCheck;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Laravel\Prompts\Key;
use Laravel\Prompts\MultiSelectPrompt;
use Laravel\Prompts\SelectPrompt;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Helper;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

beforeEach(function () {
    MultiSelectPrompt::fallbackWhen(true);
    SelectPrompt::fallbackWhen(true);
});

/**
 * @return array<string, string>
 */
function maintainerMenuOptions(string $constant): array
{
    $options = new ReflectionClass(MaintainerCommand::class)->getConstant($constant);

    throw_unless(is_array($options), RuntimeException::class, "Maintainer menu constant {$constant} must contain an array.");

    foreach ($options as $command => $label) {
        throw_if(! is_string($command) || ! is_string($label), RuntimeException::class, "Maintainer menu constant {$constant} must map command names to labels.");
    }

    return $options;
}

function maintainerMenuBackSignal(): string
{
    $signal = new ReflectionClass(MaintainerCommand::class)->getConstant('BACK_SIGNAL');

    throw_unless(is_string($signal), RuntimeException::class, 'The Maintainer menu back signal must be a string.');

    return $signal;
}

function installMaintainerMenuQualityBinaries(string $directory, Filesystem $files): void
{
    foreach (['pint', 'pest'] as $binary) {
        $windows = PHP_OS_FAMILY === 'Windows';
        $path = $directory.'/vendor/bin/'.$binary.($windows ? '.bat' : '');
        $script = $windows
            ? "@echo off\r\nexit /b 0\r\n"
            : "#!/bin/sh\nexit 0\n";

        $files->put($path, $script);
        chmod($path, 0755);
    }
}

it('registers the Maintainer workflow menu as the default command', function () {
    $commands = $this->app->make(Kernel::class)->all();

    expect($commands)
        ->toHaveKey('maintainer')
        ->not->toHaveKey('init')
        ->and($commands['maintainer']->getDescription())
        ->toBe('Open the Maintainer workflow menu')
        ->and(config('commands.default'))
        ->toBe(MaintainerCommand::class);
});

it('groups the available maintenance workflows into sections', function () {
    expect(array_keys(maintainerMenuOptions('SECTIONS')))->toBe([
        'quality',
        'configuration',
        'deployment',
        'versioning',
        'exit',
    ])->and(array_keys(maintainerMenuOptions('VERSIONING_WORKFLOWS')))->toBe([
        'commit',
        'diff:html',
        'release:create',
        'readme:update',
        'push',
    ])->and(array_keys(maintainerMenuOptions('CONFIGURATION_WORKFLOWS')))->toBe([
        'config:publish',
        'ssh:key',
        'ssh:public',
    ])->and(array_keys(maintainerMenuOptions('CODE_QUALITY_WORKFLOWS')))->toBe([
        'quality:fix',
        'quality:check',
    ])->and(array_keys(maintainerMenuOptions('DEPLOYMENT_WORKFLOWS')))->toBe([
        'deploy',
        'deploy:unlock',
        'deploy:run',
    ]);
});

it('accepts arrow keys and Enter while the opening banner is still animating', function () {
    $input = new InputStream;
    $process = new Process(
        ['sh', '-c', 'stty rows 24 cols 66 && exec "$@"', 'menu', PHP_BINARY, base_path('maintainer')],
        env: ['TERM' => 'xterm-256color', 'NO_COLOR' => false, 'CI' => false, 'COLUMNS' => false, 'LINES' => false],
        input: $input,
        timeout: 10,
    );

    $output = '';
    $moved = false;
    $process->setPty(true)->mustRun(function (string $type, string $chunk) use ($input, &$output, &$moved) {
        $output .= $chunk;

        if (! $moved && str_contains($output, '5 - Exit')) {
            $input->write(Key::UP);
            $moved = true;
        }

        if (! $input->isClosed() && substr_count($output, '5 - Exit') >= 2 && substr_count($output, Maintainer::VERSION) >= 2) {
            $input->write(Key::ENTER);
            $input->close();
        }
    });

    $frames = new MaintainerBanner()->frames(64, decorated: true, animate: true);
    $plainOutput = Helper::removeDecoration(new OutputFormatter, $output);
    preg_match_all('/└─+┘/u', $plainOutput, $bottomBorders);

    expect(substr_count($output, Maintainer::VERSION))->toBeGreaterThan(1)->toBeLessThan(count($frames))
        ->and(substr_count($output, '5 - Exit'))->toBe(3)
        ->and(array_map(mb_strwidth(...), array_slice($bottomBorders[0], 0, 2)))->toBe([64, 64]);
})->skipOnWindows();

it('returns from a cancelled submenu to the main menu', function () {
    $sections = maintainerMenuOptions('SECTIONS');

    $this->artisan('maintainer')
        ->expectsOutputToContain(Maintainer::VERSION)
        ->expectsChoice('What would you like to manage?', 'versioning', $sections)
        ->expectsChoice('Choose a versioning workflow', maintainerMenuBackSignal(), maintainerMenuOptions('VERSIONING_WORKFLOWS'))
        ->expectsChoice('What would you like to manage?', 'exit', $sections)
        ->expectsOutputToContain('Main Menu › Versioning')
        ->assertSuccessful();
});

it('runs the selected code-quality workflow and tools', function () {
    withinTemporaryProject(function (string $directory, Filesystem $files) {
        installMaintainerMenuQualityBinaries($directory, $files);
        $files->put($directory.'/pint.json', "{}\n");
        $files->put($directory.'/phpunit.xml', "<phpunit/>\n");

        $toolOptions = [
            RunsPestCheck::class => 'Pest',
            RunsPintCheck::class => 'Pint test',
            RunsVitePlusCheck::class => 'Vite+ Check',
            RunsVitePlusTest::class => 'Vite+ Test',
            RunsVueTscCheck::class => 'vue-tsc',
            RunsPhpStanCheck::class => 'PHPStan',
        ];

        $this->artisan('maintainer')
            ->expectsChoice('What would you like to manage?', 'quality', maintainerMenuOptions('SECTIONS'))
            ->expectsChoice('Choose a code-quality workflow', 'quality:check', maintainerMenuOptions('CODE_QUALITY_WORKFLOWS'))
            ->expectsChoice('Choose tools for CI checks', [
                RunsPestCheck::class,
                RunsPintCheck::class,
            ], $toolOptions)
            ->expectsOutputToContain('Main Menu › Code Quality')
            ->expectsOutputToContain('CI checks completed successfully: 2 run, 0 skipped.')
            ->assertSuccessful();

        $this->assertCommandCalled('quality:check');
    });
});

it('rejects non-interactive execution and explains how to run a workflow directly', function () {
    $this->artisan('maintainer', ['--no-interaction' => true])
        ->doesntExpectOutputToContain(Maintainer::VERSION)
        ->expectsOutputToContain('The maintainer command requires interactive input.')
        ->assertFailed();

    $this->assertCommandNotCalled('release:create');
});

it('updates the managed README from the versioning menu without running a release', function () {
    withinTemporaryProject(function (string $directory, Filesystem $files): void {
        $files->put($directory.'/composer.json', '{"autoload":{"psr-4":{"MenuFixture\\\\":"src/"}}}');
        $files->makeDirectory($directory.'/src');
        $files->put($directory.'/src/ProjectVersion.php', <<<'PHP'
            <?php

            namespace MenuFixture;

            use ArtisanToolbox\Maintainer\Versionable\Contracts\Versionable;
            use ArtisanToolbox\Maintainer\Versionable\Contracts\WithReadmeHead;
            use ArtisanToolbox\Maintainer\Versionable\Readme\Badge;
            use ArtisanToolbox\Maintainer\Versionable\Readme\Head;

            final class ProjectVersion implements Versionable, WithReadmeHead
            {
                public const string VERSION = '1.2.0-beta.1';

                public function readmeHead(): Head
                {
                    return (new Head)->withTitle('Menu Fixture')
                        ->addBadge(Badge::releaseVersion('https://example.com/releases'));
                }
            }
            PHP);
        $readme = $directory.'/README.md';
        $files->put($readme, "## Installation\n\nKeep these instructions.\n");

        $this->artisan('maintainer')
            ->expectsChoice('What would you like to manage?', 'versioning', maintainerMenuOptions('SECTIONS'))
            ->expectsChoice('Choose a versioning workflow', 'readme:update', maintainerMenuOptions('VERSIONING_WORKFLOWS'))
            ->expectsOutputToContain('Updated the README header.')
            ->assertSuccessful();

        $this->assertCommandCalled('readme:update');
        $this->assertCommandNotCalled('release:create');
        expect($files->get($readme))
            ->toContain('<h1>Menu Fixture</h1>', 'version-1.2.0--beta.1-blue')
            ->toEndWith("## Installation\n\nKeep these instructions.\n");

        $this->artisan('readme:update', ['--no-interaction' => true])
            ->expectsOutputToContain('The README header is already up to date.')
            ->assertSuccessful();
    });
});
