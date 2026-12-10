<?php

namespace App\Domain\Assets;

use RuntimeException;

/** A picture decision or list asked for by somebody who may not moderate. */
final class ModeratorRequired extends RuntimeException {}
