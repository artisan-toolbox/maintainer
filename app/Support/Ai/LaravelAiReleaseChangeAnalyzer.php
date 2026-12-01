<?php

namespace App\Support\Ai;

use App\Ai\Agents\ReleaseDiffSummaryAgent;
use App\Support\Release\ReleaseChangeSet;
use Illuminate\Support\Str;
use Laravel\Ai\Ai;
use Laravel\Ai\Responses\StructuredAgentResponse;
use RuntimeException;

final readonly class LaravelAiReleaseChangeAnalyzer implements ReleaseChangeAnalyzer
{
    private const int MAX_SUMMARY_CHARACTERS = 1_000;

    public function __construct(
        private ReleaseDiffChunker $chunker,
        private ConfiguredAiModel $models,
        private AiReportLocale $locales,
        private AiConsoleProgress $progress,
    ) {}

    public function analyze(string $provider, ReleaseChangeSet $changes): ReleaseChangeSet
    {
        $context = $this->chunker->chunk($changes->diff);
        $model = $this->models->for('release_changelog_update', $provider) ?? Ai::textProvider($provider)->cheapestTextModel();
        $locale = $this->locales->forProjectArtifacts();
        $summaries = [];
        $total = count($context->chunks);

        foreach ($context->chunks as $index => $chunk) {
            $number = $index + 1;
            $agent = new ReleaseDiffSummaryAgent($this->progress->fragment($number, $total));
            $prompt = <<<PROMPT
                Summarize release diff fragment {$number} of {$total}.
                Write the summary in the language of project locale {$locale}.

                GIT DIFF FRAGMENT
                {$chunk}
                PROMPT;
            $request = static function () use ($agent, $prompt, $provider, $model): array {
                $response = $agent->prompt($prompt, provider: $provider, model: $model);

                throw_unless($response instanceof StructuredAgentResponse, RuntimeException::class, 'The AI provider did not return a structured diff summary.');

                return $response->toArray();
            };
            $validate = static function (array $payload): string {
                $summary = $payload['summary'] ?? null;

                throw_unless(is_string($summary) && trim($summary) !== '', RuntimeException::class, 'The AI provider returned an empty diff summary.');

                return Str::limit(trim($summary), self::MAX_SUMMARY_CHARACTERS, '…');
            };
            $summary = $changes->checkpoint?->remember('diff-summary-v1', compact('provider', 'model', 'prompt'), $request, $validate)
                ?? $validate($request());

            $summaries[] = sprintf(
                'Fragment %d: %s',
                $number,
                $summary,
            );
        }

        if ($context->omittedFiles !== []) {
            $summaries[] = Str::limit(
                'Generated or dependency files omitted from AI diff analysis: '.implode(', ', $context->omittedFiles).'.',
                self::MAX_SUMMARY_CHARACTERS,
                '…',
            );
        }

        if ($context->truncated) {
            $summaries[] = 'Additional diff fragments exceeded Maintainer\'s bounded analysis limit and were omitted. Commit summaries remain available below.';
        }

        return new ReleaseChangeSet(
            implode("\n\n", $summaries),
            $changes->commits,
            $changes->checkpoint,
        );
    }
}
