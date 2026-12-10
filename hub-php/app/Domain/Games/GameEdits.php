<?php

namespace App\Domain\Games;

use App\Data\Values;
use App\Domain\Account\Caller;
use App\Domain\Assets\ImageHeader;
use App\Domain\Assets\StagedObjectException;
use App\Domain\Assets\Staging;
use App\Domain\Moderation\Access;
use App\Domain\Moderation\GameDecisions;
use App\Domain\Points\CommunityPoints;
use App\Domain\Profile\Author;
use App\Support\HubCache;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * The writes an owner or a moderator makes from a game's edit page and its
 * unit pages, from `app/games/actions.ts`: the words, the conquest factions,
 * the download sources, the pictures and a unit's snippet, plus asking to own
 * a game. Hiding, featuring and deciding offers are {@see GameDecisions}.
 *
 * Each edit asks {@see Editor::editable()} first, with the visitor's own
 * client, so a refusal says so before any write is tried. The writes go
 * through {@see GameWrites}, which holds who may change what. The art is
 * written only after that check found the game.
 *
 * Every method answers `['ok' => bool, 'message' => string]`, the shape
 * `useActionState` showed beside the form. A null session means signed out.
 */
final class GameEdits
{
    public const EDIT_MESSAGES = [
        'saved' => 'Details saved.',
        'signedOut' => 'You are signed out. Sign in, then save your changes again.',
        'notAllowed' => 'You can no longer change this game. Only its owner or a moderator can save these details.',
        'notSaved' => 'The details could not be saved. Try again in a few minutes.',
        'notSent' => 'The form did not reach the hub. Reload the page and try again.',
    ];

    public const CONQUEST_FACTIONS_MESSAGES = [
        'saved' => 'Factions saved.',
        'signedOut' => 'You are signed out. Sign in, then save your changes again.',
        'notAllowed' => 'You can no longer change this game. Only its owner or a moderator can save its factions.',
        'notSaved' => 'The factions could not be saved. Try again in a few minutes.',
        'notSent' => 'The form did not reach the hub. Reload the page and try again.',
    ];

    public const FACTION_TEXT_MESSAGES = [
        'saved' => 'Faction saved.',
        'signedOut' => 'You are signed out. Sign in, then save your changes again.',
        'notAllowed' => 'You can no longer change this game. Only its owner or a moderator can describe its factions.',
        'notSaved' => 'The faction could not be saved. Try again in a few minutes.',
        'notSent' => 'The form did not reach the hub. Reload the page and try again.',
    ];

    public const DOWNLOADS_MESSAGES = [
        'saved' => 'Downloads saved.',
        'signedOut' => 'You are signed out. Sign in, then save your changes again.',
        'notAllowed' => 'You can no longer change this game. Only its owner or a moderator can save its downloads.',
        'notSaved' => 'The downloads could not be saved. Try again in a few minutes.',
        'notSent' => 'The form did not reach the hub. Reload the page and try again.',
    ];

    public const SNIPPET_MESSAGES = [
        'saved' => 'Snippet saved.',
        'signedOut' => 'You are signed out. Sign in, then save the snippet again.',
        'notAllowed' => 'You can no longer change this game. Only its owner or a moderator can save its snippets.',
        'notSaved' => 'The snippet could not be saved. Try again in a few minutes.',
        'notSent' => 'The form did not reach the hub. Reload the page and try again.',
    ];

    /** The longest faction tagline, the same as a faction's name. */
    public const TAGLINE_MAX = 256;

    /** The longest faction description, the same as a game's. */
    public const FACTION_DESCRIPTION_MAX = 4000;

    /** The most links and conquest factions a game keeps. */
    public const MAX_ROWS = 12;

