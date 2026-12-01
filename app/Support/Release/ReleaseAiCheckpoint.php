<?php

namespace App\Support\Release;

use Closure;
use Illuminate\Filesystem\Filesystem;
use RuntimeException;
use Symfony\Component\Process\Process;

final readonly class ReleaseAiCheckpoint
{
    private function __construct(private string $directory, private Filesystem $files) {}

    public static function forProject(string $projectRoot): self
    {
        $process = new Process(
            ['git', 'rev-parse', '--path-format=absolute', '--git-path', 'maintainer-release-ai'],
            $projectRoot,
        );
        $path = trim($process->mustRun()->getOutput());

        throw_if($path === '', RuntimeException::class, 'Git could not locate the release AI checkpoint directory.');

        return new self($path, new Filesystem);
    }

    /**
     * @template TResult
     *
     * @param  array<string, string|null>  $identity
     * @param  Closure(): array<array-key, mixed>  $request
     * @param  Closure(array<array-key, mixed>): TResult  $validate
     * @return TResult
     */
    public function remember(string $operation, array $identity, Closure $request, Closure $validate): mixed
    {
        $key = hash('sha256', serialize([$operation, $identity]));
        $path = $this->directory.'/'.$key.'.json';

        if ($this->files->isFile($path)) {
            $payload = json_decode($this->files->get($path), true);

            if (is_array($payload)) {
                try {
                    return $validate($payload);
                } catch (RuntimeException) {
                }
            }
        }

        $payload = $request();
        $result = $validate($payload);
        $this->files->ensureDirectoryExists($this->directory, 0700);
        $this->files->replace($path, json_encode($payload, JSON_THROW_ON_ERROR), 0600);

        return $result;
    }

    public function clear(): void
    {
        $this->files->deleteDirectory($this->directory);
    }

    public function hasResults(): bool
    {
        return $this->files->isDirectory($this->directory);
    }
}
