<?php

namespace App\Domain\Moderation;

use App\Data\Client;
use App\Data\DataException;
use App\Data\StagedObjects;
use App\Domain\Assets\Asset;
use RuntimeException;

/**
 * What the hub is spending against the allowances that can end it,
 * ported from the Next app's `lib/assets/meters.ts` (issue #113). The daily
 * job in tomjn/coilbox-assets reads them and fails when one is past the alert
 * fraction.
 *
 * The host does not tell an application what it has used, so
 * every meter says how its number was arrived at: `counted` from the hub's
 * database, `estimated` from it for something it only partly describes, or
 * `dashboard`, which has no number at all. A stale constant shown as if it
 * were live would be worse than no meter.
 */
final class Meters
{
    private const GIB = 1024 * 1024 * 1024;

    private const VERCEL_WINDOW_DAYS = 30;

    public const VERCEL_FAST_DATA_TRANSFER_ALLOWANCE_BYTES = 100 * self::GIB;

    /** GitHub Pages publishes at most 1 GB, and asks for under 100 GB of bandwidth a month. */
    public const PAGES_PUBLISHED_ALLOWANCE_BYTES = self::GIB;

    public const PAGES_BANDWIDTH_SOFT_ALLOWANCE_BYTES = 100 * self::GIB;

    /** How full a counted meter is before the daily job fails. One fraction for all of them. */
    public const ALERT_FRACTION = 0.75;

    /** Render angles are one class: the angle is identity, not accounting. */
    public static function assetClass(string $variant): string
    {
        return str_starts_with($variant, Asset::unitRenderVariantPrefix()) ? 'render' : $variant;
    }

    /**
     * The durable tier by class, largest first.
     *
     * @param  list<array{tier: string, variant: string, objects: int, bytes: int}>  $rows
     * @return list<array{name: string, objects: int, bytes: int}>
     */
    public static function durableClasses(array $rows): array
    {
        $classes = [];
        foreach ($rows as $row) {
            if ($row['tier'] !== 'static') {
                continue;
            }
            $name = self::assetClass($row['variant']);
            $classes[$name] ??= ['name' => $name, 'objects' => 0, 'bytes' => 0];
            $classes[$name]['objects'] += (int) $row['objects'];
            $classes[$name]['bytes'] += (int) $row['bytes'];
        }
        $classes = array_values($classes);
        usort($classes, fn ($a, $b) => $b['bytes'] <=> $a['bytes']);

        return $classes;
    }

    /**
     * Every meter, read now, with the secret key: both functions are granted
     * to nothing else, and the counts include rows `asset_read_approved` hides.
     *
     * @return array{at: string, durable: list<array<string, mixed>>, meters: list<array<string, mixed>>}
     */
    public static function fetch(Client $admin, \DateTimeInterface $now): array
    {
        try {
            $rows = $admin->rpc('asset_storage_usage');
        } catch (DataException $e) {
            throw new RuntimeException('Could not read what the stores hold: '.$e->getMessage(), 0, $e);
        }
        // Null is not zero. A broken query read as an empty store would report
        // full headroom at the moment nobody can check.
        try {
            $bucketBytes = (int) ($admin->rpc('staged_pictures_bucket_bytes') ?? 0);
        } catch (DataException) {
            $bucketBytes = null;
        }
        $rows = is_array($rows) ? $rows : [];
        $static = 0;
        foreach ($rows as $row) {
            if ($row['tier'] === 'static') {
                $static += (int) $row['bytes'];
            }
        }

        return [
            'at' => self::iso($now),
            'durable' => self::durableClasses($rows),
            'meters' => [
                ...self::dropletMeters($bucketBytes),
                [
                    'name' => 'Vercel fast data transfer, last '.self::VERCEL_WINDOW_DAYS.' days',
                    'basis' => 'dashboard',
                    'used' => null,
                    'allowance' => self::VERCEL_FAST_DATA_TRANSFER_ALLOWANCE_BYTES,
                    'note' => 'Only older copies of Coilbox still come through coilbox-hub.vercel.app. Vercel '
                        .'redirects their page requests and passes /api/v1/ and /i/ through to the hub, so every '
                        .'one of those responses counts here. Not exposed to the application. Read it off the '
                        .'project dashboard.',
                ],
                [
                    'name' => 'GitHub Pages published size',
                    'basis' => 'estimated',
                    'used' => $static,
                    'allowance' => self::PAGES_PUBLISHED_ALLOWANCE_BYTES,
                    'note' => 'Summed from the rows promoted to coilbox-assets on GitHub Pages. An estimate of the '
                        .'published site rather than a measurement of it: the site also holds the atlas, the '
                        .'notice and anything committed by hand, and git objects are not row bytes. See the '
                        .'breakdown by class.',
                ],
                [
                    'name' => 'GitHub Pages bandwidth this month',
                    'basis' => 'dashboard',
                    'used' => null,
                    'allowance' => self::PAGES_BANDWIDTH_SOFT_ALLOWANCE_BYTES,
                    'note' => 'A soft limit, and GitHub publishes no figure for it anywhere a job could read. There '
                        .'is nothing to report until somebody is emailed about it.',
                ],
            ],
        ];
    }

