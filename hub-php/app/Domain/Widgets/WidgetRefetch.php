<?php

namespace App\Domain\Widgets;

use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Fetching a listing's address again (#712), for `widgets:fetch` and the
 * "Fetch now" button. It records what the file is now, or why it could not be
 * read. The title and other details stay as the owner has them, and a listing
 * that fails stays listed.
 */
final class WidgetRefetch
{
    /** How long after one press of "Fetch now" a listing takes another. */
    public const BUTTON_SECONDS = 60;

    public const TOO_SOON = 'This listing was fetched less than a minute ago. Try again shortly.';

    public function __construct(private readonly WidgetSource $source) {}

    /**
     * What happened, in a sentence for the owner, or null when no listed widget
     * has the id.
     *
     * @return array{ok: bool, message: string}|null
     */
    public function fetch(string $id): ?array
    {
        $row = DB::table('widget')->where('id', $id)->where('state', 'listed')
            ->first(['id', 'source_url', 'source_key', 'sha256', 'etag', 'fetched_at', 'fetch_error', 'fetch_error_at']);
        if ($row === null) {
            return null;
        }
        // Without a hash, an unchanged answer would leave nothing recorded.
        $found = $this->source->check((string) $row->source_url, $row->sha256 === null ? null : $row->etag);
        if (! $found['ok']) {
            return $found['reason'] === 'header_mismatch'
                ? $this->move($row, $found['named'])
                : self::failed($row, $found['message']);
        }
        if (isset($found['unchanged'])) {
            self::good($row, ['fetched_at' => $found['fetched_at']]);

            return ['ok' => true, 'message' => 'Fetched. The file has not changed.'];
        }
        self::good($row, self::seen($found));

        return ['ok' => true, 'message' => $found['sha256'] === $row->sha256
            ? 'Fetched. The file has not changed.'
            : 'Fetched. The file has changed.'];
    }

    /**
     * The author moved the widget. The listing follows once the new address
     * passes the checks an added one does, as Coilbox follows an installed copy.
     *
     * @return array{ok: bool, message: string}
     */
    private function move(object $row, string $to): array
    {
        $refused = fn (string $why) => self::failed($row, 'The file\'s @updateURL line now names '.$to.', and the listing cannot move there. '.$why);
        if (strlen($to) > WidgetAdd::MAX_URL) {
            return $refused('An address may be at most '.WidgetAdd::MAX_URL.' characters.');
        }
        $key = hash('sha256', $to);
        $held = DB::table('widget')->where('source_key', $key)->value('state');
        if ($held !== null) {
            return $refused($held === 'listed' ? 'Another listing already has that address.' : 'A listing with that address was taken down.');
        }
        $found = $this->source->check($to);
        if (! $found['ok']) {
            return $refused($found['message']);
        }
        try {
            self::good($row, ['source_url' => $to, 'source_key' => $key] + self::seen($found));
        } catch (UniqueConstraintViolationException) {
            // Somebody added the new address since the check above.
            return $refused('Another listing already has that address.');
        }

        return ['ok' => true, 'message' => 'Fetched. The listing moved to '.$to.'.'];
    }

    /**
     * What a passing check saw of the file.
     *
     * @param  array<string, mixed>  $found
     * @return array<string, mixed>
     */
    private static function seen(array $found): array
    {
        return array_intersect_key($found, array_flip(['sha256', 'size', 'etag', 'fetched_at']));
    }

    /** @param array<string, mixed> $values */
    private static function good(object $row, array $values): void
    {
        self::write($row, $values + ['fetch_error' => null, 'fetch_error_at' => null]);
    }

    /** @return array{ok: false, message: string} */
    private static function failed(object $row, string $message): array
    {
        self::write($row, [
            'fetch_error' => $message,
            // When the failures began, so a later one keeps the time.
            'fetch_error_at' => Widgets::failingSince($row) ?? CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
        ]);

        return ['ok' => false, 'message' => $message];
    }

    /**
     * Nothing is written if the listing was taken down, or moved by another
     * fetch, while this one was reading.
     *
     * @param  array<string, mixed>  $values
     */
    private static function write(object $row, array $values): void
    {
        DB::table('widget')->where('id', $row->id)->where('state', 'listed')->where('source_key', $row->source_key)->update($values);
    }
}
