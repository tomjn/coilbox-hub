<?php

namespace App\Domain\Moderation;

use App\Domain\Maps\Labels;
use App\Domain\Replays\ReplayModeration;
use App\Supabase\Client;
use App\Supabase\Local\ItemStore;
use App\Supabase\SupabaseException;
use Illuminate\Database\QueryException;

/**
 * Past decisions on reports and ownership requests, for `/moderation/trail`
 * (#783). Everything is read from columns the queues already write: a
 * report's `handled_at`, `handled_by` and `outcome`, and an ownership
 * request's `state`, `decided_by` and `decided_at`.
 */
final class Decisions
{
    /**
     * The newest decisions, newest first, at most `$limit` of them. Reports
     * closed together on one thing by one moderator are one entry.
     *
     * @return array{rows: list<array{kind: string, what: string, href: ?string, verdict: string, at: string, by: ?string, by_name: ?string, count: int}>, failed: list<string>}
     */
    public static function recent(Client $supabase, Client $admin, int $limit = Trail::PAGE_SIZE): array
    {
        $failed = [];
        try {
            $reports = self::reports($supabase, $limit);
        } catch (SupabaseException|QueryException) {
            $reports = [];
            $failed[] = 'Reports';
        }
        $requests = OwnershipRequests::decided($supabase, $admin, $limit);
        foreach ($requests['failed'] as $kind) {
            $failed[] = OwnershipRequests::KINDS[$kind];
        }
        $rows = [...$reports, ...array_map(fn (array $r) => [
            'kind' => $r['kind'] === 'author' ? 'Ownership of an author' : 'Ownership of '.strtolower(rtrim(OwnershipRequests::KINDS[$r['kind']], 's')),
            'what' => $r['what'],
            'href' => $r['href'],
            'verdict' => ucfirst($r['state']),
            'at' => (string) $r['decided_at'],
            'by' => $r['decided_by'],
            'by_name' => $r['decided_by_name'],
            'count' => 1,
        ], $requests['rows'])];
        usort($rows, fn (array $a, array $b) => strtotime($b['at']) <=> strtotime($a['at']));
        $rows = array_slice($rows, 0, $limit);

        return ['rows' => self::named($supabase, $rows), 'failed' => $failed];
    }

    /**
     * Decided reports, grouped by what they are about, who closed them and
     * when, because one decision closes every report on a thing at once.
     *
     * @return list<array<string, mixed>>
     */
    private static function reports(Client $supabase, int $limit): array
    {
        // Supabase's copy of the table has neither column (#671, #784).
        $extra = ItemStore::state() === 'mariadb' ? ',replay_id,outcome' : '';
        $found = $supabase->from('report')
            ->select('id,item_id,map_id,handled_at,handled_by'.$extra.',item(id,title,deleted_at),map(slug,map_name,display_name,map_version)')
            ->not('handled_at', 'is', 'null')->order('handled_at', ascending: false)->limit($limit)->get();
        $replays = ReplayModeration::reported(array_values(array_filter(array_column($found, 'replay_id'))));

        $groups = [];
        foreach ($found as $report) {
            $target = match (true) {
                ($report['replay_id'] ?? null) !== null => 'replay:'.$report['replay_id'],
                $report['map_id'] !== null => 'map:'.$report['map_id'],
                default => 'item:'.($report['item_id'] ?? $report['id']),
            };
            $key = implode('|', [$target, $report['handled_at'], $report['handled_by'], $report['outcome'] ?? '']);
            if (isset($groups[$key])) {
                $groups[$key]['count']++;

                continue;
            }
            [$kind, $what, $href] = self::about($report, $replays);
            $groups[$key] = [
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
                'count' => 1,
            ];
        }

        return array_values($groups);
    }

    /**
     * What a report was about, as a kind, a name and a link, the way the
     * report queue words it.
     *
     * @param  array<string, mixed>  $report
     * @param  array<string, array<string, mixed>>  $replays
     * @return array{string, string, ?string}
     */
    private static function about(array $report, array $replays): array
    {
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
    private static function named(Client $supabase, array $rows): array
    {
        $ids = array_values(array_unique(array_filter(array_column(array_filter($rows, fn (array $r) => $r['by_name'] === null), 'by'))));
        try {
            $names = $ids === [] ? [] : array_column($supabase->from('profile')->select('user_id,display_name')->in('user_id', $ids)->get(), 'display_name', 'user_id');
        } catch (SupabaseException) {
            $names = [];
        }

        return array_map(fn (array $r) => ['by_name' => $r['by'] === null ? null : ($r['by_name'] ?? $names[$r['by']] ?? 'Unknown')] + $r, $rows);
    }
}
