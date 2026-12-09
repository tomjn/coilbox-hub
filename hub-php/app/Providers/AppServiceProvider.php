<?php

namespace App\Providers;

use App\Auth\HubSession;
use App\Domain\Links\CurlNetwork;
use App\Domain\Links\Network;
use App\Support\Api;
use App\Support\RequestTiming;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
        $this->app->singleton(RequestTiming::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Feeds the `db` entry of the `Server-Timing` header (#985).
        DB::listen(fn (QueryExecuted $query) => $this->app->make(RequestTiming::class)->query($query->time));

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

        // A replay runner starting a sign in from its terminal (#892). It has
        // no key yet, so it is limited by address, as `auth-authorize` is.
        RateLimiter::for('runner-login', function (Request $request) {
            return Limit::perMinutes(5, (int) config('hub.runners.login_starts'))->by('runner-login|'.$request->ip())
                ->response(fn (Request $request, array $headers) => Api::json(
                    ['error' => 'Too many runner logins started from this address. Wait for the time the hub gave, then try again.', 'reason' => 'too_many_requests'],
                    429,
                    'no-store',
                )->withHeaders($headers));
        });

        // Codes typed on /add-runner, per account so nobody can keep guessing
        // other people's codes. The same limit as `auth-code`.
        RateLimiter::for('runner-code', function (Request $request) {
            return Limit::perMinutes(5, (int) config('hub.runners.login_codes'))
                ->by('runner-code|'.(HubSession::userId() ?? $request->ip()))
                ->response(fn (Request $request, array $headers) => response('Too many runner codes tried. Wait a few minutes, then try again.', 429, $headers));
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

        // Usage reports from Coilbox. An install sends one a day, so 30 in
        // five minutes lets a LAN party of installs report from one address.
        RateLimiter::for('usage', function (Request $request) {
            return Limit::perMinutes(5, 30)->by('usage|'.$request->ip())
                ->response(fn (Request $request, array $headers) => Api::error('Too many usage reports from this address. Try again in a few minutes.', 429)->withHeaders($headers));
        });
    }
}
