<?php

namespace App\Domain\Maps;

use RuntimeException;

/** An account has added as many maps as it may in the last hour. */
final class TooManyMaps extends RuntimeException {}
