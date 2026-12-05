<?php

namespace App\Data;

use App\Data\DataException;

/**
 * A refusal from the local store, carrying the PostgREST or Postgres code
 * Supabase would have sent, so callers that branch on `errorCode` keep working.
 */
class LocalException extends DataException {}
