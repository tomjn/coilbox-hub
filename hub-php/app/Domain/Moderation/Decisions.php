<?php

namespace App\Domain\Moderation;

use App\Data\Client;
use App\Data\DataException;
use App\Domain\Maps\Labels;
use App\Domain\Replays\ReplayModeration;
use App\Domain\Skins\SkinModeration;
use App\Domain\Skins\Skins;
use Illuminate\Database\QueryException;

/**
 * Past decisions on reports and ownership requests, for `/moderation/trail`
 * (#783). Everything is read from columns the queues already write: a
 * report's `handled_at`, `handled_by` and `outcome`, and an ownership
 * request's `state`, `decided_by` and `decided_at`. Removed and restored skin
 * listings come from `skin_decision` (#978).
 */
final class Decisions
{
    /**
     * The newest decisions, newest first, at most `$limit` of them. Reports
     * closed together on one thing by one moderator are one entry.
     *
     * @return array{rows: list<array{kind: string, what: string, href: ?string, verdict: string, at: string, by: ?string, by_name: ?string, count: int}>, failed: list<string>}
     */
    public static function recent(Client $client, Client $admin, int $limit = Trail::PAGE_SIZE): array
    {
        $failed = [];
        try {
            $reports = self::reports($client, $limit);
        } catch (DataException|QueryException) {
            $reports = [];
            $failed[] = 'Reports';
        }
        $requests = OwnershipRequests::decided($client, $admin, $limit);
        foreach ($requests['failed'] as $kind) {
            $failed[] = OwnershipRequests::KINDS[$kind];
        }
        try {
            $skins = array_map(fn (array $d) => [
                'kind' => 'Skin listing',
                'what' => $d['title'],
                'href' => Skins::pagePath($d['skin_id']),
                'verdict' => ucfirst($d['action']),
                'at' => $d['at'],
                'by' => $d['actor'],
                'by_name' => null,
                'count' => 1,
            ], SkinModeration::decisions($limit));
        } catch (QueryException) {
            $skins = [];
            $failed[] = 'Skin listings';
        }
        $rows = [...$reports, ...$skins, ...array_map(fn (array $r) => [
            'kind' => $r['kind'] === 'author' ? 'Ownership of an author' : 'Ownership of '.strtolower(rtrim(OwnershipRequests::KINDS[$r['kind']], 's')),
            'what' => $r['what'],
            'href' => $r['href'],
            'verdict' => ucfirst($r['state']),
            'at' => (string) $r['decided_at'],
            'by' => $r['decided_by'],
            'by_name' => $r['decided_by_name'],
            'count' => 1,
        ], $requests['rows'])];
        usort($rows, fn (array $a, array $b) => OwnershipRequests::micros($b['at']) <=> OwnershipRequests::micros($a['at']));
        $rows = array_slice($rows, 0, $limit);

        return ['rows' => self::named($client, $rows), 'failed' => $failed];
    }