    /**
     * A faction's tagline and Markdown description. The tagline is one line,
     * so line breaks in it become spaces. Blank clears either field.
     *
     * @return array{ok: bool, message: string}
     */
    public static function editFactionText(?Caller $session, ?string $userId, string $shortname, string $key, string $tagline, string $description): array
    {
        $messages = self::FACTION_TEXT_MESSAGES;
        if ($shortname === '' || $key === '') {
            return self::no($messages['notSent']);
        }
        if ($session === null || $userId === null) {
            return self::no($messages['signedOut']);
        }
        $game = Editor::editable($session, $userId, $shortname);
        if ($game === null) {
            return self::no($messages['notAllowed']);
        }
        $tagline = trim((string) preg_replace('/\s+/u', ' ', $tagline));
        $description = trim((string) preg_replace('/\r\n?/', "\n", $description));
        $values = [
            'tagline' => self::orNull(mb_substr($tagline, 0, self::TAGLINE_MAX)),
            'description' => self::orNull(trim(mb_substr($description, 0, self::FACTION_DESCRIPTION_MAX))),
        ];
        $held = self::heldRow(fn () => DB::table('game_faction')->where('game_id', $game['id'])->where('key', $key)->first(['tagline', 'description']));
        try {
            $rows = GameWrites::update('game_faction', $game, $userId, ['key' => $key], $values);
        } catch (QueryException $e) {
            Log::error("editFactionText: {$shortname} {$key} was not updated", ['error' => $e->getMessage()]);

            return self::no($messages['notSaved']);
        }
        // No row: the faction is gone, or the visitor may no longer change the game.
        if ($rows === 0) {
            return self::no($messages['notAllowed']);
        }
        if ($held !== null) {
            foreach ($values as $field => $value) {
                self::awardFirstText($userId, CommunityPoints::firstTextSubject($game['id'], $key, $field), $held[$field] ?? null, $value);
            }
        }
        HubCache::invalidate([HubCache::GAMES]);

        return ['ok' => true, 'message' => $messages['saved']];
    }

    /**
     * The text held before an edit. A failed or empty read gives null, which
     * skips the award, because points must never fail the save they follow.
     *
     * @param  callable(): ?object  $read
     * @return ?array<string, mixed>
     */
    private static function heldRow(callable $read): ?array
    {
        try {
            $row = $read();

            return $row === null ? null : (array) $row;
        } catch (QueryException $e) {
            report($e);

            return null;
        }
    }

    /** Pays the first text in a field, when it was empty before and is not now. */
    private static function awardFirstText(string $userId, string $subject, ?string $held, ?string $new): void
    {
        if (trim((string) $held) === '' && trim((string) $new) !== '') {
            CommunityPoints::award($userId, CommunityPoints::FIRST_TEXT, $subject);
        }
    }

    /** What the game page says after an ask to own the game, keyed by {@see requestOwnership()}'s answer. */
    public const OWNERSHIP_MESSAGES = [
        'sent' => 'Request sent. A moderator will look at it.',
        'already' => 'You have already asked to own this game. A moderator will look at it.',
        'notSaved' => 'The request could not be sent. Try again in a few minutes.',
        'notSent' => 'The form did not reach the hub. Reload the page and try again.',
    ];

    /** The longest note on an ask to own a game. */
    public const OWNERSHIP_NOTE_MAX = 2000;

