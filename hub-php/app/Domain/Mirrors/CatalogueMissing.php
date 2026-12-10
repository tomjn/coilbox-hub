<?php

namespace App\Domain\Mirrors;

use RuntimeException;

/** The `catalogue_state` row is missing, so no catalogue can be built. A migration adds it. */
final class CatalogueMissing extends RuntimeException {}
