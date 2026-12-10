<?php

namespace App\Domain\Games;

use RuntimeException;

/** Thrown out of a {@see Cached} loader whose read failed, so nothing is cached. */
final class NotKept extends RuntimeException {}