    /**
     * Ask to own a game, for the visitor themselves. A second open ask from
     * the same account comes back as `already`. Answers which of
     * {@see OWNERSHIP_MESSAGES} to show.
     */
    public static function requestOwnership(Caller $session, string $userId, string $shortname, string $note): string
    {
        $note = mb_substr(trim($note), 0, self::OWNERSHIP_NOTE_MAX);
        try {
            // Somebody may ask to own only a game they can see.
            $gameId = (new Viewer($userId, Access::isModerator($session)))->games(DB::table('game as g'))
                ->where('g.shortname', $shortname)->value('g.id');
        } catch (QueryException) {
            return 'notSaved';
        }
        if ($gameId === null) {
            return 'notSent';
        }
        try {
            // The name moderators see beside the ask, as it stood when asked.
            $name = Author::currentName($userId);
        } catch (QueryException) {
            return 'notSaved';
        }
        if (trim($name) === '') {
            return 'notSaved';
        }
        try {
            $sent = DB::transaction(function () use ($gameId, $userId, $name, $note) {
                $open = DB::table('game_ownership_request')->where('game_id', $gameId)->where('requested_by', $userId)
                    ->where('state', 'open')->lockForUpdate()->exists();
                if ($open) {
                    return false;
                }
                DB::table('game_ownership_request')->insert([
                    'game_id' => $gameId,
                    'requested_by' => $userId,
                    'requested_by_name' => mb_substr($name, 0, 256),
                    'note' => $note !== '' ? $note : null,
                    'state' => 'open',
                    'created_at' => Values::now(),
                ]);

                return true;
            });
        } catch (QueryException) {
            return 'notSaved';
        }

        return $sent ? 'sent' : 'already';
    }

    /**
     * Whether this visitor has an open ask to own the game, so its page can
     * say so in place of offering the form again. A failed read says no, and
     * a second ask is then answered as `already`.
     */
    public static function askedToOwn(string $userId, string $gameId): bool
    {
        try {
            return DB::table('game_ownership_request')
                ->where('game_id', $gameId)->where('requested_by', $userId)->where('state', 'open')->exists();
        } catch (QueryException) {
            return false;
        }
    }

    /**
     * The words form: display name, description and links.
     *
     * @param  list<mixed>  $labels
     * @param  list<mixed>  $urls
     * @return array{ok: bool, message: string}
     */
    public static function editGameDetails(?Caller $session, ?string $userId, string $shortname, string $displayName, string $description, array $labels, array $urls): array
    {
        $messages = self::EDIT_MESSAGES;

        return self::updateGame($messages, $session, $userId, $shortname, [
            'display_name' => self::orNull(mb_substr(trim($displayName), 0, 256)),
            'description' => self::orNull(mb_substr(trim($description), 0, 4000)),
            'links' => self::linksFromForm($labels, $urls),
        ], 'editGameDetails');
    }

    /** @return array{ok: bool, message: string} */
    public static function editConquestFactions(?Caller $session, ?string $userId, string $shortname, string $factions): array
    {
        return self::updateGame(self::CONQUEST_FACTIONS_MESSAGES, $session, $userId, $shortname, [
            'conquest_factions' => self::conquestFactionsFromForm($factions),
        ], 'editConquestFactions');
    }

    /**
     * The ordered download sources, replaced whole on every save, in one
     * transaction.
     *
     * @return array{ok: bool, message: string}
     */
    public static function editDownloadSources(?Caller $session, ?string $userId, string $shortname, string $payload): array
    {
        $messages = self::DOWNLOADS_MESSAGES;
        if ($shortname === '') {
            return self::no($messages['notSent']);
        }
        if ($session === null || $userId === null) {
            return self::no($messages['signedOut']);
        }
        // Refused before the write, so a mistyped tag says which source and why.
        $parsed = Download::parseDownloads($payload);
        if (! $parsed['ok']) {
            return self::no($parsed['message']);
        }
        // Asked first, because a stranger's delete and an emptied list both
        // touch no row, and only this tells them apart.
        $game = Editor::editable($session, $userId, $shortname);
        if ($game === null) {
            return self::no($messages['notAllowed']);
        }
        try {
            $saved = GameWrites::replaceDownloadSources($game, $userId, $parsed['downloads']);
        } catch (QueryException $e) {
            Log::error("editDownloadSources: {$shortname} was not saved", ['error' => $e->getMessage()]);

            return self::no($messages['notSaved']);
        }
        if (! $saved) {
            return self::no($messages['notAllowed']);
        }

        HubCache::invalidate([HubCache::GAMES]);

        return ['ok' => true, 'message' => $messages['saved']];
    }

