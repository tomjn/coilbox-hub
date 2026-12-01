<?php

namespace App\Domain\Replays;

use App\Supabase\Local\StagedObjects;
use App\Supabase\Local\Values;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The lobby servers replays are played on (#789). A replay does not say which
 * server it came from, so each sender names a host and port. Moderators keep
 * the list of servers, each with one or more addresses.
 *
 * The replay keeps the address that stands: an autohost's over Coilbox's.
 * Senders of the same kind who name different servers leave it unknown and
 * mark a conflict for moderators. Two hosts of the same server agree.
 */
final class LobbyServers
{
    /** The most characters a server's name may have. */
    public const LABEL_MAX = 100;

    /** Conflicts listed on the moderation page, newest first. */
    public const CONFLICTS_SHOWN = 100;

    private const SLUG = '/\A[a-z0-9]+(-[a-z0-9]+)*\z/';

    private const SLUG_MAX = 40;

    /**
     * The server a replay no sender named one for is taken to be on, by its
     * game, as {@see guess} gives it (#847). Any other game is taken to be on
     * {@see GUESS_OTHERWISE}.
     */
    private const GUESSES = ['Zero-K' => ['zero-k.info', 8200], 'Beyond All Reason' => ['server4.beyondallreason.info', 8200]];

    private const GUESS_OTHERWISE = ['lobby.recoilengine.org', 8200];

    private const HOST = '/\A[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*\z/';

    /**
     * The `lobby_host` and `lobby_port` of an upload, both or neither.
     *
     * @param  array<string, mixed>  $json
     * @return array{host: string, port: int}|null|string null for none, or what is wrong
     */
    public static function fromRequest(array $json): array|string|null
    {
        $host = $json['lobby_host'] ?? null;
        $port = $json['lobby_port'] ?? null;
        if ($host === null && $port === null) {
            return null;
        }
        $address = is_string($host) && is_int($port) ? self::address($host, $port) : null;

        return $address ?? 'lobby_host and lobby_port must be sent together, as the lobby server\'s host name and a port from 1 to 65535.';
    }

    /**
     * A host and port as kept: lower case, with no trailing dot.
     *
     * @return array{host: string, port: int}|null null when either is not valid
     */
    public static function address(string $host, int $port): ?array
    {
        // One trailing dot is the DNS root. More than one is not a host name.
        $host = preg_replace('/\.\z/', '', strtolower(trim($host)));
        if (strlen($host) > 253 || preg_match(self::HOST, $host) !== 1 || $port < 1 || $port > 65535) {
            return null;
        }

        return ['host' => $host, 'port' => $port];
    }

    /** The server a replay was played on, or null when it is unknown. */
    public static function of(string $gameId): ?object
    {
        return DB::table('replay')->where('replay.game_id', $gameId)
            ->join('lobby_server_address as a', fn ($j) => $j->on('a.host', '=', 'replay.lobby_host')->on('a.port', '=', 'replay.lobby_port'))
            ->join('lobby_server as s', 's.id', '=', 'a.lobby_server_id')
            ->first(['s.id', 's.label']);
    }

    /**
     * The address of the server a listed replay was played on, as Coilbox opens
     * it at `/players/lookup`. Null for a replay that is not listed, or whose
     * address no server in the list holds, as {@see of} says. A guess from the
     * replay's game counts, as it does for the replay's page and players.
     *
     * @return array{host: string, port: int}|null
     */
    public static function addressOf(string $gameId): ?array
    {
        $row = DB::table('replay')->where('replay.game_id', $gameId)->where('replay.state', 'listed')
            ->join('lobby_server_address as a', fn ($j) => $j->on('a.host', '=', 'replay.lobby_host')->on('a.port', '=', 'replay.lobby_port'))
            ->first(['a.host', 'a.port']);

        return $row === null ? null : ['host' => (string) $row->host, 'port' => (int) $row->port];
    }

    /** The server with this address name, or null when no server has it. */
    public static function named(string $slug): ?object
    {
        return DB::table('lobby_server')->where('slug', $slug)->first(['slug', 'label']);
    }

    /** The server holding this address, as {@see address} keeps one, or null when no server does. */
    public static function at(string $host, int $port): ?object
    {
        return DB::table('lobby_server_address as a')->join('lobby_server as s', 's.id', '=', 'a.lobby_server_id')
            ->where('a.host', $host)->where('a.port', $port)->first(['s.id', 's.slug']);
    }

    /** Works out which address stands for a replay from its senders. Call after any change to them. */
    public static function settle(string $gameId): void
    {
        $senders = DB::table('replay_sender')->where('game_id', $gameId)->whereNotNull('lobby_host')
            ->get(['lobby_host', 'lobby_port', 'autohost']);
        $autohosts = $senders->filter(fn ($s) => (bool) $s->autohost);
        $pool = $autohosts->isNotEmpty() ? $autohosts : $senders;
        $addresses = $pool->map(fn ($s) => ['host' => (string) $s->lobby_host, 'port' => (int) $s->lobby_port])
            ->unique(fn ($a) => $a['host'].':'.$a['port'])->sortBy(fn ($a) => $a['host'].':'.$a['port'])->values()->all();

        $chosen = null;
        if (count($addresses) === 1) {
            $chosen = $addresses[0];
        } elseif (count($addresses) > 1) {
            $servers = DB::table('lobby_server_address')->where(function ($q) use ($addresses) {
                foreach ($addresses as $a) {
                    $q->orWhere(fn ($w) => $w->where('host', $a['host'])->where('port', $a['port']));
                }
            })->pluck('lobby_server_id')->all();
            if (count($servers) === count($addresses) && count(array_unique($servers)) === 1) {
                $chosen = $addresses[0];
            }
        }

        // With no sender naming a server, a guess from the replay's game stands.
        if ($addresses === [] && (bool) DB::table('replay')->where('game_id', $gameId)->value('lobby_guessed')) {
            Players::refresh($gameId);

            return;
        }
        DB::table('replay')->where('game_id', $gameId)->update([
            'lobby_host' => $chosen['host'] ?? null,
            'lobby_port' => $chosen['port'] ?? null,
            'lobby_conflict' => $chosen === null && $addresses !== [],
            'lobby_guessed' => false,
        ]);
        Players::refresh($gameId);
    }

    /**
     * The address a replay of this game is taken to be on when no sender named
     * one (#847), or null when no server in the list has it.
     *
     * @return array{host: string, port: int}|null
     */
    public static function guessFor(?string $game): ?array
    {
        $address = self::guessedAddress($game);

        return self::at($address['host'], $address['port']) === null ? null : $address;
    }

    /**
     * The address the rule names for this game, in the list or not.
     *
     * @return array{host: string, port: int}
     */
    public static function guessedAddress(?string $game): array
    {
        [$host, $port] = self::GUESSES[$game ?? ''] ?? self::GUESS_OTHERWISE;

        return ['host' => $host, 'port' => $port];
    }

    /** Listed replays with no server, whose senders named none, oldest game id first. */
    public static function unnamed(): Builder
    {
        return DB::table('replay')->where('state', 'listed')->whereNull('lobby_host')
            ->whereNotExists(fn ($q) => $q->from('replay_sender as s')->whereColumn('s.game_id', 'replay.game_id')->whereNotNull('s.lobby_host'))
            ->orderBy('game_id');
    }

    /**
     * Gives one of the {@see unnamed} replays the server its game is taken to
     * be on, kept as a guess, and works out its players. A sender who names a
     * server later replaces it through {@see settle}.
     *
     * @return array{host: string, port: int}|null the address given, or null for none
     */
    public static function guess(string $gameId): ?array
    {
        return DB::transaction(function () use ($gameId) {
            $replay = self::unnamed()->where('game_id', $gameId)->lockForUpdate()->first(['game']);
            $address = $replay === null ? null : self::guessFor($replay->game);
            if ($address === null) {
                return null;
            }
            DB::table('replay')->where('game_id', $gameId)->update(['lobby_host' => $address['host'], 'lobby_port' => $address['port'], 'lobby_guessed' => true]);
            Players::refresh($gameId);

            return $address;
        });
    }

    /**
     * Every server with its addresses, how many replays each address holds,
     * and how many of those have it as a guess from their game.
     *
     * @return list<array{id: int, label: string, slug: ?string, listed: bool, created_at: string, addresses: list<array{id: int, host: string, port: int, protocol: ?string, tls: ?string, self_signed: bool, replays: int, guessed: int}>}>
     */
    public static function all(): array
    {
        $counts = self::replayCounts();
        $guessed = self::replayCounts(guessed: true);
        $addresses = DB::table('lobby_server_address')->orderBy('host')->orderBy('port')->get()->groupBy('lobby_server_id');

        return DB::table('lobby_server')->orderBy('label')->get()->map(fn ($s) => [
            'id' => (int) $s->id,
            'label' => (string) $s->label,
            'slug' => $s->slug === null ? null : (string) $s->slug,
            'listed' => (bool) $s->listed,
            'created_at' => (string) $s->created_at,
            'addresses' => ($addresses[$s->id] ?? collect())->map(fn ($a) => [
                'id' => (int) $a->id, 'host' => (string) $a->host, 'port' => (int) $a->port,
                'protocol' => $a->protocol, 'tls' => $a->tls, 'self_signed' => (bool) $a->self_signed,
                'replays' => $counts[$a->host.':'.$a->port] ?? 0,
                'guessed' => $guessed[$a->host.':'.$a->port] ?? 0,
            ])->values()->all(),
        ])->all();
    }

    /**
     * Addresses replays were sent with that no server holds, most replays first.
     *
     * @return list<array{host: string, port: int, replays: int}>
     */
    public static function unknown(): array
    {
        $known = DB::table('lobby_server_address')->get(['host', 'port'])->map(fn ($a) => $a->host.':'.$a->port)->flip();
        $unknown = [];
        foreach (self::replayCounts() as $key => $replays) {
            if (! isset($known[$key])) {
                [$host, $port] = explode(':', $key);
                $unknown[] = ['host' => $host, 'port' => (int) $port, 'replays' => $replays];
            }
        }
        usort($unknown, fn ($a, $b) => [$b['replays'], $a['host'], $a['port']] <=> [$a['replays'], $b['host'], $b['port']]);

        return $unknown;
    }

    /**
     * Replays whose senders named different servers, newest first, with what each sender named.
     *
     * @return list<array{game_id: string, state: string, senders: list<array{name: string, host: string, port: int, autohost: bool}>}>
     */
    public static function conflicts(int $limit = self::CONFLICTS_SHOWN): array
    {
        $replays = DB::table('replay')->where('lobby_conflict', true)->orderByDesc('created_at')->limit($limit)->get(['game_id', 'state']);
        $senders = DB::table('replay_sender')->whereIn('game_id', $replays->pluck('game_id'))->whereNotNull('lobby_host')
            ->orderBy('sent_at')->get()->groupBy('game_id');

        return $replays->map(fn ($r) => [
            'game_id' => (string) $r->game_id,
            'state' => (string) $r->state,
            'senders' => ($senders[$r->game_id] ?? collect())->map(fn ($s) => [
                'name' => (string) $s->name, 'host' => (string) $s->lobby_host, 'port' => (int) $s->lobby_port, 'autohost' => (bool) $s->autohost,
            ])->values()->all(),
        ])->all();
    }

    /**
     * Adds a server with no address name, so it is off `/servers` until it has
     * one. The moderators' form goes through {@see add} instead.
     *
     * @return string|null what is wrong, or null when the server was added
     */
    public static function create(string $label, string $host, int $port, string $by): ?string
    {
        $errors = self::add(['label' => $label, 'host' => $host, 'port' => $port], $by)['errors'];

        return $errors === [] ? null : reset($errors);
    }

    /**
     * Adds a server with its first address and its address name. An empty `slug` says "work one out
     * from the name": the name as a slug, cut to 40 characters, with `-2`,
     * `-3` and so on after it while another server has it, or the host when
     * the name has no letters or digits. A missing `slug` key leaves the
     * server without one. A slug given by a moderator that another server has
     * is refused, not changed.
     *
     * The address also takes `protocol`, `tls` and `self_signed`, as {@see connection} reads them.
     *
     * @param  array{label?: string, host?: string, port?: int, slug?: string, protocol?: ?string, tls?: ?string, self_signed?: mixed}  $input
     * @return array{errors: array<string, string>, slug: ?string} what is wrong by field name, and the address name the server got
     */
    public static function add(array $input, string $by): array
    {
        $label = trim($input['label'] ?? '');
        $host = $input['host'] ?? '';
        $port = $input['port'] ?? 0;
        $slug = isset($input['slug']) ? strtolower(trim($input['slug'])) : null;

        $connection = self::connection($input);
        $errors = $connection['errors'] + array_filter([
            'label' => $label === '' || mb_strlen($label) > self::LABEL_MAX ? self::badLabel() : null,
            'host' => self::address($host, 1) === null ? 'Give a host name, such as server4.beyondallreason.info.' : null,
            'port' => $port < 1 || $port > 65535 ? 'Give a port from 1 to 65535.' : null,
            'slug' => $slug !== null && $slug !== '' && ! self::validSlug($slug) ? self::badSlug() : null,
        ]);
        if ($errors !== []) {
            return ['errors' => $errors, 'slug' => null];
        }
        $address = self::address($host, $port);

        return DB::transaction(function () use ($label, $address, $by, $slug, $connection) {
            $errors = [];
            if (self::taken($address)) {
                $errors['host'] = self::takenMessage($address);
            }
            if ($slug === '') {
                $slug = self::slugFor($label, $address['host']);
            } elseif ($slug !== null && ($other = DB::table('lobby_server')->where('slug', $slug)->lockForUpdate()->value('label')) !== null) {
                $errors['slug'] = $slug.' already belongs to '.$other.'.';
            }
            if ($errors !== []) {
                return ['errors' => $errors, 'slug' => null];
            }
            $id = DB::table('lobby_server')->insertGetId(['label' => $label, 'slug' => $slug, 'created_by' => $by, 'created_at' => Values::now()]);
            DB::table('lobby_server_address')->insert(['lobby_server_id' => $id, ...$address, ...$connection['values']]);
            self::resettle($address);
            Players::refreshAddress($address['host'], $address['port']);

            return ['errors' => [], 'slug' => $slug];
        });
    }

    /**
     * Gives every server with no address name one worked out from its name, as
     * {@see add} does. Servers whose name and host give none are left.
     *
     * @return int servers named
     */
    public static function nameTheUnnamed(): int
    {
        $named = 0;
        foreach (DB::table('lobby_server')->whereNull('slug')->orderBy('id')->get(['id', 'label']) as $server) {
            $named += DB::transaction(function () use ($server) {
                $host = (string) DB::table('lobby_server_address')->where('lobby_server_id', $server->id)->orderBy('id')->value('host');
                $slug = self::slugFor((string) $server->label, $host);

                return $slug !== null && DB::table('lobby_server')->where('id', $server->id)->whereNull('slug')->update(['slug' => $slug]) === 1 ? 1 : 0;
            });
        }

        return $named;
    }

    /** An address name no server has, from a name or else a host. Null when neither has a letter or digit. */
    private static function slugFor(string $label, string $host): ?string
    {
        $base = self::slugOf($label) ?? self::slugOf(str_replace('.', '-', $host));
        if ($base === null) {
            return null;
        }
        for ($n = 1; ; $n++) {
            $suffix = $n === 1 ? '' : '-'.$n;
            $slug = rtrim(substr($base, 0, self::SLUG_MAX - strlen($suffix)), '-').$suffix;
            if (DB::table('lobby_server')->where('slug', $slug)->lockForUpdate()->doesntExist()) {
                return $slug;
            }
        }
    }

    private static function slugOf(string $text): ?string
    {
        $slug = rtrim(substr(Str::slug($text), 0, self::SLUG_MAX), '-');

        return self::validSlug($slug) ? $slug : null;
    }

    private static function validSlug(string $slug): bool
    {
        return strlen($slug) <= self::SLUG_MAX && preg_match(self::SLUG, $slug) === 1;
    }

    private static function badSlug(): string
    {
        return 'Use 1 to '.self::SLUG_MAX.' lower case letters, digits and hyphens for the address name, such as bar or spring-1.';
    }

    /**
     * Sets the server's slug, its part of a page address. An empty slug takes
     * it away. A slug is 1 to 40 lower case letters, digits and single
     * hyphens, starting and ending with a letter or digit, and no other server
     * may have it.
     *
     * @return string|null what is wrong, or null when it was set
     */
    public static function setSlug(int $serverId, string $slug): ?string
    {
        $slug = strtolower(trim($slug));
        if ($slug !== '' && ! self::validSlug($slug)) {
            return self::badSlug();
        }

        return DB::transaction(function () use ($serverId, $slug) {
            if (DB::table('lobby_server')->where('id', $serverId)->lockForUpdate()->doesntExist()) {
                return 'That server is not in the list.';
            }
            $other = $slug === '' ? null : DB::table('lobby_server')->where('slug', $slug)->where('id', '<>', $serverId)->lockForUpdate()->value('label');
            if ($other !== null) {
                return $slug.' already belongs to '.$other.'.';
            }
            DB::table('lobby_server')->where('id', $serverId)->update(['slug' => $slug === '' ? null : $slug]);

            return null;
        });
    }

    /**
     * @param  array{protocol?: ?string, tls?: ?string, self_signed?: mixed}  $settings  as {@see connection} reads them
     * @return string|null what is wrong, or null when the address was added
     */
    public static function addAddress(int $serverId, string $host, int $port, array $settings = []): ?string
    {
        $address = self::address($host, $port);
        if ($address === null) {
            return self::badAddress();
        }
        $connection = self::connection($settings);
        if ($connection['errors'] !== []) {
            return reset($connection['errors']);
        }

        return DB::transaction(function () use ($serverId, $address, $connection) {
            if (DB::table('lobby_server')->where('id', $serverId)->doesntExist()) {
                return 'That server is not in the list.';
            }
            if (self::taken($address)) {
                return self::takenMessage($address);
            }
            DB::table('lobby_server_address')->insert(['lobby_server_id' => $serverId, ...$address, ...$connection['values']]);
            self::resettle($address);
            Players::refreshAddress($address['host'], $address['port']);

            return null;
        });
    }

    /**
     * Sets how to connect to one address: its protocol, its TLS and whether
     * its certificate is self-signed (#835).
     *
     * @param  array{protocol?: ?string, tls?: ?string, self_signed?: mixed}  $settings  as {@see connection} reads them
     * @return string|null what is wrong, or null when they were set
     */
    public static function setConnection(int $addressId, array $settings): ?string
    {
        $connection = self::connection($settings);
        if ($connection['errors'] !== []) {
            return reset($connection['errors']);
        }

        if (DB::table('lobby_server_address')->where('id', $addressId)->doesntExist()) {
            return 'That address is not in the list.';
        }
        DB::table('lobby_server_address')->where('id', $addressId)->update($connection['values']);

        return null;
    }

    /**
     * An address's connection settings from a form or request. Blank or missing
     * protocol and TLS are null, which the pages call "not given".
     *
     * @param  array<string, mixed>  $input
     * @return array{values: array{protocol: ?string, tls: ?string, self_signed: bool}, errors: array<string, string>}
     */
    private static function connection(array $input): array
    {
        $values = [];
        $errors = [];
        foreach (['protocol' => [LobbyServerPages::PROTOCOLS, 'Pick a protocol from the list.'], 'tls' => [LobbyServerPages::TLS, 'Pick a TLS setting from the list.']] as $field => [$options, $message]) {
            $value = $input[$field] ?? null;
            if ($value !== null && ! is_string($value)) {
                $errors[$field] = $message;
            } elseif ($value !== null && trim($value) !== '' && ! isset($options[trim($value)])) {
                $errors[$field] = $message;
            }
            $values[$field] = is_string($value) && trim($value) !== '' ? trim($value) : null;
        }
        $values['self_signed'] = (bool) ($input['self_signed'] ?? false);

        return ['values' => $values, 'errors' => $errors];
    }

    /** False when there was no such address. */
    public static function removeAddress(int $id): bool
    {
        return DB::transaction(function () use ($id) {
            $row = DB::table('lobby_server_address')->where('id', $id)->first();
            if ($row === null) {
                return false;
            }
            DB::table('lobby_server_address')->where('id', $id)->delete();
            self::resettle(['host' => (string) $row->host, 'port' => (int) $row->port]);
            Players::refreshAddress((string) $row->host, (int) $row->port);

            return true;
        });
    }

    /** Removes a server and its addresses. Its replays keep their addresses and go back to unknown. False when there was no such server. */
    public static function delete(int $id): bool
    {
        $pictures = [];
        $deleted = DB::transaction(function () use ($id, &$pictures) {
            $addresses = DB::table('lobby_server_address')->where('lobby_server_id', $id)->get(['host', 'port']);
            $server = DB::table('lobby_server')->where('id', $id)->lockForUpdate()->first(['icon_path', 'banner_path']);
            if ($server === null) {
                return false;
            }
            $pictures = array_values(array_filter([$server->icon_path, $server->banner_path]));
            DB::table('lobby_server')->where('id', $id)->delete();
            DB::table('lobby_server_address')->where('lobby_server_id', $id)->delete();
            foreach ($addresses as $a) {
                self::resettle(['host' => (string) $a->host, 'port' => (int) $a->port]);
                Players::refreshAddress((string) $a->host, (int) $a->port);
            }

            return true;
        });
        // After the commit, so a delete that is rolled back keeps its pictures.
        if ($deleted) {
            StagedObjects::remove($pictures);
        }

        return $deleted;
    }

    /**
     * Settles again the replays a change to this address can affect: those
     * whose senders named it beside another address, and every conflict.
     * A replay whose senders all named one address keeps it whatever the list says.
     *
     * @param  array{host: string, port: int}  $address
     */
    private static function resettle(array $address): void
    {
        $named = DB::table('replay_sender')->where('lobby_host', $address['host'])->where('lobby_port', $address['port'])->select('game_id');
        $mixed = DB::table('replay_sender')->whereIn('game_id', $named)->whereNotNull('lobby_host')
            ->get(['game_id', 'lobby_host', 'lobby_port'])->groupBy('game_id')
            ->filter(fn ($senders) => $senders->unique(fn ($s) => $s->lobby_host.':'.$s->lobby_port)->count() > 1)
            ->keys();
        $conflicts = DB::table('replay')->where('lobby_conflict', true)->pluck('game_id');
        foreach ($mixed->merge($conflicts)->unique() as $gameId) {
            self::settle((string) $gameId);
        }
    }

    /** @return array<string, int> replays by `host:port` */
    private static function replayCounts(bool $guessed = false): array
    {
        return DB::table('replay')->whereNotNull('lobby_host')->when($guessed, fn ($q) => $q->where('lobby_guessed', true))->groupBy('lobby_host', 'lobby_port')
            ->selectRaw('lobby_host, lobby_port, count(*) as replays')->get()
            ->mapWithKeys(fn ($r) => [$r->lobby_host.':'.$r->lobby_port => (int) $r->replays])->all();
    }

    /** @param array{host: string, port: int} $address */
    private static function taken(array $address): bool
    {
        return DB::table('lobby_server_address')->where('host', $address['host'])->where('port', $address['port'])->lockForUpdate()->exists();
    }

    /** @param array{host: string, port: int} $address */
    private static function takenMessage(array $address): string
    {
        $label = DB::table('lobby_server_address as a')->join('lobby_server as s', 's.id', '=', 'a.lobby_server_id')
            ->where('a.host', $address['host'])->where('a.port', $address['port'])->value('s.label');

        return $address['host'].':'.$address['port'].' already belongs to '.$label.'.';
    }

    public static function badLabel(): string
    {
        return 'Name the server in 1 to '.self::LABEL_MAX.' characters.';
    }

    private static function badAddress(): string
    {
        return 'Give a host name, such as server4.beyondallreason.info, and a port from 1 to 65535.';
    }
}
