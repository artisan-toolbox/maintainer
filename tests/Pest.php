<?php

use ArtisanToolbox\Maintainer\Quality\Contracts\RunsPestCheck;
use ArtisanToolbox\Maintainer\Quality\Contracts\RunsPhpStanCheck;
use ArtisanToolbox\Maintainer\Quality\Contracts\RunsPintCheck;
use ArtisanToolbox\Maintainer\Quality\Contracts\RunsPintFix;
use ArtisanToolbox\Maintainer\Quality\Contracts\RunsRectorFix;
use ArtisanToolbox\Maintainer\Quality\Contracts\RunsVitePlusCheck;
use ArtisanToolbox\Maintainer\Quality\Contracts\RunsVitePlusCheckFix;
use ArtisanToolbox\Maintainer\Quality\Contracts\RunsVitePlusTest;
use ArtisanToolbox\Maintainer\Quality\Contracts\RunsVueTscCheck;
use Deployer\Deployer;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Arr;
use Illuminate\Support\Env;
use Illuminate\Support\Str;
use Tests\TestCase;

use function Illuminate\Filesystem\join_paths;

require_once __DIR__.'/Support/DeployerTasks.php';

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "uses()" function to bind a different classes or traits.
|
*/

uses(TestCase::class)->in('Feature');

uses()->beforeEach(function () {
    $this->files = new Filesystem;
    $this->directory = temporaryTestDirectory('maintainer-deployer-');
    $this->originalIdentityFile = getenv('MAINTAINER_SSH_IDENTITY_FILE');
    $this->files->makeDirectory($this->directory, recursive: true);
    putenv('MAINTAINER_SSH_IDENTITY_FILE');
})->afterEach(function () {
    Deployer::resetInstance();
    deleteTemporaryDirectory($this->directory);

    if ($this->originalIdentityFile === false) {
        putenv('MAINTAINER_SSH_IDENTITY_FILE');
    } else {
        putenv('MAINTAINER_SSH_IDENTITY_FILE='.$this->originalIdentityFile);
    }
})->in('Unit/Deployer');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something(): void
{
    // ..
}

function temporaryTestDirectory(string $prefix): string
{
    return join_paths(sys_get_temp_dir(), $prefix.Str::uuid());
}

function distributedMaintainerExecutable(): string
{
    return getenv('MAINTAINER_TEST_PHAR') ?: dirname(__DIR__).'/builds/maintainer';
}

/**
 * @return array<string, mixed>
 */
function defaultMaintainerConfigurationFixture(): array
{
    return [
        'ai' => [
            'providers' => [
                'commit_message' => 'openai',
                'release_type_suggestion' => 'openai',
                'release_notes' => 'openai',
                'release_changelog_update' => 'openai',
            ],
            'models' => [
                'commit_message' => null,
                'release_type_suggestion' => null,
                'release_notes' => null,
                'release_changelog_update' => null,
            ],
            'local_feedback_locale' => null,
            'project_locale' => 'en',
        ],
        'git' => [
            'diff' => [
                'output_format' => 'line_by_line',
            ],
        ],
        'release' => [
            'workflow' => null,
            'workflow_timeout_seconds' => 900,
        ],
        'quality' => [
            'fix' => [
                RunsRectorFix::class,
                RunsPintFix::class,
                RunsVitePlusCheckFix::class,
            ],
            'test' => [
                RunsPestCheck::class,
                RunsPintCheck::class,
                RunsVitePlusCheck::class,
                RunsVitePlusTest::class,
                RunsVueTscCheck::class,
                RunsPhpStanCheck::class,
            ],
            'pest' => [
                'parallel' => false,
            ],
            'phpstan' => [
                'memory_limit' => '2G',
            ],
        ],
    ];
}

/**
 * @param  array<string, mixed>  $configuration
 */
function putPhpConfiguration(
    Filesystem $files,
    string $path,
    array $configuration,
): void {
    $files->ensureDirectoryExists(dirname($path));
    $files->put(
        $path,
        "<?php\n\nreturn ".var_export($configuration, true).";\n",
    );
}

function forgetTestEnvironmentVariable(string $name): void
{
    Env::getRepository()->clear($name);
    putenv($name);
    Arr::forget($_ENV, $name);
    Arr::forget($_SERVER, $name);
}

function deleteTemporaryDirectory(string $directory): void
{
    if (DIRECTORY_SEPARATOR === '\\' && is_dir($directory)) {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            chmod($item->getPathname(), 0777);
        }

        chmod($directory, 0777);
    }

    (new Filesystem)->deleteDirectory($directory);
}

function withinTemporaryProject(
    Closure $callback,
    string $workingDirectory = '.',
    bool $exposeComposerProxy = true,
): void {
    $files = new Filesystem;
    $originalWorkingDirectory = getcwd();
    $temporaryDirectory = temporaryTestDirectory('maintainer-');
    $hadComposerAutoloadPath = array_key_exists('_composer_autoload_path', $GLOBALS);
    $originalComposerAutoloadPath = $GLOBALS['_composer_autoload_path'] ?? null;

    $files->makeDirectory($temporaryDirectory.'/vendor/bin', recursive: true);
    $files->put($temporaryDirectory.'/composer.json', "{}\n");
    $files->put($temporaryDirectory.'/vendor/autoload.php', "<?php\n");

    if ($workingDirectory !== '.') {
        $files->makeDirectory($temporaryDirectory.'/'.$workingDirectory, recursive: true, force: true);
    }

    if ($exposeComposerProxy) {
        $GLOBALS['_composer_autoload_path'] = $temporaryDirectory.'/vendor/autoload.php';
    } else {
        unset($GLOBALS['_composer_autoload_path']);
    }

    chdir($temporaryDirectory.'/'.$workingDirectory);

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
