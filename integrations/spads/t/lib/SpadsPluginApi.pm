# Stands in for SPADS's plugin API, so the tests can load the plugin.
package SpadsPluginApi;

use strict;
use warnings;
use Exporter 'import';

our @EXPORT = qw(getPluginConf getSpadsConf slog forkCall addTimer removeTimer);
our @logged;
our %spadsConf;
our @forked;
our @timers;

sub getPluginConf { return { hubUrl => 'https://hub.test', autohostKey => 'cbah_test' } }
sub getSpadsConf { return \%spadsConf }
sub slog { push @logged, [@_] }
sub forkCall { push @forked, [@_]; return 1 }
sub addTimer { push @timers, [@_]; return 1 }
sub removeTimer { return 1 }

1;
