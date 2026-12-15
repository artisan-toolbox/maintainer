<?php

namespace App\Support\Release;

interface GitHubReleasePublisher
{
    public function repository(string $projectRoot): string;

    public function pushTag(string $projectRoot, string $repository, string $tag, string $commit): void;

    public function publish(
        string $projectRoot,
        string $version,
        string $target,
        string $title,
        string $body,
        bool $prerelease,
        ?string $verifiedTagRepository = null,
    ): string;
}