    /**
     * A unit's author snippet. The unit's page at every release shows it, so
     * the unit's own tag goes too.
     *
     * @return array{ok: bool, message: string}
     */
    public static function setSnippet(?Caller $session, ?string $userId, string $shortname, string $unitName, string $snippet): array
    {
        $messages = self::SNIPPET_MESSAGES;
        if ($shortname === '' || $unitName === '') {
            return self::no($messages['notSent']);
        }
        if ($session === null || $userId === null) {
            return self::no($messages['signedOut']);
        }
        $game = Editor::editable($session, $userId, $shortname);
        if ($game === null) {
            return self::no($messages['notAllowed']);
        }
        $snippet = mb_substr(trim($snippet), 0, 2000);
        try {
            $rows = GameWrites::update('game_unit', $game, $userId, ['unit_name' => $unitName], ['snippet' => self::orNull($snippet)]);
        } catch (QueryException $e) {
            Log::error("setSnippet: {$shortname}/{$unitName} was not updated", ['error' => $e->getMessage()]);

            return self::no($messages['notSaved']);
        }
        if ($rows === 0) {
            return self::no($messages['notAllowed']);
        }
        HubCache::invalidate([HubCache::unit($shortname, $unitName)]);

        return ['ok' => true, 'message' => $messages['saved']];
    }

    /**
     * A logo, banner or card from the edit page. The art columns are not ones
     * {@see GameWrites::update()} lets an owner set, so the picture is stored
     * and the row written only after the visitor's own client finds the game
     * editable.
     *
     * @return array{ok: bool, message: string}
     */
    public static function uploadGameImage(?Caller $session, ?string $userId, string $shortname, string $kind, mixed $file, string $note = ''): array
    {
        $messages = ImageUpload::UPLOAD_MESSAGES;
        if ($shortname === '' || ! in_array($kind, GameArt::KINDS, true)) {
            return self::no($messages['notSent']);
        }
        $refusal = ImageUpload::refuseImageFile($file);
        if ($refusal !== null) {
            return $refusal;
        }
        if ($session === null || $userId === null) {
            return self::no($messages['signedOut']);
        }
        $owned = Editor::editableGame($session, $userId, $shortname);
        if ($owned === null) {
            return self::no($messages['notAllowed']);
        }

        $bytes = (string) file_get_contents($file->getRealPath());
        $header = ImageHeader::read(substr($bytes, 0, ImageHeader::BYTES));
        if ($header === null) {
            return self::no($messages['wrongType']);
        }
        $path = 'games/'.$shortname.'/'.$kind.'.'.($header['mime'] === 'image/png' ? 'png' : 'webp');

        $admin = Caller::server();
        try {
            Staging::putGameImage($admin, $path, $bytes, $header['mime']);
        } catch (StagedObjectException|ConnectionException $e) {
            Log::error("uploadGameImage: the bucket refused {$path}", ['error' => $e->getMessage()]);

            return self::no($messages['notSaved']);
        }
        // The hash is over the bytes, so a re-upload of the same picture is
        // visible as no change and a cache can key on it.
        try {
            GameWrites::setArt($owned['id'], $kind, $path, hash('sha256', $bytes));
        } catch (RuntimeException $e) {
            Log::error("uploadGameImage: stored {$path} but the game row was not updated", ['error' => $e->getMessage()]);

            return self::no($messages['notSaved']);
        }
        HubCache::invalidate([HubCache::GAMES]);
        $note = ImageUpload::note($note);

        return ['ok' => true, 'message' => trim($note.' '.ImageUpload::LABELS[$kind].' uploaded.')];
    }

