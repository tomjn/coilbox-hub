<?php

namespace App\Providers;

use App\Auth\HubSession;
use App\Domain\Links\CurlNetwork;
use App\Domain\Links\Network;
use App\Support\Api;
use App\Support\Bearer;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(Network::class, CurlNetwork::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The limits Supabase Auth applied per address, `token_refresh` and
        // `sign_in_sign_ups`.
        RateLimiter::for('auth-token', function (Request $request) {
            $refresh = $request->query('grant_type', $request->input('grant_type')) === 'refresh_token';
            $limit = $refresh
                ? Limit::perMinutes(5, 150)->by('refresh|'.$request->ip())
                : Limit::perMinutes(5, 30)->by('sign-in|'.$request->ip());

            return $limit->response(fn (Request $request, array $headers) => Api::error('Too many sign in requests from this address. Try again in a few minutes.', 429)->withHeaders($headers));
        });

        // Starting a Coilbox sign in, which stores it until the person comes
        // back. The same limit as swapping its code.
        RateLimiter::for('auth-authorize', function (Request $request) {
            return Limit::perMinutes(5, 30)->by('authorize|'.$request->ip())
                ->response(fn (Request $request, array $headers) => Api::error('Too many sign in requests from this address. Try again in a few minutes.', 429)->withHeaders($headers));
        });

        // Codes from an authenticator app, per account so a stolen provider
        // account cannot keep guessing. The same limit Supabase Auth set for
        // `token_verifications`.
        RateLimiter::for('auth-code', function (Request $request) {
            return Limit::perMinutes(5, 30)
                ->by('code|'.(HubSession::userId() ?? $request->ip()))
                ->response(fn (Request $request, array $headers) => response('Too many codes tried. Wait a few minutes, then try the newest code.', 429, $headers));
        });

        // Link cards for Coilbox chat (#654). A cached card costs nothing, so
        // the limit is there to stop one address making the hub fetch pages
        // for it. A message can carry a few links, each with a picture, so
        // pictures get the larger limit.
        RateLimiter::for('link-card', function (Request $request) {
            return Limit::perMinute(60)->by('link-card|'.$request->ip())
                ->response(fn (Request $request, array $headers) => Api::error('Too many link previews from this address. Try again in a minute.', 429)->withHeaders($headers));
        });
        // The publish form reading a pasted code before it is published. A
        // code can be 512 KiB and compressed, so each read costs a decode.
        // Per signed in account, at the link card's 60 a minute. The form asks
        // after each paste, when the box loses focus with new text in it, and
        // once for each file chosen.
        RateLimiter::for('publish-preview', function (Request $request) {
            return Limit::perMinute(60)->by('publish-preview|'.(HubSession::userId() ?? $request->ip()))
                ->response(fn (Request $request, array $headers) => response()->json(['ok' => false, 'reason' => 'Too many checks just now. You can still publish.'], 429, $headers));
        });
        RateLimiter::for('link-image', function (Request $request) {
            return Limit::perMinute(240)->by('link-image|'.$request->ip())
                ->response(fn (Request $request, array $headers) => Api::error('Too many link pictures from this address. Try again in a minute.', 429)->withHeaders($headers));
        });

        // Replay runners asking for work. Per key, so one runner cannot crowd
        // out another from the same address. Four runners that obey the wait
        // the hub tells them send 4 claims in five minutes while the queue is
        // empty. The 120 is a choice and not a measurement.
        RateLimiter::for('runner-claim', function (Request $request) {
            $token = Bearer::token($request);

            return Limit::perMinutes(5, 120)->by('runner-claim|'.($token === null ? $request->ip() : hash('sha256', $token)))
                ->response(fn (Request $request, array $headers) => Api::error('Too many claims from this key. Wait for the time the hub gave, then ask again.', 429)->withHeaders($headers));
        });

        // Usage reports from Coilbox. An install sends one a day, so 30 in
        // five minutes lets a LAN party of installs report from one address.
        RateLimiter::for('usage', function (Request $request) {
            return Limit::perMinutes(5, 30)->by('usage|'.$request->ip())
                ->response(fn (Request $request, array $headers) => Api::error('Too many usage reports from this address. Try again in a few minutes.', 429)->withHeaders($headers));
        });
    }
}
