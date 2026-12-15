<?php

namespace App\Support\Release;

final class ReleaseWorktreeRollback
{
    private ?ReleaseGitRepository $git = null;

    private ?string $projectRoot = null;

    private ?string $baseline = null;

    private bool $attempted = false;

    public function arm(ReleaseGitRepository $git, string $projectRoot, string $baseline): void
    {
        $this->git = $git;
        $this->projectRoot = $projectRoot;
        $this->baseline = $baseline;
        $this->attempted = false;
    }

    public function isArmed(): bool
    {
        return $this->git !== null && $this->projectRoot !== null && $this->baseline !== null;
    }

    public function rollback(): bool
    {
        $git = $this->git;
        $projectRoot = $this->projectRoot;
        $baseline = $this->baseline;

        if ($git === null || $projectRoot === null || $baseline === null || $this->attempted) {
            return false;
        }

        $this->attempted = true;
        $git->rollback($projectRoot, $baseline);

        return true;
    }

    public function disarm(): void
    {
        $this->git = null;
        $this->projectRoot = null;
        $this->baseline = null;
        $this->attempted = false;
    }
}
