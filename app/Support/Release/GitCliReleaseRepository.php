<?php

namespace App\Support\Release;

use RuntimeException;
use Symfony\Component\Process\Process;

final class GitCliReleaseRepository implements ReleaseGitRepository
{
    public function head(string $projectRoot): string
    {
        return trim($this->run(['git', 'rev-parse', 'HEAD'], $projectRoot));
    }

    public function ensureLocalReference(string $projectRoot, string $reference): void
    {
        if ($this->hasCommit($projectRoot, $reference)) {
            return;
        }

        try {
            $this->run(['git', 'fetch', '--no-tags', 'origin', 'tag', $reference], $projectRoot);
        } catch (RuntimeException $exception) {
            throw new RuntimeException(
                "GitHub release tag {$reference} is not available locally and could not be fetched from origin: {$exception->getMessage()}",
                previous: $exception,
            );
        }

        throw_unless(
            $this->hasCommit($projectRoot, $reference),
            RuntimeException::class,
            "GitHub release tag {$reference} was fetched but does not resolve to a Git commit.",
        );
    }

    public function changesSince(string $projectRoot, ?string $base): ReleaseChangeSet
    {
        $base ??= $this->emptyTree($projectRoot);

        return new ReleaseChangeSet(
            $this->run(['git', 'diff', '--no-ext-diff', '--no-color', '--find-renames', $base, '--', '.'], $projectRoot),
            trim($this->run(['git', 'log', '--format=%h%x09%s', "{$base}..HEAD"], $projectRoot)),
        );
    }

    public function stageAll(string $projectRoot): void
    {
        $this->run(['git', 'add', '--all', '--', '.'], $projectRoot);
    }

    public function commit(string $projectRoot, string $version): string
    {
        return trim($this->run(['git', 'commit', '--message', "chore(release): prepare {$version}"], $projectRoot));
    }

    public function push(string $projectRoot, string $commit, string $branch): void
    {
        $this->pushReference($projectRoot, $commit, "refs/heads/{$branch}");
    }

    public function originFingerprint(string $projectRoot): string
    {
        return hash('sha256', trim($this->run(['git', 'remote', 'get-url', '--push', '--all', 'origin'], $projectRoot)));
    }

    public function githubOrigin(string $projectRoot): string
    {
        $fetch = $this->githubRepository(trim($this->run(['git', 'remote', 'get-url', '--all', 'origin'], $projectRoot)));
        $push = $this->githubRepository(trim($this->run(['git', 'remote', 'get-url', '--push', '--all', 'origin'], $projectRoot)));
        throw_unless(
            $fetch !== null && $fetch === $push,
            RuntimeException::class,
            'Set one GitHub fetch URL and one push URL for origin. Both must identify the same repository.',
        );

        return $fetch;
    }

    public function pushReleaseCommit(string $projectRoot, ReleaseCommit $release): void
    {
        $this->assertReleaseOrigin($projectRoot, $release);
        $this->push($projectRoot, $release->commit, $release->branch);
    }

    public function pushReleaseTag(string $projectRoot, PreparedRelease $release): void
    {
        $this->assertReleaseOrigin($projectRoot, $release);
        $this->pushReference($projectRoot, $release->commit, "refs/tags/{$release->version}");
    }

    public function rollback(string $projectRoot, string $reference): void
    {
        $this->run(['git', 'reset', '--hard', $reference], $projectRoot);
        $this->run(['git', 'clean', '-fd'], $projectRoot);
    }

    private function githubRepository(string $url): ?string
    {
        $pattern = '~^(?:(?<scheme>https?|ssh)://(?:[^/@\s]+@)?|git@)(?<host>[a-zA-Z0-9.-]+)(?::(?<port>[0-9]+))?[/:](?<owner>[a-zA-Z0-9_.-]+)/(?<repository>[a-zA-Z0-9_.-]+)/?\z~i';
        if (preg_match($pattern, $url, $matches, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }

        $scheme = strtolower($matches['scheme'] ?? 'ssh');
        $host = strtolower($matches['host']);
        $port = $matches['port'] === null ? null : (int) $matches['port'];
        if ($scheme === 'ssh' && $host === 'ssh.github.com' && $port === 443) {
            $host = 'github.com';
        }
        if (($scheme === 'https' && $port !== null && $port !== 443) || ($scheme === 'http' && $port !== null && $port !== 80)) {
            $host .= ':'.$port;
        }

        return $host.'/'.strtolower($matches['owner'].'/'.preg_replace('/\.git\z/i', '', $matches['repository']));
    }

    private function assertReleaseOrigin(string $projectRoot, ReleaseCommit $release): void
    {
        throw_unless(
            $this->githubOrigin($projectRoot) === $release->repository,
            RuntimeException::class,
            'Origin changed after the release commit was prepared.',
        );
    }

    private function pushReference(string $projectRoot, string $commit, string $reference): void
    {
        $this->run([
            'git', '-c', 'push.followTags=false', '-c', 'remote.origin.mirror=false',
            'push', '--no-force', '--no-follow-tags', '--recurse-submodules=no',
            '--', 'origin', "{$commit}:{$reference}",
        ], $projectRoot);
    }

    private function emptyTree(string $projectRoot): string
    {
        $process = new Process(['git', 'hash-object', '-t', 'tree', '--stdin'], $projectRoot, input: '');
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException(trim($process->getErrorOutput()) ?: 'Git could not create the empty tree reference.');
        }

        return trim($process->getOutput());
    }

    private function hasCommit(string $projectRoot, string $reference): bool
    {
        $process = new Process(['git', 'rev-parse', '--verify', '--quiet', "{$reference}^{commit}"], $projectRoot);
        $process->run();

        return $process->isSuccessful();
    }

    /**
     * @param  list<string>  $command
     */
    private function run(array $command, string $projectRoot): string
    {
        $process = new Process($command, $projectRoot);
        $process->setTimeout(null);
        $process->run();

        if (! $process->isSuccessful()) {
            $message = trim($process->getErrorOutput()) ?: trim($process->getOutput());

            throw new RuntimeException($message !== '' ? $message : 'Git could not complete the release operation.');
        }

        return $process->getOutput();
    }
}