    /**
     * Decided reports, grouped by what they are about, who closed them and
     * when, because one decision closes every report on a thing at once.
     *
     * @return list<array<string, mixed>>
     */
    private static function reports(Client $client, int $limit): array
    {
        // The limit counts decisions, not reports, so read pages of reports until enough decisions have formed.
        $groups = [];
        for ($from = 0; ; $from += $limit) {
            $page = $client->from('report')
                ->select('id,item_id,map_id,handled_at,handled_by,replay_id,skin_id,outcome,item(id,title,deleted_at),map(slug,map_name,display_name,map_version)')
                ->not('handled_at', 'is', 'null')->order('handled_at', ascending: false)->order('id', ascending: false)
                ->range($from, $from + $limit - 1)->get();
            foreach ($page as $report) {
                $key = implode('|', [self::target($report), $report['handled_at'], $report['handled_by'], $report['outcome'] ?? '']);
                $groups[$key] ??= ['report' => $report, 'count' => 0];
                $groups[$key]['count']++;
            }
            // Stop when the table is out, or when enough decisions are in and none still to come can join the last one.
            // Reports closed together share one `handled_at`, and pages run newest first.
            if (count($page) < $limit || (count($groups) >= $limit && end($page)['handled_at'] !== array_values($groups)[$limit - 1]['report']['handled_at'])) {
                break;
            }
        }
        $groups = array_slice(array_values($groups), 0, $limit);
        $replays = ReplayModeration::reported(array_values(array_filter(array_map(fn (array $g) => $g['report']['replay_id'] ?? null, $groups))));

        $skins = SkinModeration::reported(array_values(array_filter(array_map(fn (array $g) => $g['report']['skin_id'] ?? null, $groups))));

        return array_map(function (array $group) use ($replays, $skins) {
            $report = $group['report'];
            [$kind, $what, $href] = self::about($report, $replays, $skins);

            return [
                'kind' => $kind,
                'what' => $what,
                'href' => $href,
                'verdict' => match ($report['outcome'] ?? null) {
                    'upheld' => 'Upheld',
                    'dismissed' => 'Dismissed',
                    default => 'Closed',
                },
                'at' => (string) $report['handled_at'],
                'by' => $report['handled_by'],
                'by_name' => null,
                'count' => $group['count'],
            ];
        }, $groups);
    }

    /** @param array<string, mixed> $report */
    private static function target(array $report): string
    {
        return match (true) {
            ($report['skin_id'] ?? null) !== null => 'skin:'.$report['skin_id'],
            ($report['replay_id'] ?? null) !== null => 'replay:'.$report['replay_id'],
            $report['map_id'] !== null => 'map:'.$report['map_id'],
            default => 'item:'.($report['item_id'] ?? $report['id']),
        };
    }

    /**
     * What a report was about, as a kind, a name and a link, the way the
     * report queue words it.
     *
     * @param  array<string, mixed>  $report
     * @param  array<string, array<string, mixed>>  $replays
     * @param  array<string, array<string, mixed>>  $skins
     * @return array{string, string, ?string}
     */
    private static function about(array $report, array $replays, array $skins): array
    {
        if (($report['skin_id'] ?? null) !== null) {
            $skin = $skins[$report['skin_id']] ?? null;

            // A moderator opens a removed listing too, so the link stays.
            return ['Report on a skin', $skin['title'] ?? 'A deleted skin', $skin ? Skins::pagePath($report['skin_id']) : null];
        }
        if (($report['replay_id'] ?? null) !== null) {
            $replay = $replays[$report['replay_id']] ?? null;
            $listed = $replay && $replay['state'] === 'listed';

            return ['Report on a replay', $listed ? 'Replay on '.($replay['map'] ?? 'an unknown map') : 'A replay that is no longer on the hub',
                $listed ? '/replays/'.$report['replay_id'] : null];
        }
        if ($report['map_id'] !== null) {
            $map = $report['map'] ?? null;

            return ['Report on a map', $map ? Labels::title($map['display_name'], $map['map_name'], $map['map_version'] ?? null) : 'A deleted map',
                $map ? '/map/'.$map['slug'] : null];
        }
        $item = $report['item'] ?? null;

        return ['Report on an item', $item['title'] ?? 'A deleted item',
            $item ? '/item/'.$item['id'].($item['deleted_at'] ? '/withdrawn' : '') : null];
    }

    /**
     * Fills in each report decider's display name, in one read. A decider
     * with no profile shows as "Unknown", as it does for ownership requests.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private static function named(Client $client, array $rows): array
    {
        $ids = array_values(array_unique(array_filter(array_column(array_filter($rows, fn (array $r) => $r['by_name'] === null), 'by'))));
        try {
            $names = $ids === [] ? [] : array_column($client->from('profile')->select('user_id,display_name')->in('user_id', $ids)->get(), 'display_name', 'user_id');
        } catch (DataException) {
            $names = [];
        }

        return array_map(fn (array $r) => ['by_name' => $r['by'] === null ? null : ($r['by_name'] ?? $names[$r['by']] ?? 'Unknown')] + $r, $rows);
    }
}
