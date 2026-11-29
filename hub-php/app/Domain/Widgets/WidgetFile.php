<?php

namespace App\Domain\Widgets;

/**
 * What the hub reads from a widget file without running its Lua (#711).
 */
final class WidgetFile
{
    /** The `GetInfo` fields the form fills in, by the column they go in. */
    private const FIELDS = ['title' => 'name', 'description' => 'desc', 'author' => 'author', 'licence' => 'license'];

    /**
     * The address in the file's first `@updateURL` line, whatever its scheme.
     * The address of a {@see WidgetAddress::page()} comes back as that spells
     * it. The line is `--`, optional spaces, `@updateURL`, at least one space, one
     * address, then nothing but spaces. This is Coilbox's `update_url()` in
     * `crates/coilbox-springlua/src/widget.rs`, except that Coilbox also
     * refuses an address that is not `https`. Keep the two the same.
     */
    public static function updateUrl(string $source): ?string
    {
        if (str_starts_with($source, "\u{FEFF}")) {
            $source = substr($source, 3);
        }
        $lines = explode("\n", $source);
        $last = count($lines) - 1;
        foreach ($lines as $i => $line) {
            // Rust's lines() drops a \r only when a \n follows it.
            if ($i < $last && str_ends_with($line, "\r")) {
                $line = substr($line, 0, -1);
            }
            if (preg_match('/^-- *@updateURL (.*)$/sD', $line, $m) !== 1) {
                continue;
            }
            $address = trim($m[1], ' ');
            // Any Unicode white space, as Rust's char::is_whitespace.
            if ($address !== '' && preg_match('/[\s\p{Zs}\x{85}\x{2028}\x{2029}]/u', $address) === 0) {
                return WidgetAddress::page($address)['address'] ?? $address;
            }
        }

        return null;
    }

    public static function isHttps(string $address): bool
    {
        return str_starts_with($address, 'https://') && strlen($address) > strlen('https://');
    }

    /** UTF-8 text, so no NUL bytes and no invalid sequences. */
    public static function isText(string $source): bool
    {
        return mb_check_encoding($source, 'UTF-8') && ! str_contains($source, "\0");
    }

    /**
     * An HTML or XML page, by its first character. No Lua file starts with `<`.
     * The content type is not read, because some hosts send Lua as HTML.
     */
    public static function isWebPage(string $source): bool
    {
        if (str_starts_with($source, "\u{FEFF}")) {
            $source = substr($source, 3);
        }

        return str_starts_with(ltrim($source), '<');
    }

    /** Where the file defines `GetInfo`, as `function widget:GetInfo(`, `function GetInfo(` or `GetInfo = function(`. */
    public static function getInfoAt(string $source): ?int
    {
        $found = preg_match('/\bfunction\s+(?:[A-Za-z_]\w*\s*[.:]\s*)?GetInfo\s*\(|\bGetInfo\s*=\s*function\s*\(/', $source, $m, PREG_OFFSET_CAPTURE);

        return $found === 1 ? $m[0][1] : null;
    }

    /**
     * The title, description, author and licence written as plain strings in
     * `GetInfo`, such as `name = "Unit stats"`. A field built any other way is
     * left out, for the person to type.
     *
     * @return array{title: ?string, description: ?string, author: ?string, licence: ?string}
     */
    public static function details(string $source): array
    {
        $details = array_fill_keys(array_keys(self::FIELDS), null);
        $at = self::getInfoAt($source);
        if ($at === null) {
            return $details;
        }
        // From GetInfo to the first `end` at the start of a line, which closes it in the usual layout.
        $region = substr($source, $at);
        if (preg_match('/^end\b/m', $region, $m, PREG_OFFSET_CAPTURE) === 1) {
            $region = substr($region, 0, $m[0][1]);
        }
        foreach (self::FIELDS as $column => $key) {
            $string = '"((?:[^"\\\\\n]|\\\\.)*)"|\'((?:[^\'\\\\\n]|\\\\.)*)\'|\[(=*)\[(.*?)\]\3\]';
            if (preg_match('/(?<![\w.])'.$key.'\s*=\s*(?:'.$string.')/s', $region, $m) !== 1) {
                continue;
            }
            $value = isset($m[4]) ? $m[4] : (($m[2] ?? '') !== '' ? $m[2] : $m[1]);
            if (! isset($m[4])) {
                $value = strtr($value, ['\\n' => "\n", '\\t' => "\t", '\\"' => '"', "\\'" => "'", '\\\\' => '\\']);
            }
            $value = trim($value);
            $details[$column] = $value === '' ? null : $value;
        }

        return $details;
    }
}
