# Sends the replay of each finished match this SPADS autohost hosts to the
# Coilbox hub. See README.md beside this file.
package CoilboxReplays;

use strict;
use warnings;

use Digest::SHA;
use HTTP::Tiny;
use IO::Uncompress::Gunzip qw($GunzipError);
use JSON::PP;

use SpadsPluginApi;

my $pluginVersion = '0.2.0';
# forkCall and addTimer arrived in plugin API 0.21. SPADS 0.12.29, the first
# with Python plugins, is known to be later than that.
my $requiredSpadsVersion = '0.12.29';

my %globalPluginParams = (
  hubUrl => ['notNull'],
  autohostKey => ['notNull'],
);

sub getVersion { return $pluginVersion }
sub getRequiredSpadsVersion { return $requiredSpadsVersion }
sub getParams { return [\%globalPluginParams, {}] }

sub new {
  my $class = shift;
  my $self = { timers => {} };
  bless($self, $class);
  my $conf = getPluginConf();
  if ($conf->{autohostKey} !~ /^cbah_/) {
    slog('autohostKey must be the key a hub moderator gave you, starting cbah_', 1);
    return undef;
  }
  slog("Plugin loaded (version $pluginVersion), sending replays to $conf->{hubUrl}", 3);
  return $self;
}

sub onUnload {
  my $self = shift;
  removeTimer($_) for keys %{$self->{timers}};
  slog('Plugin unloaded', 3);
}

sub onGameEnd {
  my ($self, $endGameData) = @_;
  my $file = $endGameData->{demoFile};
  if (!defined $file || $file eq 'UNKNOWN' || !-f $file) {
    slog('No replay file for the match that just ended, nothing to send', 2);
    return;
  }
  # The hub tells players apart by lobby server, and only the sender knows which one hosted the match.
  # Read now, so a retry later still names the server the match was played on.
  my $spads = getSpadsConf();
  $self->sendReplay($file, { lobbyHost => $spads->{lobbyHost}, lobbyPort => $spads->{lobbyPort} });
}

# Runs the upload in a forked process, so the autohost carries on meanwhile.
sub sendReplay {
  my ($self, $file, $lobby) = @_;
  my %conf = (%{getPluginConf()}, %$lobby);
  my $result = forkCall(
    sub { return uploadReplay(\%conf, $file) },
    sub { $self->finished($file, $lobby, @_) },
  );
  slog("Could not start sending $file", 2) unless $result;
}

sub finished {
  my ($self, $file, $lobby, $outcome) = @_;
  if (ref $outcome ne 'HASH') {
    slog("Sending $file stopped without an answer", 2);
    return;
  }
  slog("$file: $outcome->{message}", $outcome->{ok} ? 3 : 2);
  # Someone else is sending this match. Ask again once their reservation ends.
  if (defined $outcome->{retryAt}) {
    my $name = 'CoilboxReplays:' . $outcome->{gameId};
    my $delay = $outcome->{retryAt} - time;
    $delay = 1 if $delay < 1;
    removeTimer($name) if $self->{timers}{$name};
    $self->{timers}{$name} = 1;
    addTimer($name, $delay, 0, sub {
      delete $self->{timers}{$name};
      $self->sendReplay($file, $lobby);
    });
    slog("$file: asking the hub again in $delay seconds", 3);
  }
}

