<?php

namespace App\Domain\Games;

use RuntimeException;

/** A row of a game facts submission the tables refuse, with Postgres's words for why. */
final class Refused extends RuntimeException {}
