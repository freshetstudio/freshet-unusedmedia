<?php

declare(strict_types=1);

namespace FreshetUnusedMedia\Admin;

defined('ABSPATH') || exit;

/**
 * One CSV cell, made safe to open in a spreadsheet.
 *
 * A spreadsheet reads a cell that starts with `=`, `+`, `-` or `@` as a
 * formula, and a leading TAB or carriage return is how that check is slipped
 * past. Titles and filenames come from whoever uploaded the file, so such a
 * cell gets a leading apostrophe: the application shows the text and runs
 * nothing. Every CSV the plugin writes passes its cells through here.
 */
final class CsvCell
{
    public static function safe(string $value): string
    {
        return $value !== '' && strpbrk($value[0], "=+-@\t\r") !== false ? "'" . $value : $value;
    }

    /**
     * @param array<int, string> $row
     * @return array<int, string>
     */
    public static function row(array $row): array
    {
        return array_map([self::class, 'safe'], $row);
    }
}