    /**
     * The staging store's meters. Staged pictures are on the droplet's disk
     * (#598). What can run out is the disk, which the hub, its logs and
     * MariaDB share, so the meter is the whole disk.
     *
     * @return list<array<string, mixed>>
     */
    private static function dropletMeters(?int $stagedBytes): array
    {
        $folder = is_dir(StagedObjects::root()) ? StagedObjects::root() : storage_path();
        $total = @disk_total_space($folder);
        $free = @disk_free_space($folder);
        $measured = is_float($total) && is_float($free) && $total > 0;

        return [
            [
                'name' => 'Droplet disk',
                'basis' => 'counted',
                'used' => $measured ? (int) ($total - $free) : null,
                'allowance' => $measured ? (int) $total : 1,
                'note' => 'Everything on the disk staged pictures are kept on, which the hub, its logs and MariaDB '
                    .'share. Staged pictures are '.($stagedBytes === null ? 'not measurable' : self::formatBytes($stagedBytes))
                    .' of it, every upload whatever its moderation state. A full disk stops uploads and can stop the hub.',
            ],
        ];
    }

    /** How full a meter is, or null when nothing measured it. @param array<string, mixed> $meter */
    public static function headroom(array $meter): ?float
    {
        return $meter['used'] === null ? null : $meter['used'] / $meter['allowance'];
    }

    /**
     * The meters past the alert fraction, as lines to print. A `dashboard`
     * meter has no number, so it can neither raise nor clear an alert.
     *
     * @param  array{meters: list<array<string, mixed>>}  $report
     * @return list<string>
     */
    public static function headroomAlerts(array $report): array
    {
        $out = [];
        foreach ($report['meters'] as $meter) {
            $full = self::headroom($meter);
            if ($full !== null && $full >= self::ALERT_FRACTION) {
                $out[] = $meter['name'].': '.self::formatBytes($meter['used'] ?? 0).' of '.self::formatBytes($meter['allowance'])
                    .', which is past '.round(self::ALERT_FRACTION * 100).'% of the allowance.';
            }
        }

        return $out;
    }

    /** A byte count in binary units, which is what the allowances are written in. */
    public static function formatBytes(int|float $bytes): string
    {
        $units = ['B', 'KiB', 'MiB', 'GiB'];
        $value = $bytes;
        $at = 0;
        while ($value >= 1024 && $at < count($units) - 1) {
            $value /= 1024;
            $at++;
        }

        return ($at === 0 ? (string) $value : number_format($value, 1, '.', '')).' '.$units[$at];
    }

    /** `Date.toISOString()`. */
    public static function iso(\DateTimeInterface $at): string
    {
        return \DateTimeImmutable::createFromInterface($at)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }
}
