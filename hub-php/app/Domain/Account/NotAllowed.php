<?php

namespace App\Domain\Account;

use RuntimeException;

/** The caller may not do this. The message says why, for logs and tests. */
final class NotAllowed extends RuntimeException {}
