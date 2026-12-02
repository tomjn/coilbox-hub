<?php

namespace App\Domain\Gallery;

use App\Supabase\Local\ItemRules;

/**
 * What the publish form says about a pasted code before it is published.
 * It runs {@see Publisher::accept()}, which reads the code and writes nothing,
 * so the form and the real publish share one set of rules.
 */
final class PublishPreview
{
    /**
     * @return array{ok: true, summary: string, kind: string, game: string|null, map: string|null, suggestedTitle: string}|array{ok: false, reason: string}
     */
    public static function of(string $code): array
    {
        $result = Publisher::accept($code);
        if (! $result['ok']) {
            return ['ok' => false, 'reason' => $result['reason']];
        }

        $accepted = $result['accepted'];
        // The label the published item gets, which a challenge leads with its mode.
        $kind = Labels::item($accepted['kind'], ItemRules::mode($accepted['container']));
        $game = $accepted['gameName'];
        $map = $accepted['mapName'];

        $summary = $kind;
        if ($game !== null) {
            $summary .= ' for '.$game;
        }
        if ($map !== null) {
            $summary .= ' on '.$map;
        }

        return [
            'ok' => true,
            'summary' => $summary,
            'kind' => $kind,
            'game' => $game,
            'map' => $map,
            // The kind and map are all the hub reads for certain, so that is all it offers.
            'suggestedTitle' => $map !== null ? $kind.' on '.$map : $kind,
        ];
    }
}
