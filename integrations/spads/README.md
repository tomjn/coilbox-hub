# Coilbox replays for SPADS

This SPADS plugin sends the replay of every match your autohost finishes to the Coilbox hub at `https://hub.coilbox.org`. The match then appears in the hub's replay list, with its players, economy and build orders, without anybody sending it from Coilbox. For a release the hub has no full unit list for, such as Splinter Faction 0.1.93, the build orders show unit numbers rather than unit names.

The hub only lists finished matches. A match that stops before the game over is refused after it is sent, and that does no harm.

## What you need

- SPADS 0.12.29 or later.
- Perl's `IO::Socket::SSL` module, for HTTPS. Check with `perl -MIO::Socket::SSL -e1`, which prints nothing when it is there. On Debian and Ubuntu, install it with `apt install libio-socket-ssl-perl`. Everything else the plugin uses comes with Perl.
- An autohost key from a hub moderator. The moderator gives an account the replay seeding grant on `/moderation/replay-seeders`, then makes a key for your autohost there. Keys start `cbah_`. Treat a key like a password. If it leaks, ask for it to be revoked.

## Installing

1. Copy `CoilboxReplays.pm` into the SPADS plugins folder, set by `pluginsDir` in `spads.conf`.
2. Create `CoilboxReplays.conf` in the SPADS `etc` folder, with your key:

   ```
   hubUrl:https://hub.coilbox.org
   autohostKey:cbah_your_key_here
   ```

3. Add `CoilboxReplays` to `autoLoadPlugins` in `spads.conf`, so it loads when SPADS starts. To load it now without a restart, send `!plugin CoilboxReplays load` to the autohost.

The SPADS log says `Plugin loaded` and the hub address when it is working. After each match it logs what happened to the replay, such as `sent to jj-darkstars` or `the hub already holds this match`.

## How it works

When a match ends, SPADS gives the plugin the replay file. The plugin reads the game id from the file, asks the hub for an upload, and sends the file to the mirror the hub picks, in chunks. With the upload it sends the lobby server your autohost is connected to, the `lobbyHost` and `lobbyPort` from `spads.conf`, because the hub tells players apart by lobby server and account number and the replay does not say which server it came from. There is nothing to set for this. This runs in a separate process, so the autohost carries on while it sends. The hub checks the file, works out the match summary from it and lists it.

If somebody else is already sending the same match, the plugin asks the hub again once their upload's time runs out. Any other failure, such as the hub being unreachable, is logged and that replay is not sent. A restart of SPADS also forgets a replay that was waiting to be asked about again.

## Testing the plugin

From this folder, `prove -I t/lib -I . t/` runs the tests. They use a stand in for SPADS's plugin API in `t/lib` and a fake hub and mirror, so they need no network.

The hub's side is described in `hub-php/docs/replay-uploads.md`.
