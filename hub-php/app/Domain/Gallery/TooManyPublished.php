<?php

namespace App\Domain\Gallery;

use RuntimeException;

/** The account has published {@see ItemWrites::PUBLISH_PER_HOUR} items in the last hour. */
final class TooManyPublished extends RuntimeException {}
