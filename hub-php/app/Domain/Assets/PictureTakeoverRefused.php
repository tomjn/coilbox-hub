<?php

namespace App\Domain\Assets;

use RuntimeException;

/** An account without `can_replace_any_asset` tried to take over another account's picture. */
final class PictureTakeoverRefused extends RuntimeException
{
    public function __construct()
    {
        parent::__construct("replacing another account's picture needs can_replace_any_asset");
    }
}
