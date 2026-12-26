<?php

namespace App\Domain\Gallery\Workshop;

use stdClass;

/**
 * How much of a lobby's slots one project's Lua has used, so compiling stops
 * once the result cannot fit in all of them together.
 *
 * A charge is never more than the bytes left after `BarPack::minify()`, because
 * a higher one would refuse a project that fits.
 */
final class Room
{
    /** ` = ` after a key, and the comma and space between entries. */
    private const PER_ENTRY = 5;

    /** `[1] = 1, `, the least a list entry takes, because a later change can fill an empty one. */
    private const LEAST_LIST_ENTRY = 9;

    /** `a = {}, `, the least a table inside another takes. */
    private const LEAST_BRANCH = 8;

    private int $left = BarPack::LOBBY_BYTES;

    private int $filled = 0;

    private int $branches = 0;

    /**
     * Charge a value before it is written.
     *
     * @param  int  $level  How many tables it is inside
     */
    public function value(mixed $value, int $level = 0): void
    {
        if ($value === null) {
            $this->take(3);
        } elseif (is_bool($value)) {
            $this->take(4);
        } elseif (is_string($value)) {
            $this->take(strlen($value) + 2);
        } elseif (is_array($value) || $value instanceof stdClass) {
            if ($level >= LuaSyntax::MAX_LEVELS) {
                throw new TooLarge;
            }
            $this->take(2);
            foreach (is_array($value) ? $value : get_object_vars($value) as $key => $item) {
                // A list position is at least `[1]`.
                $this->take((is_array($value) ? 3 : strlen((string) $key)) + self::PER_ENTRY);
                $this->value($item, $level + 1);
            }
        } else {
            $this->take(1);
        }
    }

    /** Charge a table key that is already written as Lua. */
    public function entry(string $key): void
    {
        $this->take(strlen($key) + self::PER_ENTRY);
    }

    /** Charge the brackets of a table whose entries are charged one by one. */
    public function table(): void
    {
        $this->take(2);
    }

    /**
     * Count a table made on the way to a field, as it is made. Like the empty
     * entries, these are charged when they are written.
     */
    public function branch(): void
    {
        if (++$this->branches * self::LEAST_BRANCH > BarPack::LOBBY_BYTES) {
            throw new TooLarge;
        }
    }

    /**
     * Count empty entries before a list is filled up to a position. They are
     * not taken from what is left, because `value()` charges the finished list.
     */
    public function fill(int $entries): void
    {
        $this->filled += max(0, $entries);
        if ($this->filled * self::LEAST_LIST_ENTRY > BarPack::LOBBY_BYTES) {
            throw new TooLarge;
        }
    }

    private function take(int $bytes): void
    {
        $this->left -= $bytes;
        if ($this->left < 0) {
            throw new TooLarge;
        }
    }
}
