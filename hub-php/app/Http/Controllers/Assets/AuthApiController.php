<?php

namespace App\Http\Controllers\Assets;

use App\Auth\CoilboxSignIn;
use App\Auth\HubTokens;
use App\Domain\Assets\AuthDiscovery;
use App\Http\Controllers\Controller;
use App\Support\Api;
use App\Support\Bearer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Coilbox's sign in on the hub: `GET /api/v1/auth` and the authorize, token
 * and logout endpoints it lists. Coilbox has one configurable address, the
 * hub, and discovers the endpoints and the vendored file digests from here.
 * Since #636 the hub answers every request itself. A token Supabase issued is
 * refused, and that copy of Coilbox signs in again.
 */
class AuthApiController extends Controller
{
    /** The grants the token endpoint takes, and the fields each needs. */
    private const GRANTS = [
        'pkce' => ['auth_code', 'code_verifier'],
        'refresh_token' => ['refresh_token'],
    ];

    /** A day, not the API's usual minute: the values change close to never and a client asks on every sign in. */
    public function show(): JsonResponse
    {
        return Api::json(AuthDiscovery::body(), 200, 'public, max-age=86400, s-maxage=86400');
    }

    /** `GET /api/v1/auth/authorize`. Sends the browser to the provider, see {@see CoilboxSignIn}. */
    public function authorize(Request $request): RedirectResponse|JsonResponse
    {
        $provider = $request->query('provider');
        $redirectTo = $request->query('redirect_to');
        $challenge = $request->query('code_challenge');
        $method = $request->query('code_challenge_method');
        $refusal = CoilboxSignIn::refuse($provider, $redirectTo, $challenge, $method);
        if ($refusal !== null) {
            return self::answer($refusal);
        }

        return CoilboxSignIn::start($provider, $redirectTo, $challenge, $method);
    }

    /**
     * `POST /api/v1/auth/token`. Swaps a PKCE code for a session, or a
     * refresh token for a new session, in the shape Supabase Auth answered
     * with (#592), so Coilbox reads it as it read Supabase. `grant_type` may
     * come in the query, as Supabase took it, or the body.
     */
    public function token(Request $request): JsonResponse
    {
        $grant = $request->query('grant_type', $request->input('grant_type'));
        $required = self::GRANTS[is_string($grant) ? $grant : ''] ?? null;
        if ($required === null) {
            return Api::error('grant_type must be "pkce" or "refresh_token".', 400);
        }
        $fields = [];
        foreach ($required as $name) {
            $value = $request->input($name);
            if (! is_string($value) || $value === '') {
                return Api::error("\"$name\" must be a non-empty string.", 400);
            }
            $fields[$name] = $value;
        }
        if ($grant === 'pkce') {
            return self::answer(CoilboxSignIn::exchange($fields['auth_code'], $fields['code_verifier']));
        }

        return self::answer(HubTokens::refresh($fields['refresh_token'])
            ?? HubTokens::refusal(400, 'refresh_token_not_found', 'Invalid Refresh Token: Refresh Token Not Found'));
    }

    /**
     * `POST /api/v1/auth/logout`. Ends the session the bearer token belongs
     * to, so a copied refresh token stops working. Signing out only on the
     * computer left the refresh token valid.
     */
    public function logout(Request $request): JsonResponse|Response
    {
        $token = Bearer::token($request);
        if ($token === null || ! HubTokens::isAccessToken($token)) {
            return Api::error('Send an access token as "Authorization: Bearer <token>".', 401);
        }
        if (! HubTokens::signOut($token)) {
            return Api::error('That access token has expired. Refresh it and send the new one.', 401);
        }

        return new Response('', 204, Api::CORS_HEADERS);
    }

    /**
     * A token answer or refusal, sent as Supabase sent its own.
     *
     * @param  array{0: int, 1: array<string, mixed>}  $answer
     */
    private static function answer(array $answer): JsonResponse
    {
        // Tokens must never sit in a shared cache.
        return response()->json($answer[1], $answer[0], Api::CORS_HEADERS + ['Cache-Control' => 'no-store']);
    }
}
