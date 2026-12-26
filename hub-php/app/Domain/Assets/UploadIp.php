<?php

namespace App\Domain\Assets;

use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Where an upload came from. Kept
 * while a picture is pending or rejected, and forgotten on approval by
 * {@see AssetWrites}.
 */
final class UploadIp
{
    /**
     * The address the request came from, or null. `x-real-ip` first, because
     * the proxy sets it to one address. The leftmost `x-forwarded-for` entry
     * is one a client can choose, so it is only the fallback.
     */
    public static function clientIp(Request $request): ?string
    {
        // Nginx talks to PHP directly and passes the client's headers through untouched, so a
        // header is whatever the uploader typed. The socket address is the
        // only one they cannot choose.
        $ip = (string) $request->server('REMOTE_ADDR', '');

        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;
    }

    /** Best effort. The row and the object are already written by the time this runs. */
    public static function record(string $assetId, ?string $ip): bool
    {
        if ($ip === null || $ip === '') {
            return false;
        }
        try {
            DB::table('asset_upload_ip')->insert(['asset_id' => $assetId, 'ip' => $ip, 'at' => now('UTC')->format('Y-m-d H:i:s.u')]);

            return true;
        } catch (QueryException) {
            return false;
        }
    }
}
