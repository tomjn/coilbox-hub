<?php

namespace App\Domain\Assets;

use RuntimeException;

/** {@see StagedObjects} could not store a file, or refused its path. */
class StagedObjectException extends RuntimeException {}
