#!/usr/bin/env perl
# Run from integrations/spads: prove -I t/lib -I . t/
use strict;
use warnings;

use Digest::SHA;
use FindBin;
use JSON::PP;
use Test::More;

use CoilboxReplays;

my $fixture = "$FindBin::Bin/../../../hub-php/tests/Fixtures/replays/sf-tumult.sdfz";
my $gameId = '9cf5d76a4468b019403831ac99faf0f7';
my $bytes = do { open(my $fh, '<:raw', $fixture) or die $!; local $/; <$fh> };
my $json = JSON::PP->new->utf8->canonical;
my %conf = (hubUrl => 'https://hub.test/', autohostKey => 'cbah_test');

# Answers requests from a list of handlers in order, and records them.
package FakeHttp {
  sub new { my ($class, @answers) = @_; return bless { answers => [@answers], requests => [] }, $class }
  sub request {
    my ($self, $method, $url, $opts) = @_;
    push @{$self->{requests}}, { method => $method, url => $url, %{$opts // {}} };
    my $answer = shift @{$self->{answers}} or die "unexpected $method $url";
    my ($status, $body) = $answer->($self->{requests}[-1]);
    return { status => $status, success => $status < 300, content => JSON::PP->new->utf8->encode($body) };
  }
  sub get { my ($self, $url, $opts) = @_; return $self->request('GET', $url, $opts) }
  sub post { my ($self, $url, $opts) = @_; return $self->request('POST', $url, $opts) }
}

my $upload = { id => 'u1', mirror => 'jj-darkstars', token => 'tok', upload_url => 'https://mirror.test/upload.php', limits_url => 'https://mirror.test/limits.php' };
my $chunk = int(length($bytes) / 3) + 1;

sub chunkOf {
  my $req = shift;
  my ($data) = $req->{content} =~ /\r\n\r\n(.*)\r\n--CoilboxReplays\d+--\r\n\z/s;
  return $data;
}

is(CoilboxReplays::gameId($fixture), $gameId, 'reads the game id from the header');

subtest 'a new match is started on the hub and sent in chunks' => sub {
  my $received = '';
  my $mirrorChunk = sub {
    my $req = shift;
    is($req->{headers}{'X-Mirror-Offset'}, length $received, 'offset is what the mirror holds');
    $received .= chunkOf($req);
    return length $received == length $bytes ? (201, { complete => JSON::PP::true }) : (200, { received => length $received, complete => JSON::PP::false });
  };
  my $http = FakeHttp->new(
    sub {
      my $req = shift;
      is($req->{url}, 'https://hub.test/api/v1/replays/uploads');
      is($req->{headers}{Authorization}, 'Bearer cbah_test');
      is_deeply($json->decode($req->{content}), { game_id => $gameId, sha256 => Digest::SHA::sha256_hex($bytes), size => length $bytes });
      return (201, { upload => $upload });
    },
    sub { (200, { v => 1, max_chunk_bytes => $chunk }) },
    sub { is($_[0]{headers}{'X-Mirror-Token'}, 'tok'); (200, { received => 0, complete => JSON::PP::false }) },
    $mirrorChunk, $mirrorChunk, $mirrorChunk,
  );
  my $out = CoilboxReplays::uploadReplay(\%conf, $fixture, $http);
  ok($out->{ok}, $out->{message});
  is($received, $bytes, 'the mirror got the whole file');
};

subtest 'the lobby server is sent with the match' => sub {
  my $http = FakeHttp->new(sub {
    is_deeply($json->decode($_[0]{content}), {
      game_id => $gameId, sha256 => Digest::SHA::sha256_hex($bytes), size => length $bytes,
      lobby_host => 'server4.beyondallreason.info', lobby_port => 8200,
    });
    return (200, { replay => { game_id => $gameId, state => 'listed' } });
  });
  ok(CoilboxReplays::uploadReplay({ %conf, lobbyHost => 'server4.beyondallreason.info', lobbyPort => '8200' }, $fixture, $http)->{ok});
};

subtest 'a lobby server without a host or a port number is left out' => sub {
  for my $lobby ([undef, undef], ['', '8200'], ['server4.beyondallreason.info', ''], ['server4.beyondallreason.info', 'x'], ['server4.beyondallreason.info', '0'], ['server4.beyondallreason.info', '65536']) {
    my $http = FakeHttp->new(sub {
      is_deeply([sort keys %{$json->decode($_[0]{content})}], [qw(game_id sha256 size)]);
      return (200, { replay => { game_id => $gameId, state => 'listed' } });
    });
    CoilboxReplays::uploadReplay({ %conf, lobbyHost => $lobby->[0], lobbyPort => $lobby->[1] }, $fixture, $http);
  }
};

subtest 'the lobby server comes from the SPADS settings when the match ends, and a retry keeps it' => sub {
  %SpadsPluginApi::spadsConf = (lobbyHost => 'server5.beyondallreason.info', lobbyPort => '8200');
  @SpadsPluginApi::forked = ();
  my @seen;
  {
    no warnings 'redefine';
    local *CoilboxReplays::uploadReplay = sub { push @seen, $_[0]; return { ok => 1, message => 'stub', gameId => $gameId, retryAt => time } };
    my $plugin = bless({ timers => {} }, 'CoilboxReplays');
    $plugin->onGameEnd({ demoFile => $fixture });
    my ($run, $done) = @{$SpadsPluginApi::forked[0]};
    $done->($run->());
    %SpadsPluginApi::spadsConf = (lobbyHost => 'elsewhere.test', lobbyPort => '9000');
    $SpadsPluginApi::timers[-1][3]->();
    $SpadsPluginApi::forked[1][0]->();
  }
  is($seen[0]{lobbyHost}, 'server5.beyondallreason.info');
  is($seen[0]{lobbyPort}, '8200');
  is($seen[0]{autohostKey}, 'cbah_test', 'the plugin settings are still there');
  is($seen[1]{lobbyHost}, 'server5.beyondallreason.info', 'the retry names the same server');
};

subtest 'an upload resumes from what the mirror holds' => sub {
  my $http = FakeHttp->new(
    sub { (200, { upload => $upload }) },
    sub { (200, { v => 1, max_chunk_bytes => length $bytes }) },
    sub { (200, { received => 0, complete => JSON::PP::false }) },
    sub { (409, { error => 'bad_offset', received => 10 }) },
    sub {
      my $req = shift;
      is($req->{headers}{'X-Mirror-Offset'}, 10);
      is(chunkOf($req), substr($bytes, 10), 'sends the rest');
      return (201, { complete => JSON::PP::true });
    },
  );
  ok(CoilboxReplays::uploadReplay(\%conf, $fixture, $http)->{ok});
};

subtest 'a mirror that already has the whole file counts as sent' => sub {
  my $http = FakeHttp->new(
    sub { (200, { upload => $upload }) },
    sub { (200, { v => 1, max_chunk_bytes => length $bytes }) },
    sub { (200, { received => length $bytes, complete => JSON::PP::true }) },
  );
  my $out = CoilboxReplays::uploadReplay(\%conf, $fixture, $http);
  ok($out->{ok}, $out->{message});
  is(scalar @{$http->{requests}}, 3, 'no chunk is sent');
};

subtest 'a match the hub holds is not sent' => sub {
  my $http = FakeHttp->new(sub { (200, { replay => { game_id => $gameId, state => 'listed' } }) });
  my $out = CoilboxReplays::uploadReplay(\%conf, $fixture, $http);
  ok($out->{ok});
  like($out->{message}, qr/already holds this match \(listed\)/);
  is(scalar @{$http->{requests}}, 1, 'nothing goes to a mirror');
};

subtest 'a match someone else is sending is asked about again later' => sub {
  my $http = FakeHttp->new(sub { (409, { reason => 'uploading', reserved_until => 1794873660 }) });
  my $out = CoilboxReplays::uploadReplay(\%conf, $fixture, $http);
  is($out->{retryAt}, 1794873660);
  is($out->{gameId}, $gameId);
};

subtest 'a refusal from the hub is reported' => sub {
  my $http = FakeHttp->new(sub { (401, { error => 'That autohost key is not valid. Ask a moderator for a new one.' }) });
  my $out = CoilboxReplays::uploadReplay(\%conf, $fixture, $http);
  ok(!$out->{ok});
  like($out->{message}, qr/401: That autohost key is not valid/);
};

subtest 'a file that is not a replay is not sent' => sub {
  my $out = CoilboxReplays::uploadReplay(\%conf, __FILE__, FakeHttp->new());
  ok(!$out->{ok});
  like($out->{message}, qr/not a Spring replay/);
};

done_testing();
