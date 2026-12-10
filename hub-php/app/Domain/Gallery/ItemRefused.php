<?php

namespace App\Domain\Gallery;

use RuntimeException;

/** A check refused an item. The message is the check's Postgres name. */
final class ItemRefused extends RuntimeException {}
