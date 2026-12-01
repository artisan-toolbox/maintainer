<?php

namespace App\Support\Ai;

use App\Ai\Agents\ReleaseChangelogAgent;
use App\Support\Release\ReleaseAiCheckpoint;
use App\Support\Release\ReleaseChangeSet;
use Generator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Str;
use Laravel\Ai\Ai;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\StructuredAgentResponse;
use RuntimeException;
use Throwable;

final readonly class LaravelAiReleaseChangelogGenerator implements ReleaseChangelogGenerator
{
    private const array TYPES = ['feat', 'fix', 'docs', 'style', 'refactor', 'perf', 'test', 'build', 'ci', 'chore', 'revert'];

    private const int MAX_COMMITS_PER_BATCH = 8;

    private const int MAX_INVENTORY_BYTES = 6_000;

    private const int MAX_SUMMARY_BYTES = 6_000;

    public function __construct(
        private ConfiguredAiModel $models,
        private AiReportLocale $locales,
        private AiConsoleProgress $progress,
    ) {}

    public function generate(string $provider, string $version, ReleaseChangeSet $changes): array
    {
        $commits = $this->commits($changes->commits);

        throw_if($commits === [], RuntimeException::class, 'No Git commits were found for the release changelog.');

        $locale = $this->locales->forProjectArtifacts();
        $model = $this->models->for('release_changelog_update', $provider)
            ?? Ai::textProvider($provider)->cheapestTextModel();
        $summary = $this->excerpt($changes->diff, self::MAX_SUMMARY_BYTES);
        $prompt = <<<PROMPT
            Build the changelog entries for version {$version}.
            Write entry titles and descriptions in the language of project locale {$locale}. Keep type keys and commit hashes unchanged.

            HASH RULES
            Every entry must use exactly one hash from COMMITS. Return one entry for every commit in this batch.
            Ignore uncommitted version, badge, changelog, and build preparation changes from the release workflow.

            RELEASE CHANGE SUMMARY
            {$summary}

            COMMITS
            PROMPT;

        $batches = iterator_to_array($this->batches($commits), preserve_keys: false);
        $result = [];
        foreach ($batches as $index => $batch) {
            $agent = new ReleaseChangelogAgent($this->progress->fragment($index + 1, count($batches)));
            array_push($result, ...$this->generateBatch($agent, $batch, $prompt, $provider, $model, $changes->checkpoint));
        }

        return $result;
    }

    /**
     * @param  array<array-key, string>  $commits
     * @return Generator<int, array<array-key, string>>
     */
    private function batches(array $commits): Generator
    {
        $batch = [];
        $bytes = 0;

        foreach ($commits as $hash => $subject) {
            $lineBytes = strlen((string) $hash) + strlen($subject) + 2;
            if ($batch !== [] && (count($batch) >= self::MAX_COMMITS_PER_BATCH || $bytes + $lineBytes > self::MAX_INVENTORY_BYTES)) {
                yield $batch;
                $batch = [];
                $bytes = 0;
            }

            $batch[$hash] = $subject;
            $bytes += $lineBytes;
        }

        if ($batch !== []) {
            yield $batch;
        }
    }

    /**
     * @param  array<array-key, string>  $commits
     * @return list<ChangelogEntry>
     */
    private function generateBatch(ReleaseChangelogAgent $agent, array $commits, string $instructions, string $provider, string $model, ?ReleaseAiCheckpoint $checkpoint): array
    {
        $lines = [];
        foreach ($commits as $hash => $subject) {
            $lines[] = $this->excerpt("{$hash}\t{$subject}", self::MAX_INVENTORY_BYTES - 1);
        }

        $prompt = $instructions."\n".implode("\n", $lines);
        $canSplit = count($commits) > 1;
        $request = fn (): array => $this->requestBatch($agent, $prompt, $provider, $model, $canSplit);
        $validate = fn (array $payload): ?array => $canSplit && $payload === ['split' => true]
            ? null
            : $this->entries($payload, $commits);

        $entries = $checkpoint === null
            ? $validate($request())
            : $checkpoint->remember('changelog-v1', compact('provider', 'model', 'prompt'), $request, $validate);

        if ($entries !== null) {
            return $entries;
        }

        $result = [];
        $halfSize = max(1, intdiv(count($commits) + 1, 2));
        foreach (array_chunk($commits, $halfSize, preserve_keys: true) as $half) {
            array_push($result, ...$this->generateBatch($agent, $half, $instructions, $provider, $model, $checkpoint));
        }

        return $result;
    }

    /** @return array<array-key, mixed> */
    private function requestBatch(ReleaseChangelogAgent $agent, string $prompt, string $provider, string $model, bool $canSplit): array
    {
        try {
            $response = retry(
                2,
                fn () => $agent->prompt($prompt, provider: $provider, model: $model),
                250,
                $this->isTransient(...),
            );
        } catch (ConnectionException|RequestException|ProviderOverloadedException $exception) {
            throw_unless($canSplit && $this->shouldSplit($exception), $exception);

            return ['split' => true];
        }

        throw_unless($response instanceof StructuredAgentResponse, RuntimeException::class, 'The AI provider did not return a structured changelog.');

        $incompleteReason = $response->raw?->json('incomplete_details.reason');
        if ($incompleteReason === 'max_output_tokens' || ($incompleteReason === null && $response->steps->last()?->finishReason === FinishReason::Length)) {
            throw_unless($canSplit, RuntimeException::class, 'The AI provider reached its output limit for a single changelog entry.');

            return ['split' => true];
        }

        return ['entries' => $response['entries'] ?? null];
    }

    private function isTransient(Throwable $exception): bool
    {
        if ($exception instanceof RateLimitedException || $exception instanceof ProviderOverloadedException) {
            $exception = $exception->getPrevious() ?? $exception;
        }

        return $exception instanceof ConnectionException
            || $exception instanceof RateLimitedException
            || $exception instanceof ProviderOverloadedException
            || ($exception instanceof RequestException
                && in_array($exception->response->status(), [408, 429, 500, 502, 503, 504, 529], true)
                && $exception->response->json('error.code') !== 'insufficient_quota');
    }

    private function shouldSplit(Throwable $exception): bool
    {
        if ($exception instanceof ConnectionException) {
            return Str::contains($exception->getMessage(), ['timed out', 'timeout', 'cURL error 28'], ignoreCase: true);
        }

        if ($exception instanceof ProviderOverloadedException) {
            $exception = $exception->getPrevious();
        }

        return $exception instanceof RequestException && (
            in_array($exception->response->status(), [408, 413, 504], true)
            || ($exception->response->status() === 400 && (
                $exception->response->json('error.code') === 'context_length_exceeded'
                || Str::contains((string) $exception->response->json('error.message'), ['exceeds the context window', 'maximum context length', 'prompt is too long'], ignoreCase: true)
            ))
        );
    }

    private function excerpt(string $text, int $bytes): string
    {
        return strlen($text) > $bytes ? mb_strcut($text, 0, $bytes - strlen('…'), 'UTF-8').'…' : $text;
    }

    /**
     * @param  array<array-key, mixed>  $payload
     * @param  array<array-key, string>  $commits
     * @return list<ChangelogEntry>
     */
    private function entries(array $payload, array $commits): array
    {
        $entries = $payload['entries'] ?? null;
        throw_unless(is_array($entries) && array_is_list($entries), RuntimeException::class, 'The AI provider returned an invalid changelog.');

        $represented = [];
        foreach ($entries as $entry) {
            $validated = $this->entry($entry, $commits);
            if ($validated !== null) {
                $represented[$validated->hash] ??= $validated;
            }
        }

        $result = [];
        foreach ($commits as $hash => $subject) {
            $result[] = $represented[$hash] ?? $this->fallbackEntry((string) $hash, $subject);
        }

        return $result;
    }

    /** @param array<array-key, string> $commits */
    private function entry(mixed $entry, array $commits): ?ChangelogEntry
    {
        throw_unless(is_array($entry), RuntimeException::class, 'The AI provider returned an invalid changelog entry.');

        $type = $entry['type'] ?? null;
        $hash = $entry['hash'] ?? null;
        $title = $entry['title'] ?? null;
        $description = $entry['description'] ?? null;

        if (! is_string($hash) || ! isset($commits[trim($hash)])) {
            return null;
        }

        throw_unless(is_string($type) && in_array($type, self::TYPES, true), RuntimeException::class, sprintf(
            'The AI provider returned an invalid changelog type for commit %s: %s. Expected one of: %s.',
            trim($hash),
            is_string($type) ? Str::limit($type, 80) : get_debug_type($type),
            implode(', ', self::TYPES),
        ));
        throw_unless(is_string($title) && trim($title) !== '', RuntimeException::class, 'The AI provider returned an empty changelog title.');
        throw_unless(is_string($description) && trim($description) !== '', RuntimeException::class, 'The AI provider returned an empty changelog description.');

        return new ChangelogEntry($type, trim($hash), trim($title), trim($description));
    }

    /** @return array<array-key, string> */
    private function commits(string $commits): array
    {
        $result = [];

        foreach (preg_split('/\R/', trim($commits), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $commit) {
            if (preg_match('/^([0-9a-f]{7,64})(?:\t|\s+)(.+)$/i', trim($commit), $matches) === 1) {
                $result[$matches[1]] = trim($matches[2]);
            }
        }

        return $result;
    }

    private function fallbackEntry(string $hash, string $subject): ChangelogEntry
    {
        $type = 'chore';
        $title = $subject;

        if (preg_match('/^(feat|fix|docs|style|refactor|perf|test|build|ci|chore|revert)(?:\([^)]*\))?!?:\s*(.+)$/i', $subject, $matches) === 1) {
            $type = strtolower($matches[1]);
            $title = $matches[2];
        }

        return new ChangelogEntry(
            $type,
            $hash,
            Str::ucfirst(trim($title)),
            "Includes the changes introduced by commit {$hash}: {$subject}.",
        );
    }
}
