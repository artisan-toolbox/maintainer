<?php

namespace App\Support\Ai;

use App\Ai\Agents\ReleaseNotesAgent;
use App\Support\Release\ReleaseChangeSet;
use Illuminate\Support\Str;
use Laravel\Ai\Ai;
use Laravel\Ai\Responses\StructuredAgentResponse;
use RuntimeException;

final readonly class LaravelAiReleaseNotesGenerator implements ReleaseNotesGenerator
{
    public function __construct(
        private ConfiguredAiModel $models,
        private AiReportLocale $locales,
    ) {}

    public function generate(string $provider, string $version, ReleaseChangeSet $changes): ReleaseNotes
    {
        $locale = $this->locales->forProjectArtifacts();
        $model = $this->models->for('release_notes', $provider) ?? Ai::textProvider($provider)->cheapestTextModel();
        $commits = trim($changes->commits) === '' ? '' : "COMMITS\n{$changes->commits}\n\n";
        $prompt = <<<PROMPT
            Create the GitHub release notes for version {$version}.
            Write the title, headings, and highlights in the language of project locale {$locale}.

            {$commits}RELEASE CHANGE SUMMARY
            {$changes->diff}
            PROMPT;
        $request = static function () use ($prompt, $provider, $model): array {
            $response = ReleaseNotesAgent::make()->prompt($prompt, provider: $provider, model: $model);

            throw_unless($response instanceof StructuredAgentResponse, RuntimeException::class, 'The AI provider did not return structured release notes.');

            return $response->toArray();
        };
        $validate = fn (array $payload): ReleaseNotes => $this->notes($payload, $version, $locale);

        return $changes->checkpoint?->remember('release-notes-v1', compact('provider', 'model', 'prompt'), $request, $validate)
            ?? $validate($request());
    }

    /** @param  array<array-key, mixed>  $payload */
    private function notes(array $payload, string $version, string $locale): ReleaseNotes
    {
        $title = $this->line($payload['title'] ?? null, 'release title');
        $sections = $payload['sections'] ?? null;

        throw_unless(
            is_array($sections) && array_is_list($sections) && $sections !== [],
            RuntimeException::class,
            'The AI provider returned invalid release notes sections.',
        );

        return new ReleaseNotes($this->title($version, $title), $this->body($sections, $locale));
    }

    /**
     * @param  non-empty-list<mixed>  $sections
     */
    private function body(array $sections, string $locale): string
    {
        $rendered = [];
        $headings = ReleaseNotesAgent::SECTION_HEADINGS;
        $english = $locale === 'en' || str_starts_with($locale, 'en_');

        foreach ($sections as $section) {
            $type = is_array($section) ? ($section['type'] ?? null) : null;
            $items = is_array($section) ? ($section['items'] ?? null) : null;

            throw_unless(
                is_string($type) && isset($headings[$type]) && ! isset($rendered[$type])
                && is_array($items) && array_is_list($items) && $items !== [],
                RuntimeException::class,
                'The AI provider returned an invalid or repeated release notes section.',
            );

            $heading = $this->line($section['heading'] ?? null, 'release section heading');
            $bullets = array_map(
                fn (mixed $item): string => '- '.$this->line($item, 'release section item'),
                $items,
            );

            $rendered[$type] = '## '.($english ? $headings[$type] : $heading)."\n\n".implode("\n", $bullets);
        }

        return implode("\n\n", array_replace(array_intersect_key($headings, $rendered), $rendered));
    }

    private function line(mixed $value, string $field): string
    {
        throw_unless(
            is_string($value) && trim($value) !== ''
            && preg_match('/[\p{Cc}\p{Zl}\p{Zp}]|^\s*(?:#{1,6}\s|[-*+]\s|\d+[.)]\s|>|`{3}|~{3})/u', $value) === 0,
            RuntimeException::class,
            "The AI provider returned an invalid {$field}.",
        );

        return trim($value);
    }

    private function title(string $version, string $title): string
    {
        $summary = trim($title);
        $versionPattern = preg_quote($version, '/');
        $summary = preg_replace(
            "/^(?:v?{$versionPattern})(?:\\s*[-–—:]\\s*|\\s+)/iu",
            '',
            $summary,
        ) ?? $summary;
        $summary = preg_replace('/^[\s\-–—:]+|[\s\-–—:]+$/u', '', $summary) ?? trim($summary);

        if ($summary === '') {
            $summary = 'Release';
        }

        return "{$version} - ".Str::limit($summary, 100, '…');
    }
}
