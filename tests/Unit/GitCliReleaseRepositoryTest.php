<?php

use App\Support\Release\GitCliReleaseRepository;
use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

use function Illuminate\Filesystem\join_paths;

it('fetches a GitHub release tag that is missing from the local clone', function () {
    $files = new Filesystem;
    $directory = temporaryTestDirectory('maintainer-release-tag-');
    $remote = join_paths($directory, 'remote.git');
    $project = join_paths($directory, 'project');
    $files->makeDirectory($project, recursive: true);

    try {
        new Process(['git', 'init', '--bare', $remote])->mustRun();

        foreach ([
            ['init', '--initial-branch=1.x'],
            ['config', 'user.name', 'Maintainer Tests'],
            ['config', 'user.email', 'maintainer@example.com'],
        ] as $arguments) {
            new Process(['git', ...$arguments], $project)->mustRun();
        }

        $files->put($project.'/release.txt', "released\n");

        foreach ([
            ['add', '.'],
            ['commit', '-m', 'Release beta'],
            ['tag', '1.0.0-beta.1'],
            ['remote', 'add', 'origin', $remote],
            ['push', 'origin', 'HEAD', '--tags'],
            ['tag', '--delete', '1.0.0-beta.1'],
        ] as $arguments) {
            new Process(['git', ...$arguments], $project)->mustRun();
        }

        $missing = new Process(['git', 'rev-parse', '--verify', '--quiet', '1.0.0-beta.1^{commit}'], $project);
        $missing->run();
        expect($missing->isSuccessful())->toBeFalse();

        (new GitCliReleaseRepository)->ensureLocalReference($project, '1.0.0-beta.1');

        $resolved = new Process(['git', 'rev-parse', '--verify', '--quiet', '1.0.0-beta.1^{commit}'], $project);
        $resolved->run();

        expect($resolved->isSuccessful())->toBeTrue();
    } finally {
        deleteTemporaryDirectory($directory);
    }
});

it('keeps an existing local release tag without requiring a remote', function () {
    withinTemporaryProject(function (string $directory): void {
        foreach ([
            ['init', '--initial-branch=1.x'],
            ['config', 'user.name', 'Maintainer Tests'],
            ['config', 'user.email', 'maintainer@example.com'],
            ['add', '.'],
            ['commit', '-m', 'Release beta'],
            ['tag', '1.0.0-beta.1'],
        ] as $arguments) {
            new Process(['git', ...$arguments], $directory)->mustRun();
        }

        (new GitCliReleaseRepository)->ensureLocalReference($directory, '1.0.0-beta.1');

        expect(true)->toBeTrue();
    });
});

it('reports an actionable error when a missing release tag cannot be fetched', function () {
    withinTemporaryProject(function (string $directory): void {
        new Process(['git', 'init', '--initial-branch=1.x'], $directory)->mustRun();

        expect(fn () => (new GitCliReleaseRepository)->ensureLocalReference($directory, '1.0.0-beta.1'))
            ->toThrow(RuntimeException::class, 'GitHub release tag 1.0.0-beta.1 is not available locally and could not be fetched from origin');
    });
});

it('allows equivalent GitHub origins and rejects a different push repository', function (string $pushUrl) {
    withinTemporaryProject(function (string $directory) use ($pushUrl): void {
        new Process(['git', 'init'], $directory)->mustRun();
        new Process(['git', 'remote', 'add', 'origin', 'https://github.com:443/Example/Project/'], $directory)->mustRun();
        new Process(['git', 'remote', 'set-url', '--push', 'origin', $pushUrl], $directory)->mustRun();

        $git = new GitCliReleaseRepository;
        expect($git->githubOrigin($directory))->toBe('github.com/example/project');

        new Process(['git', 'remote', 'set-url', '--push', 'origin', 'git@github.com:example/another.git'], $directory)->mustRun();
        expect(fn () => $git->githubOrigin($directory))->toThrow(RuntimeException::class, 'Both must identify the same repository.');
    });
})->with([
    'HTTPS' => 'https://github.com/example/project.git',
    'SSH shorthand' => 'git@github.com:example/project.git',
    'SSH default port' => 'ssh://git@github.com:22/example/project.git',
    'SSH over HTTPS port' => 'ssh://git@ssh.github.com:443/example/project.git',
]);

it('pushes the selected release commit without following local tags', function () {
    withinTemporaryProject(function (string $directory, Filesystem $files): void {
        $remote = $directory.'/remote.git';
        $project = $directory.'/project';
        $files->makeDirectory($project);
        new Process(['git', 'init', '--bare', $remote])->mustRun();

        foreach ([
            ['init', '--initial-branch=1.x'],
            ['config', 'user.name', 'Maintainer Tests'],
            ['config', 'user.email', 'maintainer@example.com'],
            ['config', 'push.followTags', 'true'],
            ['remote', 'add', 'origin', $remote],
            ['commit', '--allow-empty', '-m', 'Work commit'],
            ['commit', '--allow-empty', '-m', 'Release commit'],
            ['tag', '-a', '1.0.0', '-m', 'Release tag'],
        ] as $arguments) {
            new Process(['git', ...$arguments], $project)->mustRun();
        }

        $git = new GitCliReleaseRepository;
        $releaseCommit = $git->head($project);
        new Process(['git', 'commit', '--allow-empty', '-m', 'Later commit'], $project)->mustRun();

        $git->push($project, $releaseCommit, '1.x');

        expect(trim(new Process(['git', 'rev-parse', 'refs/heads/1.x'], $remote)->mustRun()->getOutput()))
            ->toBe($releaseCommit)
            ->and(new Process(['git', 'tag', '--list'], $remote)->mustRun()->getOutput())->toBe('');
    });
});
