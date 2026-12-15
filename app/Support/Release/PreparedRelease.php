<?php

namespace App\Support\Release;

final readonly class PreparedRelease extends ReleaseCommit
{
    /** @param list<GitHubReleaseWorkflow> $workflows */
    public function __construct(
        string $repository,
        array $workflows,
        string $branch,
        string $commit,
        public string $currentVersion,
        public string $version,
        public string $title,
        public string $body,
        public ?string $originFingerprint = null,
    ) {
        parent::__construct($repository, $workflows, $branch, $commit);
    }

    /** @param list<GitHubReleaseWorkflow> $workflows */
    public function withWorkflows(array $workflows): self
    {
        return new self(
            $this->repository,
            $workflows,
            $this->branch,
            $this->commit,
            $this->currentVersion,
            $this->version,
            $this->title,
            $this->body,
            $this->originFingerprint,
        );
    }
}
