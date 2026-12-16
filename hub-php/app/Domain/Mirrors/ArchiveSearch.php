<?php

namespace App\Domain\Mirrors;

use Illuminate\Support\Facades\DB;

/**
 * Listed maps and games by exact internal name, in the shape springfiles'
 * `json.php` answers, for pr-downloader. Each mirror URL is the hub's
 * counting redirect to one healthy mirror copy. Engines are not offered.
 */
final class ArchiveSearch
{
    private const KINDS = ['map', 'game'];

    /**
     * @return list<array{category: string, springname: string, version: string, filename: string, size: int, sha256: string, mirrors: list<string>}>
     */
    public static function find(string $springname, ?string $category): array
    {
        if ($category !== null && ! in_array($category, self::KINDS, true)) {
            return [];
        }
        $kinds = $category === null ? self::KINDS : [$category];

        $rows = DB::table('archive as a')
            ->join('archive_mirror as am', 'am.archive_id', '=', 'a.id')
            ->join('mirror as m', 'm.id', '=', 'am.mirror_id')
            ->where('a.state', 'listed')->where('a.internal_name', $springname)->whereIn('a.kind', $kinds)
            ->where('m.enabled', true)->where('m.healthy', true)
            ->orderBy('a.listed_at')->orderBy('a.id')->orderBy('m.id')
            ->get(['a.id', 'a.kind', 'a.internal_name', 'a.version', 'a.filename', 'a.size', 'a.sha256', 'm.id as mirror_id']);

        $hub = rtrim((string) config('app.url'), '/');
        $out = [];
        foreach ($rows as $row) {
            $id = (string) $row->id;
            $out[$id] ??= [
                'category' => (string) $row->kind, 'springname' => (string) $row->internal_name,
                'version' => (string) $row->version, 'filename' => (string) $row->filename,
                'size' => (int) $row->size, 'sha256' => (string) $row->sha256, 'mirrors' => [],
            ];
            $out[$id]['mirrors'][] = $hub.'/api/v1/archives/'.$row->sha256.'/download/'.Sources::segment((string) $row->mirror_id);
        }

        return array_values($out);
    }
}
