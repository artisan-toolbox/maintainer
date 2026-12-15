<?php

use App\Support\Git\GitWorkingTree;
use App\Support\Release\PackageJsonVersionWriter;
use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

it('synchronizes the root version in a tracked npm lockfile', function (int $lockfileVersion): void {
    withinTemporaryProject(function (string $directory, Filesystem $files) use ($lockfileVersion): void {
        $manifest = ['name' => 'project', 'version' => '1.0.0', 'dependencies' => ['example' => '^4.0']];
        $dependency = [
            'version' => '4.2.1',
            'resolved' => 'https://registry.npmjs.org/example/-/example-4.2.1.tgz',
            'integrity' => 'sha512-test',
        ];
        $lock = ['name' => 'project', 'version' => '1.0.0', 'lockfileVersion' => $lockfileVersion];

        if ($lockfileVersion !== 1) {
            $lock['packages'] = [
                '' => $manifest,
                'packages/workspace' => ['name' => 'workspace', 'version' => '1.0.0'],
                'node_modules/example' => $dependency,
            ];
        }

        if ($lockfileVersion !== 3) {
            $lock['dependencies'] = ['example' => $dependency];
        }

        $manifestPath = $directory.'/package.json';
        $lockPath = $directory.'/package-lock.json';
        $files->put($manifestPath, json_encode($manifest, JSON_THROW_ON_ERROR));
        $files->put($lockPath, json_encode($lock, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
        new Process(['git', 'init'], $directory)->mustRun();
        new Process(['git', 'add', '--', 'package.json', 'package-lock.json'], $directory)->mustRun();
        $writer = new PackageJsonVersionWriter($files, new GitWorkingTree);

        $writer->write($directory, '1.1.0-beta.2');

        $manifest['version'] = $lock['version'] = '1.1.0-beta.2';
        if ($lockfileVersion !== 1) {
            $lock['packages']['']['version'] = '1.1.0-beta.2';
        }

        expect(json_decode($files->get($manifestPath), true, flags: JSON_THROW_ON_ERROR))->toBe($manifest)
            ->and(json_decode($files->get($lockPath), true, flags: JSON_THROW_ON_ERROR))->toBe($lock);
    });
})->with([1, 2, 3]);

it('repairs stale lock versions when the manifest is already current', function (): void {
    withinTemporaryProject(function (string $directory, Filesystem $files): void {
        $manifestPath = $directory.'/package.json';
        $lockPath = $directory.'/package-lock.json';
        $manifest = "{\r\n\t\"version\": \"2.0.0\"\r\n}\r\n";
        $files->put($manifestPath, $manifest);
        $files->put($lockPath, "{\r\n\t\"version\": \"1.0.0\",\r\n\t\"packages\": {\r\n\t\t\"\": {}\r\n\t}\r\n}\r\n");
        new Process(['git', 'init'], $directory)->mustRun();
        new Process(['git', 'add', '--', 'package.json', 'package-lock.json'], $directory)->mustRun();
        $writer = new PackageJsonVersionWriter($files, new GitWorkingTree);

        expect($writer->write($directory, '2.0.0'))->toBe(['package-lock.json']);

        expect($files->get($manifestPath))->toBe($manifest)
            ->and($files->get($lockPath))->toBe("{\r\n\t\"version\": \"2.0.0\",\r\n\t\"packages\": {\r\n\t\t\"\": {\r\n\t\t\t\"version\": \"2.0.0\"\r\n\t\t}\r\n\t}\r\n}\r\n")
            ->and($writer->write($directory, '2.0.0'))->toBe([]);
    });
});

it('does not change a root npm lockfile that is not tracked by Git', function (): void {
    withinTemporaryProject(function (string $directory, Filesystem $files): void {
        $lockPath = $directory.'/package-lock.json';
        $lock = '{"version":"1.0.0"}';
        $files->put($directory.'/package.json', $lock);
        $files->put($lockPath, $lock);
        new Process(['git', 'init'], $directory)->mustRun();
        new Process(['git', 'add', '--', 'package.json'], $directory)->mustRun();

        new PackageJsonVersionWriter($files, new GitWorkingTree)->write($directory, '2.0.0');

        expect($files->get($lockPath))->toBe($lock);
    });
});

it('rejects an invalid tracked lockfile before changing the manifest', function (string $lock): void {
    withinTemporaryProject(function (string $directory, Filesystem $files) use ($lock): void {
        $manifestPath = $directory.'/package.json';
        $lockPath = $directory.'/package-lock.json';
        $manifest = '{"version":"1.0.0"}';
        $files->put($manifestPath, $manifest);
        $files->put($lockPath, $lock);
        new Process(['git', 'init'], $directory)->mustRun();
        new Process(['git', 'add', '--', 'package.json', 'package-lock.json'], $directory)->mustRun();
        $writer = new PackageJsonVersionWriter($files, new GitWorkingTree);

        expect(fn () => $writer->write($directory, '2.0.0'))->toThrow(RuntimeException::class, 'package-lock.json')
            ->and($files->get($manifestPath))->toBe($manifest)
            ->and($files->get($lockPath))->toBe($lock);
    });
})->with([
    'invalid JSON' => ['{'],
    'non-object lockfile' => ['[]'],
    'non-object packages map' => ['{"packages":[]}'],
    'non-object root entry' => ['{"packages":{"":null}}'],
]);
