<?php

namespace App\Domain\Maps;

use App\Domain\Moderation\ReportRefused;
use App\Domain\Moderation\Reports;
use Illuminate\Database\QueryException;

/**
 * Reporting a broken map, `lib/maps/report.ts` and `reportMap` in
 * `app/moderation/actions.ts`. The kinds are those {@see Reports::KINDS}
 * allows, so a kind it does not know is never sent.
 */
final class Report
{
    public const KINDS = [
        'crashes_engine' => 'Crashes the engine',
        'files_missing' => 'Files are missing or corrupt',
        'download_wrong' => 'The download is wrong or dead',
        'wrong_map' => 'It is not the map it says it is',
        'other' => 'Something else',
    ];

    public const MESSAGES = [
        'sent' => 'Reported. Thank you.',
        'noKind' => 'Choose what is wrong with the map.',
        'noReason' => 'Say what is wrong, in a sentence or two.',
        'notSent' => 'The form did not reach the hub. Reload the page and try again.',
        'notSaved' => 'That could not be sent. Try again in a few minutes.',
    ];

    /**
     * Check the form and file the report. No account is needed, and a signed in
     * reporter is named. The reason is cut to the column's thousand characters.
     *
     * @return array{ok: bool, message: string}
     */
    public static function file(?string $reporterId, mixed $mapId, mixed $kind, mixed $reason): array
    {
        if (! is_string($mapId) || $mapId === '') {
            return ['ok' => false, 'message' => self::MESSAGES['notSent']];
        }
        if (! is_string($kind) || ! array_key_exists($kind, self::KINDS)) {
            return ['ok' => false, 'message' => self::MESSAGES['noKind']];
        }
        $reason = Js::trim(is_string($reason) ? $reason : '');
        if ($reason === '') {
            return ['ok' => false, 'message' => self::MESSAGES['noReason']];
        }

        try {
            Reports::file([
                'map_id' => $mapId,
                'kind' => $kind,
                'reason' => Js::slice($reason, Reports::MAX_REASON),
                'reporter_id' => $reporterId,
            ]);
        } catch (ReportRefused|QueryException) {
            return ['ok' => false, 'message' => self::MESSAGES['notSaved']];
        }

        return ['ok' => true, 'message' => self::MESSAGES['sent']];
    }
}
