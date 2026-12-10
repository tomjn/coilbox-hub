<?php

namespace App\Domain\Assets;

use App\Data\Values;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Where an upload came from, `lib/assets/uploadIp.ts` in the Next app. Kept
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
        // On Vercel the platform set x-real-ip. Here Nginx talks to PHP
        // directly and passes the client's headers through untouched, so a
        // header is whatever the uploader typed. The socket address is the
        // only one they cannot choose.
        $ip = (string) $request->server('REMOTE_ADDR', '');

        return $ip !== '' && self::isIpAddress($ip) ? $ip : null;
    }

    /** Loose on purpose. It keeps junk out of the column. */
    public static function isIpAddress(string $value): bool
    {
        if (preg_match('/^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/D', $value, $m)) {
            return (int) $m[1] <= 255 && (int) $m[2] <= 255 && (int) $m[3] <= 255 && (int) $m[4] <= 255;
        }

        return preg_match('/^[0-9a-f]{0,4}(:[0-9a-f]{0,4}){2,7}$/Di', $value) === 1;
    }

    /** Best effort. The row and the object are already written by the time this runs. */
    public static function record(string $assetId, ?string $ip): bool
    {
        if ($ip === null || $ip === '') {
            return false;
        }
        try {
            DB::table('asset_upload_ip')->insert(['asset_id' => $assetId, 'ip' => $ip, 'at' => Values::now()]);

            return true;
        } catch (QueryException) {
            return false;
        }
    }
}
