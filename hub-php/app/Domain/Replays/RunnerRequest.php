<?php

namespace App\Domain\Replays;

/**
 * A replay runner's request to claim work. It holds the runner's name, what it
 * can run and what it will not take.
 */
final class RunnerRequest
{
    public const PLATFORMS = ['amd64-linux', 'amd64-windows', 'arm64-macos', 'arm64-linux'];

    /** The most entries a restriction list may hold. A policy choice, not a measurement. */
    public const MAX_LIST_ENTRIES = 100;

    /** The largest a version may be, as the claim row stores it in an unsigned 32 bit column. */
    private const MAX_VERSION = 4294967295;

    /**
     * @param  list<string>|null  $gamesOnly
     * @param  list<string>|null  $gamesExcept
     * @param  list<string>|null  $enginesOnly
     * @param  list<string>|null  $enginesExcept
     */
    public function __construct(
        public readonly string $runner,
        public readonly string $platform,
        public readonly int $loggerVersion,
        public readonly int $recorderVersion,
        public readonly int $trackFormat,
        public readonly ?array $gamesOnly = null,
        public readonly ?array $gamesExcept = null,
        public readonly ?array $enginesOnly = null,
        public readonly ?array $enginesExcept = null,
        public readonly ?int $maxDuration = null,
        public readonly ?int $maxPlayers = null,
        // Null for an older runner, which makes no stats files.
        public readonly ?int $statsVersion = null,
    ) {}

    /** The request, or the sentence that says what is wrong with the body. */
    public static function parse(string $raw): self|string
    {
        $json = self::object($raw);
        if (is_string($json)) {
            return $json;
        }
        $runner = self::runner($json);
        if (is_string($runner)) {
            return $runner;
        }
        if (! is_int($json['track_format'] ?? null) || $json['track_format'] < 1) {
            return 'track_format must be a whole number, at least 1.';
        }
        foreach (['max_duration', 'max_players'] as $field) {
            if (($json[$field] ?? null) !== null && (! is_int($json[$field]) || $json[$field] < 1)) {
                return $field.' must be a whole number, at least 1.';
            }
        }

        $stats = $json['stats_version'] ?? null;
        if ($stats !== null && (! is_int($stats) || $stats < 1 || $stats > self::MAX_VERSION)) {
            return 'stats_version must be a whole number from 1 to '.self::MAX_VERSION.'.';
        }

        $games = self::restriction($json, 'games');
        if (is_string($games)) {
            return $games;
        }
        $engines = self::restriction($json, 'engines');
        if (is_string($engines)) {
            return $engines;
        }

        return new self(
            $runner['runner'], $runner['platform'], $runner['logger_version'], $runner['recorder_version'], $json['track_format'],
            $games['only'] ?? null, $games['except'] ?? null, $engines['only'] ?? null, $engines['except'] ?? null,
            $json['max_duration'] ?? null, $json['max_players'] ?? null, $stats,
        );
    }

    /**
     * The body as a JSON object, or the sentence that says it is not one.
     *
     * @return array<string, mixed>|string
     */
    public static function object(string $raw): array|string
    {
        $json = json_decode($raw, true);
        if (! is_array($json) || ($json !== [] && array_is_list($json))) {
            return 'Send the request as a JSON object.';
        }

        return $json;
    }

    /**
     * The runner's name, platform and versions, which a claim and a login both
     * send, or the sentence that says what is wrong with them.
     *
     * @param  array<string, mixed>  $json
     * @return array{runner: string, platform: string, logger_version: int, recorder_version: int}|string
     */
    public static function runner(array $json): array|string
    {
        $runner = $json['runner'] ?? null;
        $runner = is_string($runner) ? trim($runner) : null;
        if ($runner === null || mb_strlen($runner) < 1 || mb_strlen($runner) > 100 || preg_match('/\p{Cc}/u', $runner) !== 0) {
            return 'runner must be text of 1 to 100 characters, with no control characters.';
        }
        $platform = $json['platform'] ?? null;
        if (! is_string($platform) || ! in_array($platform, self::PLATFORMS, true)) {
            return 'platform must be one of '.implode(', ', self::PLATFORMS).'.';
        }
        foreach (['logger_version', 'recorder_version'] as $field) {
            if (! is_int($json[$field] ?? null) || $json[$field] < 1) {
                return $field.' must be a whole number, at least 1.';
            }
            if ($json[$field] > self::MAX_VERSION) {
                return $field.' must be at most '.self::MAX_VERSION.'.';
            }
        }

        return ['runner' => $runner, 'platform' => $platform, 'logger_version' => $json['logger_version'], 'recorder_version' => $json['recorder_version']];
    }

    /**
     * One optional restriction, as its single `only` or `except` list, or the
     * sentence that says what is wrong with it.
     *
     * @param  array<string, mixed>  $json
     * @return array<string, list<string>>|string
     */
    private static function restriction(array $json, string $field): array|string
    {
        if (($json[$field] ?? null) === null) {
            return [];
        }
        $value = $json[$field];
        if (! is_array($value) || ($value !== [] && array_is_list($value))
            || count(array_intersect(array_keys($value), ['only', 'except'])) !== 1 || count($value) !== 1) {
            return $field.' must be an object with one of only or except.';
        }
        $key = array_key_first($value);
        $list = $value[$key];
        if (! is_array($list) || $list === [] || ! array_is_list($list)) {
            return $field.'.'.$key.' must be a list with at least one entry.';
        }
        if (count($list) > self::MAX_LIST_ENTRIES) {
            return $field.'.'.$key.' must have at most '.self::MAX_LIST_ENTRIES.' entries.';
        }
        foreach ($list as $entry) {
            if (! is_string($entry) || mb_strlen($entry) < 1 || mb_strlen($entry) > 255) {
                return $field.'.'.$key.' entries must be text of 1 to 255 characters.';
            }
        }

        return [$key => $list];
    }
}
