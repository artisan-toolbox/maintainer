<?php

namespace Tests\Fakes;

use App\Support\Release\GitHubReleasePublisher;
use RuntimeException;

final class FakeGitHubReleasePublisher implements GitHubReleasePublisher
{
    /** @var array{version: string, target: string, title: string, body: string, prerelease: bool}|null */
    public ?array $published = null;

    public ?string $verifiedTagRepository = null;

    public bool $fail = false;

    public string $repository = 'github.com/example/project';

    /** @var array{repository: string, tag: string, commit: string}|null */
    public ?array $pushedTag = null;

    public function repository(string $projectRoot): string
    {
        return $this->repository;
    }

    public function pushTag(string $projectRoot, string $repository, string $tag, string $commit): void
    {
        $this->pushedTag = compact('repository', 'tag', 'commit');
    }

    public function publish(
        string $projectRoot,
        string $version,
        string $target,
        string $title,
        string $body,
        bool $prerelease,
        ?string $verifiedTagRepository = null,
    ): string {
        throw_if($this->fail, RuntimeException::class, 'GitHub publication unavailable.');

        $this->published = compact('version', 'target', 'title', 'body', 'prerelease');
        $this->verifiedTagRepository = $verifiedTagRepository;

        return "https://github.com/example/project/releases/tag/{$version}";
    }
}
