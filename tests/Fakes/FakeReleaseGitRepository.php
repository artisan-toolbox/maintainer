<?php

namespace Tests\Fakes;

use App\Support\Release\GitCliReleaseRepository;
use App\Support\Release\PreparedRelease;
use App\Support\Release\ReleaseChangeSet;
use App\Support\Release\ReleaseCommit;
use App\Support\Release\ReleaseGitRepository;

final class FakeReleaseGitRepository implements ReleaseGitRepository
{
    public bool $staged = false;

    public bool $committed = false;

    public bool $pushed = false;

    /** @var list<string> */
    public array $branchPushes = [];

    public bool $useRealCommits = false;

    public ?ReleaseCommit $pushedWorkCommit = null;

    public ?PreparedRelease $pushedRelease = null;

    public ?PreparedRelease $taggedRelease = null;

    public string $origin = 'github.com/example/project';

    public bool $rolledBack = false;

    public ?string $changelogWhenStaged = null;

    /** @var list<string> */
    public array $ensuredReferences = [];

    public function head(string $projectRoot): string
    {
        if ($this->useRealCommits) {
            return (new GitCliReleaseRepository)->head($projectRoot);
        }

        return $this->committed ? str_repeat('a', 40) : 'baseline-head';
    }

    public function ensureLocalReference(string $projectRoot, string $reference): void
    {
        $this->ensuredReferences[] = $reference;
    }

    public function changesSince(string $projectRoot, ?string $base): ReleaseChangeSet
    {
        if ($this->useRealCommits) {
            return (new GitCliReleaseRepository)->changesSince($projectRoot, $base);
        }

        return new ReleaseChangeSet(
            'diff --git a/src/ProjectVersion.php b/src/ProjectVersion.php',
            'abc1234 Add the release workflow',
        );
    }

    public function stageAll(string $projectRoot): void
    {
        $path = $projectRoot.'/CHANGELOG.md';
        $contents = is_file($path) ? file_get_contents($path) : null;
        $this->changelogWhenStaged = is_string($contents) ? $contents : null;
        $this->staged = true;

        if ($this->useRealCommits) {
            (new GitCliReleaseRepository)->stageAll($projectRoot);
        }
    }

    public function commit(string $projectRoot, string $version): string
    {
        $this->committed = true;

        if ($this->useRealCommits) {
            return (new GitCliReleaseRepository)->commit($projectRoot, $version);
        }

        return "abc1234 chore(release): prepare {$version}";
    }

    public function githubOrigin(string $projectRoot): string
    {
        return $this->origin;
    }

    public function push(string $projectRoot, string $commit, string $branch): void
    {
        $this->branchPushes[] = $commit;
        $this->pushed = true;
    }

    public function originFingerprint(string $projectRoot): string
    {
        return hash('sha256', $this->origin);
    }

    public function pushReleaseCommit(string $projectRoot, ReleaseCommit $release): void
    {
        $this->branchPushes[] = $release->commit;
        $this->pushed = true;
        if ($release instanceof PreparedRelease) {
            $this->pushedRelease = $release;
        } else {
            $this->pushedWorkCommit = $release;
        }
    }

    public function pushReleaseTag(string $projectRoot, PreparedRelease $release): void
    {
        $this->taggedRelease = $release;
    }

    public function rollback(string $projectRoot, string $reference): void
    {
        $this->rolledBack = true;

        if ($this->useRealCommits) {
            (new GitCliReleaseRepository)->rollback($projectRoot, $reference);
        }
    }
}
