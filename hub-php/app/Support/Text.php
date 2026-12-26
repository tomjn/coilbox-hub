<?php

namespace App\Support;

final class Text
{
    /**
     * A browser counts a line break as one character and sends it as `\r\n`.
     * Use this before counting or cutting long text, and keep what was counted.
     */
    public static function unixLines(string $text): string
    {
        return str_replace(["\r\n", "\r"], "\n", $text);
    }
}
