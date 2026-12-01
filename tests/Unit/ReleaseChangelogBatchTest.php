<?php

use App\Ai\Agents\ReleaseChangelogAgent;
use App\Support\Ai\LaravelAiReleaseChangelogGenerator;
use App\Support\Release\ReleaseAiCheckpoint;
use App\Support\Release\ReleaseChangeSet;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class);

it('covers the ordered inventory with bounded UTF-8 changelog prompts', function () {
    $commits = [];
    foreach (range(1, 35) as $index) {
        $hash = sprintf('a%06x', $index);
        $commits[$hash] = "feat: change {$index} ".str_repeat('ç', match ($index) {
            1, 2, 3, 4 => 1_600,
            35 => 15_000,
            default => 5,
        });
    }

    $seen = [];
    $sizes = [];
    ReleaseChangelogAgent::fake(function (string $prompt) use (&$seen, &$sizes): array {
        preg_match_all('/^(a[0-9a-f]{6})\s+feat:/m', $prompt, $matches);
        $seen = [...$seen, ...$matches[1]];
        $sizes[] = count($matches[1]);
        expect($prompt)->toContain('Shared diff summary')
            ->and(strlen($prompt))->toBeLessThan(13_000)
            ->and(mb_check_encoding($prompt, 'UTF-8'))->toBeTrue();

        return ['entries' => []];
    });
    $lines = [];
    foreach ($commits as $hash => $subject) {
        $lines[] = "{$hash}\t{$subject}";
    }
    $changes = new ReleaseChangeSet('Shared diff summary '.str_repeat('á', 16_000), implode("\n", $lines));
    $entries = resolve(LaravelAiReleaseChangelogGenerator::class)->generate('openai', '1.2.3', $changes);

    expect($seen)->toBe(array_keys($commits))
        ->and(max($sizes))->toBeLessThanOrEqual(8)
        ->and($sizes[0])->toBeLessThan(4)
        ->and(array_column($entries, 'hash'))->toBe(array_keys($commits))
        ->and(end($entries)->description)->toContain($commits['a000023']);
});

it('retains the first validated entry per hash and fills missing entries in Git order', function () {
    $last = ['hash' => 'abc1234', 'type' => 'fix', 'title' => 'First title', 'description' => 'A fix.'];
    $numeric = array_replace($last, ['hash' => '1234567', 'title' => 'Numeric hash']);
    ReleaseChangelogAgent::fake([['entries' => [
        $last,
        array_replace($last, ['title' => 'Repeated title']),
        $numeric,
    ]]]);
    $changes = new ReleaseChangeSet('summary', "1234567\tfix: numeric hash\ndef5678\tdocs: explain setup\nabc1234\tfix: address race");
    $entries = resolve(LaravelAiReleaseChangelogGenerator::class)->generate('openai', '1.2.3', $changes);

    expect(array_column($entries, 'hash'))->toBe(['1234567', 'def5678', 'abc1234'])
        ->and(array_column($entries, 'title'))->toBe(['Numeric hash', 'Explain setup', 'First title']);
});

it('recovers a changelog batch by splitting confirmed context limits and repeated timeouts', function (bool $timeout) {
    $attempts = [];
    ReleaseChangelogAgent::fake(function (string $prompt) use (&$attempts, $timeout): array {
        preg_match_all('/^([ab][0-9]{6})\s+/m', $prompt, $matches);
        $attempts[] = $matches[1];
        if (count($matches[1]) > 1) {
            throw_if($timeout, ConnectionException::class, 'cURL error 28: Operation timed out');

            throw new RequestException(new Response(new PsrResponse(400, [], '{"error":{"code":"context_length_exceeded"}}')));
        }

        return ['entries' => []];
    });
    $changes = new ReleaseChangeSet('summary', "a123456\tfeat: add\nb123456\tfix: correct");
    $entries = resolve(LaravelAiReleaseChangelogGenerator::class)->generate('openai', '1.2.3', $changes);
    $combined = ['a123456', 'b123456'];

    expect($attempts)->toBe([...array_fill(0, $timeout ? 2 : 1, $combined), ['a123456'], ['b123456']])
        ->and(array_column($entries, 'hash'))->toBe($combined);
})->with(['timeout' => true, 'context limit' => false]);

