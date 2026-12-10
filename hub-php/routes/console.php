<?php

use App\Auth\HubAccounts;
use App\Domain\Mirrors\CatalogueStore;
use App\Domain\Mirrors\HubKeys;
use App\Domain\Promotion\JobToken;
use App\Domain\Replays\RunnerLogins;
use App\Support\Dates;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('mirrors:catalogue', function () {
    $keys = HubKeys::fromConfig();
    if ($keys === null) {
        $this->error('No valid HUB_MIRROR_SECRET_KEY is set, so the catalogue cannot be signed.');

        return 1;
    }

    try {
        $store = new CatalogueStore($keys);
        if (! $store->rebuild()) {
            $this->error('The catalogue was not rebuilt. See the log for the database error.');

            return 1;
        }
        $state = (array) DB::table('catalogue_state')->where('id', true)->first(['seq']);
    } catch (QueryException $e) {
        $this->error('The catalogue was not rebuilt: '.$e->getMessage());

        return 1;
    }

    $this->line('catalogue seq '.($state['seq'] ?? 'unknown'));

    return 0;
})->purpose('Rebuild and sign the mirror catalogue now');

Artisan::command('mirrors:status', function () {
    $yesNo = fn ($value) => $value ? 'yes' : 'no';

    try {
        $mirrors = DB::table('mirror')->orderBy('id')
            ->get(['id', 'enabled', 'healthy', 'last_report_at', 'last_catalogue_seq', 'last_catalogue_generated_at'])
            ->map(fn ($m) => ['last_report_at' => Dates::stored($m->last_report_at)?->format('Y-m-d\TH:i:s\Z')] + (array) $m)->all();
        $state = (array) DB::table('catalogue_state')->where('id', true)->first(['seq', 'next_key_public', 'next_key_since_seq']);
        $stale = (new CatalogueStore(HubKeys::fromConfig()))->isStale();
    } catch (QueryException $e) {
        $this->error('Could not read the mirror tables: '.$e->getMessage());

        return 1;
    }

    foreach ($mirrors as $m) {
        $generated = $m['last_catalogue_generated_at'] ?? null;
        $this->line(sprintf(
            '%s enabled %s healthy %s last report %s catalogue seq %s generated %s',
            $m['id'],
            $yesNo($m['enabled'] ?? false),
            $yesNo($m['healthy'] ?? false),
            $m['last_report_at'] ?? 'never',
            $m['last_catalogue_seq'] ?? 'none',
            $generated === null ? 'never' : gmdate('Y-m-d\TH:i:s\Z', (int) $generated),
        ));
    }

    $this->line('stored catalogue seq '.($state['seq'] ?? 'none').($stale ? ', stale' : ', current'));

    $next = HubKeys::fromConfig()?->nextKey();
    if ($next === null) {
        $this->line('no next key set');

        return 0;
    }
    $this->line('next key '.$next['public_key']);

    $since = $state['next_key_since_seq'] ?? null;
    if ($since === null || ($state['next_key_public'] ?? null) !== $next['public_key']) {
        $this->line('waiting for: a catalogue carrying the next key. Run mirrors:catalogue.');

        return 0;
    }

    $this->line('next key since seq '.$since);
    $waiting = [];
    foreach ($mirrors as $m) {
        if (! ($m['enabled'] ?? false)) {
            continue;
        }
        $seq = $m['last_catalogue_seq'] ?? null;
        if ($seq === null || (int) $seq < (int) $since) {
            $waiting[] = $m['id'];
        }
    }
    $this->line($waiting === [] ? 'safe to switch keys' : 'waiting for: '.implode(', ', $waiting));

    return 0;
})->purpose('Show each mirror and whether the next hub key is safe to switch to');

Artisan::command('users:ban {user : The account id, or its email} {--until= : When the ban ends, such as 2027-01-31. Leave out for no end} {--lift : End the ban now} {--dry-run : Show the account and write nothing}', function () {
    $found = HubAccounts::find((string) $this->argument('user'));
    if (count($found) !== 1) {
        $this->error($found === [] ? 'No account has that id or email.' : 'More than one account has that email: '.implode(', ', $found).'. Use the id.');

        return 1;
    }
    $userId = $found[0];
    try {
        $until = $this->option('lift') ? null : HubAccounts::banEnd($this->option('until'));
    } catch (InvalidArgumentException $e) {
        $this->error($e->getMessage());

        return 1;
    }
    $name = DB::table('profile')->where('user_id', $userId)->value('display_name') ?? 'no display name';
    $this->line(sprintf('Account %s (%s), banned until: %s.', $userId, $name, DB::table('auth_user')->where('id', $userId)->value('banned_until') ?? 'not banned'));
    if ($this->option('dry-run')) {
        $this->line($until === null ? 'Would lift the ban.' : 'Would ban until '.$until.' UTC.');
        $this->line('Dry run: nothing was written.');

        return 0;
    }
    HubAccounts::ban($userId, $until);
    $this->line($until === null
        ? 'The ban is lifted.'
        : 'Banned until '.$until.' UTC. Their browser session and hub tokens stop working on their next request.');

    return 0;
})->purpose('Ban an account from signing in, or lift a ban');

Artisan::command('users:duplicates', function () {
    // Made when somebody signed in to Coilbox through Supabase after the
    // browser sign in moved, with a provider a hub account already held. The
    // hub added the Supabase account without the provider.
    $rows = DB::table('auth_user')->where('copy_hash', '')
        ->whereNotExists(fn ($query) => $query->select(DB::raw(1))->from('auth_identity')->whereColumn('auth_identity.user_id', 'auth_user.id'))
        ->orderBy('created_at')->get(['id', 'email', 'created_at']);
    $this->line(sprintf('Accounts with no provider, added from Coilbox after the browser sign in moved: %d.', $rows->count()));
    foreach ($rows as $row) {
        $same = $row->email === null ? [] : DB::table('auth_user')->where('id', '!=', $row->id)
            ->whereRaw('lower(email) = ?', [mb_strtolower((string) $row->email)])->pluck('id')->all();
        $this->line(sprintf('%s  %s  made %s  same email: %s', $row->id, $row->email ?? 'no email', $row->created_at, $same === [] ? 'none' : implode(', ', $same)));
    }

    return 0;
})->purpose('List the second accounts made by signing in to Coilbox through Supabase after the browser sign in moved. Writes nothing');

Artisan::command('promotion:token', function () {
    $made = JobToken::make();
    $this->line('Token, for the PROMOTION_TOKEN secret in tomjn/coilbox-assets. It is not stored anywhere else:');
    $this->line($made['token']);
    $this->line('');
    $this->line('Hash, for PROMOTION_TOKEN_HASH (or PROMOTION_NEXT_TOKEN_HASH while rotating) in the hub\'s .env:');
    $this->line($made['hash']);
    $this->line('');
    $this->line('Run php artisan config:cache after changing .env.');

    return 0;
})->purpose('Make a token for the daily promotion job, and the hash the hub keeps');

// Run by `schedule:run` each minute, from deploy/hub-schedule.cron.
Schedule::command('replays:data')->weeklyOn(1, '04:00')->withoutOverlapping();
// Daily, so a widget that moved or went away shows within a day (#712).
Schedule::command('widgets:fetch')->dailyAt('03:00')->withoutOverlapping();

// Daily, so a new release's name and description show within a day (#976).
Schedule::command('skins:fetch')->dailyAt('03:00')->withoutOverlapping();
// Runner logins last minutes, so an hour keeps the table small (#892).
Schedule::call(fn () => RunnerLogins::prune())->name('runner-logins-prune')->hourly();
