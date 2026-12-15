<?php

namespace App\Support\Release;

use App\Support\Git\GitWorkingTree;
use Illuminate\Filesystem\Filesystem;
use JsonException;
use RuntimeException;
use stdClass;

use function Illuminate\Filesystem\join_paths;

final readonly class PackageJsonVersionWriter
{
    public function __construct(
        private Filesystem $files,
        private GitWorkingTree $workingTree,
    ) {}

    public function canUpdate(string $projectRoot): bool
    {
        return $this->isTrackedFile($projectRoot, 'package.json');
    }

    public function shouldSyncAutomatically(string $projectRoot): bool
    {
        $manifest = json_decode($this->files->get(join_paths($projectRoot, 'package.json')));

        return ($manifest->maintainer->syncVersion ?? null) === true;
    }

    /** @return list<string> The updated filenames relative to the project root. */
    public function write(string $projectRoot, string $version): array
    {
        $filenames = ['package.json'];
        if ($this->isTrackedFile($projectRoot, 'package-lock.json')) {
            $filenames[] = 'package-lock.json';
        }

        $updates = [];
        foreach ($filenames as $filename) {
            $contents = $this->files->get(join_paths($projectRoot, $filename));
            $updated = $this->versionUpdate($filename, $contents, $version);
            if ($updated !== null) {
                $updates[$filename] = $updated;
            }
        }

        foreach ($updates as $filename => $contents) {
            throw_if(
                $this->files->put(join_paths($projectRoot, $filename), $contents) !== strlen($contents),
                RuntimeException::class,
                "Unable to write {$filename}.",
            );
        }

        return array_keys($updates);
    }

    private function isTrackedFile(string $projectRoot, string $filename): bool
    {
        $path = join_paths($projectRoot, $filename);

        return $this->files->isFile($path)
            && ! is_link($path)
            && $this->workingTree->isTracked($projectRoot, $filename);
    }

    private function versionUpdate(string $filename, string $contents, string $version): ?string
    {
        try {
            $manifest = json_decode($contents, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException("Invalid {$filename}. ".$exception->getMessage(), previous: $exception);
        }

        throw_unless($manifest instanceof stdClass, RuntimeException::class, "{$filename} must contain a JSON object.");

        $root = $filename === 'package-lock.json' ? $this->lockfileRoot($manifest) : null;
        if (($manifest->version ?? null) === $version && ($root === null || ($root->version ?? null) === $version)) {
            return null;
        }

        if ($root !== null) {
            $root->version = $version;
        }

        if (property_exists($manifest, 'version')) {
            $manifest->version = $version;
        } else {
            $manifest = (object) (['version' => $version] + get_object_vars($manifest));
        }

        $updated = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

        preg_match('/\R([ \t]+)"/', $contents, $indentation);
        $indent = $indentation[1] ?? '  ';
        $updated = preg_replace_callback('/^ +/m', static fn (array $match): string => str_repeat($indent, intdiv(strlen($match[0]), 4)), $updated) ?? $updated;
        $updated .= str_ends_with($contents, "\n") ? "\n" : '';

        if (str_contains($contents, "\r\n")) {
            $updated = str_replace("\n", "\r\n", $updated);
        }

        return $updated;
    }

    private function lockfileRoot(stdClass $lockfile): ?stdClass
    {
        if (! property_exists($lockfile, 'packages')) {
            return null;
        }

        $packages = $lockfile->packages;
        throw_unless($packages instanceof stdClass, RuntimeException::class, 'The packages field in package-lock.json must contain a JSON object.');

        if (! property_exists($packages, '')) {
            return null;
        }

        $root = $packages->{''};
        throw_unless($root instanceof stdClass, RuntimeException::class, 'The root package entry in package-lock.json must contain a JSON object.');

        return $root;
    }
}