it('recovers from a truncated OpenAI changelog response with smaller batches', function () {
    config()->set('ai.providers.openai.key', 'test-key');
    Http::preventStrayRequests();
    $completed = [
        'id' => 'resp_completed',
        'status' => 'completed',
        'model' => 'gpt-6.2-sol',
        'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{"entries":[]}']]]],
    ];
    Http::fakeSequence()->push([
        'id' => 'resp_incomplete',
        'status' => 'incomplete',
        'incomplete_details' => ['reason' => 'max_output_tokens'],
        'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{"entries":[']]]],
    ])->push($completed)->push($completed);
    $changes = new ReleaseChangeSet('summary', "a123456\tfeat: add\nb123456\tfix: correct");
    $entries = resolve(LaravelAiReleaseChangelogGenerator::class)->generate('openai', '1.2.3', $changes);

    expect(array_column($entries, 'hash'))->toBe(['a123456', 'b123456']);
    Http::assertSentCount(3);
});

it('fails a rejected changelog request without retrying authentication', function () {
    config()->set('ai.providers.openai.key', 'test-key');
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(['error' => ['code' => 'invalid_api_key']], 401)]);
    $changes = new ReleaseChangeSet('summary', "a123456\tfeat: add\nb123456\tfix: correct");

    expect(fn () => resolve(LaravelAiReleaseChangelogGenerator::class)->generate('openai', '1.2.3', $changes))
        ->toThrow(RequestException::class);
    Http::assertSentCount(1);
});

it('resumes a split batch without repeating the parent or a completed child', function () {
    withinTemporaryProject(function (string $directory) {
        new Process(['git', 'init', '--quiet'], $directory)->mustRun();
        $changes = fn () => new ReleaseChangeSet(
            'summary',
            "a123456\tfeat: add\nb123456\tfix: correct",
            ReleaseAiCheckpoint::forProject($directory),
        );
        ReleaseChangelogAgent::fake(function (string $prompt): array {
            throw_if(str_contains($prompt, 'b123456'), RequestException::class, new Response(new PsrResponse(413)));

            return ['entries' => [['hash' => 'a123456', 'type' => 'feat', 'title' => 'Cached title', 'description' => 'From the first run.']]];
        });
        $generator = resolve(LaravelAiReleaseChangelogGenerator::class);
        expect(fn () => $generator->generate('openai', '1.2.3', $changes()))->toThrow(RequestException::class);

        $prompts = [];
        ReleaseChangelogAgent::fake(function (string $prompt) use (&$prompts): array {
            $prompts[] = $prompt;

            return ['entries' => []];
        });
        $entries = $generator->generate('openai', '1.2.3', $changes());

        expect($prompts)->toHaveCount(1)
            ->and($prompts[0])->toContain('b123456')->not->toContain('a123456')
            ->and(array_column($entries, 'title'))->toBe(['Cached title', 'Correct']);
    });
});

it('retries a temporarily overloaded provider once with the same batch', function () {
    config()->set('ai.providers.openai.key', 'test-key');
    Http::preventStrayRequests();
    Http::fakeSequence()->push(['error' => ['message' => 'Try again']], 503)->push([
        'id' => 'resp_completed',
        'status' => 'completed',
        'model' => 'gpt-6.2-sol',
        'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{"entries":[]}']]]],
    ]);
    $changes = new ReleaseChangeSet('summary', "a123456\tfeat: add\nb123456\tfix: correct");
    $entries = resolve(LaravelAiReleaseChangelogGenerator::class)->generate('openai', '1.2.3', $changes);

    expect(array_column($entries, 'hash'))->toBe(['a123456', 'b123456']);
    Http::assertSentCount(2);
    $requests = Http::recorded();
    expect($requests[0][0]['input'])->toBe($requests[1][0]['input']);
});
