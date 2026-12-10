<?php

namespace App\Domain\Moderation;

use RuntimeException;

/** A check refused a report, or the thing it names is gone. The message is the check's Postgres name. */
final class ReportRefused extends RuntimeException {}
