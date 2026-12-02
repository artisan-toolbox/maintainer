<?php

namespace App\Support\Release;

readonly class ReleaseCommit
{
    /** @param non-empty-list<GitHubReleaseWorkflow> $workflows */
    public function __construct(
        public string $repository,
        public array $workflows,
        public string $branch,
        public string $commit,
    ) {}

    /** @param list<GitHubReleaseWorkflow> $workflows */
    public function requiresWorkflows(array $workflows): bool
    {
        if (count($this->workflows) !== count($workflows)) {
            return false;
        }

        return array_all($this->workflows, static fn (GitHubReleaseWorkflow $required): bool => array_any(
            $workflows,
            $required->matches(...),
        ));
    }
}
