<?php

namespace Tests\Unit\Replays;

use App\Domain\Replays\RunnerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RunnerRequestTest extends TestCase
{
    private const REQUIRED = ['runner' => 'attic-1', 'platform' => 'amd64-linux', 'logger_version' => 9, 'recorder_version' => 5, 'track_format' => 1];

    public function test_a_full_body_parses(): void
    {
        $raw = '{"runner":"attic-1","platform":"amd64-linux","logger_version":9,"recorder_version":5,"track_format":1,"games":{"only":["Beyond All Reason"]},"engines":{"except":["105.1.1-2511-g747f18b BAR105"]},"max_duration":3600,"max_players":8}';

        $request = RunnerRequest::parse($raw);

        $this->assertInstanceOf(RunnerRequest::class, $request);
        $this->assertSame('attic-1', $request->runner);
        $this->assertSame('amd64-linux', $request->platform);
        $this->assertSame(9, $request->loggerVersion);
        $this->assertSame(5, $request->recorderVersion);
        $this->assertSame(1, $request->trackFormat);
        $this->assertSame(['Beyond All Reason'], $request->gamesOnly);
        $this->assertNull($request->gamesExcept);
        $this->assertNull($request->enginesOnly);
        $this->assertSame(['105.1.1-2511-g747f18b BAR105'], $request->enginesExcept);
        $this->assertSame(3600, $request->maxDuration);
        $this->assertSame(8, $request->maxPlayers);
    }

    public function test_only_the_five_required_fields_parse_with_no_restrictions(): void
    {
        $request = RunnerRequest::parse(json_encode(self::REQUIRED));

        $this->assertInstanceOf(RunnerRequest::class, $request);
        $this->assertNull($request->gamesOnly);
        $this->assertNull($request->gamesExcept);
        $this->assertNull($request->enginesOnly);
        $this->assertNull($request->enginesExcept);
        $this->assertNull($request->maxDuration);
        $this->assertNull($request->maxPlayers);
    }

    public function test_null_counts_as_absent_for_the_optional_fields(): void
    {
        $request = RunnerRequest::parse(json_encode(self::REQUIRED + ['games' => null, 'engines' => null, 'max_duration' => null, 'max_players' => null]));

        $this->assertInstanceOf(RunnerRequest::class, $request);
        $this->assertNull($request->gamesOnly);
        $this->assertNull($request->gamesExcept);
        $this->assertNull($request->enginesOnly);
        $this->assertNull($request->enginesExcept);
        $this->assertNull($request->maxDuration);
        $this->assertNull($request->maxPlayers);
    }

    public function test_the_largest_versions_and_lists_parse(): void
    {
        $request = RunnerRequest::parse(json_encode(['logger_version' => 4294967295, 'recorder_version' => 4294967295,
            'games' => ['only' => array_fill(0, 100, 'a')], 'engines' => ['except' => array_fill(0, 100, 'a')]] + self::REQUIRED));

        $this->assertInstanceOf(RunnerRequest::class, $request);
        $this->assertSame(4294967295, $request->loggerVersion);
        $this->assertCount(100, $request->gamesOnly);
        $this->assertCount(100, $request->enginesExcept);
    }

    public function test_the_runner_name_is_trimmed_and_extra_keys_are_ignored(): void
    {
        $request = RunnerRequest::parse(json_encode(['runner' => '  attic-1 ', 'extra' => true] + self::REQUIRED));

        $this->assertInstanceOf(RunnerRequest::class, $request);
        $this->assertSame('attic-1', $request->runner);
    }

    /** @return array<string, array{string, string}> */
    public static function bad(): array
    {
        $with = fn (array $change) => json_encode(array_merge(self::REQUIRED, $change));
        $without = fn (string $key) => json_encode(array_diff_key(self::REQUIRED, [$key => 1]));

        return [
            'not JSON' => ['nope', 'JSON object'],
            'a JSON list' => ['[1,2]', 'JSON object'],
            'runner missing' => [$without('runner'), 'runner'],
            'runner too long' => [$with(['runner' => str_repeat('a', 101)]), 'runner'],
            'platform unknown' => [$with(['platform' => 'linux']), 'platform'],
            'logger_version zero' => [$with(['logger_version' => 0]), 'logger_version'],
            'logger_version text' => [$with(['logger_version' => '9']), 'logger_version'],
            'recorder_version missing' => [$without('recorder_version'), 'recorder_version'],
            'track_format fraction' => [$with(['track_format' => 1.5]), 'track_format'],
            'games with both' => [$with(['games' => ['only' => ['a'], 'except' => ['b']]]), 'games'],
            'games with neither' => [$with(['games' => new \stdClass]), 'games'],
            'games.only empty' => [$with(['games' => ['only' => []]]), 'games.only'],
            'games.only not text' => [$with(['games' => ['only' => [7]]]), 'games.only'],
            'engines.except text' => [$with(['engines' => ['except' => 'x']]), 'engines.except'],
            'max_duration zero' => [$with(['max_duration' => 0]), 'max_duration'],
            'max_players negative' => [$with(['max_players' => -1]), 'max_players'],
            'runner null' => [$with(['runner' => null]), 'runner'],
            'logger_version too big' => [$with(['logger_version' => 4294967296]), 'logger_version'],
            'recorder_version too big' => [$with(['recorder_version' => 4294967296]), 'recorder_version'],
            'runner with an escape character' => [$with(['runner' => "att\u{1b}[31mic"]), 'runner'],
            'games.only has 101 entries' => [$with(['games' => ['only' => array_fill(0, 101, 'a')]]), 'games.only'],
            'engines.except has 101 entries' => [$with(['engines' => ['except' => array_fill(0, 101, 'a')]]), 'engines.except'],
        ];
    }

    #[DataProvider('bad')]
    public function test_a_bad_body_gives_a_sentence_naming_the_field(string $raw, string $names): void
    {
        $answer = RunnerRequest::parse($raw);

        $this->assertIsString($answer);
        $this->assertStringContainsString($names, $answer);
    }
}