# The whole upload, as docs/replay-uploads.md in the hub says. Returns
# { ok, message, gameId, retryAt }. Plain Perl, so it can be tested outside SPADS.
sub uploadReplay {
  my ($conf, $file, $http) = @_;
  $http //= HTTP::Tiny->new(agent => "CoilboxReplays/$pluginVersion", timeout => 60);
  my $json = JSON::PP->new->utf8->canonical;

  open(my $fh, '<:raw', $file) or return failed("cannot read the file: $!");
  my $bytes = do { local $/; <$fh> };
  close($fh);
  my $gameId = gameId($file);
  return failed('it is not a Spring replay with a game id') unless defined $gameId;

  my $hub = $conf->{hubUrl};
  $hub =~ s{/+$}{};
  my %request = (game_id => $gameId, sha256 => Digest::SHA::sha256_hex($bytes), size => length $bytes);
  # The hub takes both or neither.
  my $port = $conf->{lobbyPort} // '';
  if (($conf->{lobbyHost} // '') ne '' && $port =~ /^\d{1,5}$/ && $port >= 1 && $port <= 65535) {
    @request{qw(lobby_host lobby_port)} = ($conf->{lobbyHost}, $conf->{lobbyPort} + 0);
  }
  my $start = $http->post("$hub/api/v1/replays/uploads", {
    headers => {
      'Authorization' => "Bearer $conf->{autohostKey}",
      'Content-Type' => 'application/json',
      'Accept' => 'application/json',
    },
    content => $json->encode(\%request),
  });
  my $body = decoded($json, $start->{content});
  my $status = $start->{status};

  if ($status == 409 && ($body->{reason} // '') eq 'uploading' && defined $body->{reserved_until}) {
    return { ok => 1, gameId => $gameId, retryAt => $body->{reserved_until}, message => 'someone else is sending this match' };
  }
  if ($status == 200 && $body->{replay}) {
    return { ok => 1, gameId => $gameId, message => "the hub already holds this match ($body->{replay}{state})" };
  }
  if (!(($status == 200 || $status == 201) && $body->{upload})) {
    my $why = $body->{error} // $start->{reason} // 'no answer';
    return failed("the hub answered $status: $why", $gameId);
  }

  my $upload = $body->{upload};
  my $sent = sendToMirror($http, $json, $upload, \$bytes);
  return failed($sent, $gameId) unless $sent eq '';

  return { ok => 1, gameId => $gameId, message => "sent to $upload->{mirror}. The hub lists it once its check passes" };
}

# Sends the file to the mirror in chunks from what it already holds. Returns
# '' when the mirror has the whole file, or why it does not.
sub sendToMirror {
  my ($http, $json, $upload, $bytes) = @_;
  my $size = length $$bytes;

  my $limits = $http->get($upload->{limits_url});
  my $max = decoded($json, $limits->{content})->{max_chunk_bytes};
  return "the mirror's limits.php answered $limits->{status}" unless $limits->{success} && defined $max && $max > 0;

  my $asked = $http->get($upload->{upload_url}, { headers => { 'X-Mirror-Token' => $upload->{token} } });
  my $held = decoded($json, $asked->{content});
  return '' if $held->{complete};
  my $offset = $held->{received} // 0;

  my $boundary = 'CoilboxReplays' . join('', map { int(rand(10)) } 1 .. 24);
  # Each step either moves the offset on or ends the upload.
  while (1) {
    # A mirror holding every byte but not finished was cut short. Any chunk makes it finish.
    my $chunk = $offset >= $size ? substr($$bytes, $size - 1, 1) : substr($$bytes, $offset, $max);
    my $res = $http->post($upload->{upload_url}, {
      headers => {
        'X-Mirror-Token' => $upload->{token},
        'X-Mirror-Offset' => $offset >= $size ? $size : $offset,
        'Content-Type' => "multipart/form-data; boundary=$boundary",
      },
      content => "--$boundary\r\n"
        . "Content-Disposition: form-data; name=\"chunk\"; filename=\"chunk\"\r\n"
        . "Content-Type: application/octet-stream\r\n\r\n"
        . $chunk . "\r\n--$boundary--\r\n",
    });
    my $answer = decoded($json, $res->{content});
    return '' if $res->{status} == 201 || ($answer->{error} // '') eq 'used';
    if ($res->{status} == 409 && ($answer->{error} // '') eq 'bad_offset' && defined $answer->{received}) {
      return 'the mirror keeps asking for the same bytes' if $answer->{received} == $offset;
      $offset = $answer->{received};
      next;
    }
    return "the mirror answered $res->{status}: " . ($answer->{error} // 'no answer') unless $res->{status} == 200;
    return 'the mirror did not take the chunk' unless ($answer->{received} // 0) > $offset;
    $offset = $answer->{received};
  }
}

# The 16 byte game id in the replay's header, as 32 lower case hex characters.
sub gameId {
  my $file = shift;
  my $z = IO::Uncompress::Gunzip->new($file) or return undef;
  my $header = '';
  while (length $header < 296) {
    my $n = $z->read(my $part, 296 - length $header);
    last unless $n;
    $header .= $part;
  }
  $z->close();
  return undef unless length $header == 296 && substr($header, 0, 16) eq "spring demofile\0";
  return unpack('H32', substr($header, 280, 16));
}

sub decoded {
  my ($json, $content) = @_;
  my $value = eval { $json->decode($content // '') };
  return ref $value eq 'HASH' ? $value : {};
}

sub failed {
  my ($why, $gameId) = @_;
  return { ok => 0, gameId => $gameId, message => "not sent: $why" };
}

1;
