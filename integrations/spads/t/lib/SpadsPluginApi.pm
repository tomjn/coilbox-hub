# Stands in for SPADS's plugin API, so the tests can load the plugin.
package SpadsPluginApi;

use strict;
use warnings;
use Exporter 'import';

our @EXPORT = qw(getPluginConf slog forkCall addTimer removeTimer);
our @logged;

sub getPluginConf { return {} }
sub slog { push @logged, [@_] }
sub forkCall { return 1 }
sub addTimer { return 1 }
sub removeTimer { return 1 }

1;
