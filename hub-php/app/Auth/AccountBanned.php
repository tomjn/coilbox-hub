<?php

namespace App\Auth;

use RuntimeException;

/** The account is banned or deleted, so it may not sign in. */
final class AccountBanned extends RuntimeException {}