    /**
     * Take a picture off again. Only the row is written. Once it names no
     * path nothing links the staged copy, and the daily sweep deletes it from
     * the bucket. Deleting it here would mean reserving it from a web request,
     * and a request that died holding the reservation would refuse the next
     * upload to that path until the sweep ran.
     *
     * @return array{ok: bool, message: string}
     */
    public static function removeGameImage(?Caller $session, ?string $userId, string $shortname, string $kind): array
    {
        $messages = ImageUpload::REMOVE_MESSAGES;
        if ($shortname === '' || ! in_array($kind, GameArt::KINDS, true)) {
            return self::no($messages['notSent']);
        }
        if ($session === null || $userId === null) {
            return self::no($messages['signedOut']);
        }
        $owned = Editor::editableGame($session, $userId, $shortname);
        if ($owned === null) {
            return self::no($messages['notAllowed']);
        }
        try {
            GameWrites::setArt($owned['id'], $kind, null);
        } catch (RuntimeException $e) {
            Log::error("removeGameImage: the game row for {$shortname} would not clear its {$kind}", ['error' => $e->getMessage()]);

            return self::no($messages['notSaved']);
        }
        HubCache::invalidate([HubCache::GAMES]);

        return ['ok' => true, 'message' => ImageUpload::LABELS[$kind].' removed.'];
    }

    /**
     * The labelled links, from parallel `label[]` and `url[]` fields paired by
     * position. A pair with either half blank is dropped, because a link that
     * renders as an empty anchor is worse than no link.
     *
     * @param  list<mixed>  $labels
     * @param  list<mixed>  $urls
     * @return list<array{label: string, url: string}>
     */
    public static function linksFromForm(array $labels, array $urls): array
    {
        $links = [];
        foreach (array_values($labels) as $index => $label) {
            $label = trim(is_string($label) ? $label : '');
            $url = trim(is_string($urls[$index] ?? null) ? $urls[$index] : '');
            if ($label === '' || $url === '') {
                continue;
            }
            $links[] = ['label' => $label, 'url' => $url];
        }

        return array_slice($links, 0, self::MAX_ROWS);
    }

    /**
     * The factions, posted as one JSON array because the list is reordered in
     * the browser before it is sent. Anything that does not parse is treated
     * as nothing, the way a malformed stored row is.
     *
     * @return list<array{name: string, color?: string, side?: string}>
     */
    public static function conquestFactionsFromForm(string $payload): array
    {
        $parsed = json_decode($payload === '' ? '[]' : $payload, true);

        return array_slice(Catalog::parseConquestFactions(json_last_error() === JSON_ERROR_NONE ? $parsed : []), 0, self::MAX_ROWS);
    }

    /**
     * An update of columns an owner may change, through {@see GameWrites}. An
     * update over no row is a refusal too.
     *
     * @param  array<string, string>  $messages
     * @param  array<string, mixed>  $values
     * @return array{ok: bool, message: string}
     */
    private static function updateGame(array $messages, ?Caller $session, ?string $userId, string $shortname, array $values, string $action): array
    {
        if ($shortname === '') {
            return self::no($messages['notSent']);
        }
        if ($session === null || $userId === null) {
            return self::no($messages['signedOut']);
        }
        $game = Editor::editable($session, $userId, $shortname);
        if ($game === null) {
            return self::no($messages['notAllowed']);
        }
        // Only the words form carries a description, and only it can earn first text points.
        $held = array_key_exists('description', $values)
            ? self::heldRow(fn () => DB::table('game')->where('id', $game['id'])->first(['description']))
            : null;
        try {
            $rows = GameWrites::update('game', $game, $userId, [], $values);
        } catch (QueryException $e) {
            Log::error("{$action}: {$shortname} was not updated", ['error' => $e->getMessage()]);

            return self::no($messages['notSaved']);
        }
        if ($rows === 0) {
            return self::no($messages['notAllowed']);
        }
        if ($held !== null) {
            self::awardFirstText($userId, CommunityPoints::firstTextSubject($game['id'], null, 'description'), $held['description'] ?? null, $values['description']);
        }
        HubCache::invalidate([HubCache::GAMES]);

        return ['ok' => true, 'message' => $messages['saved']];
    }

    private static function orNull(string $value): ?string
    {
        return $value === '' ? null : $value;
    }

    /** @return array{ok: false, message: string} */
    private static function no(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }
}
