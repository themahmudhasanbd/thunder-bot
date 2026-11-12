<?php

namespace App\Support;

/**
 * CSV formula-injection defense (OWASP "CSV Injection").
 *
 * Spreadsheet apps interpret cells starting with = + - @ (and tab / CR)
 * as formulas. Attacker-controlled fields — customer names, phones,
 * addresses, product names, coupon codes — flow into the order and catalog
 * CSV exports, so every cell must pass through ::cell() before fputcsv().
 *
 * Defense: prefix a single quote (') when the first meaningful character
 * is a formula trigger. Excel/Sheets treat the cell as plain text; the
 * quote is a text-marker and is not displayed as cell content.
 */
class CsvSanitizer
{
    /**
     * Neutralize formula prefixes. Non-strings pass through untouched so
     * numbers keep their type for fputcsv().
     */
    public static function cell(mixed $value): mixed
    {
        if (!is_string($value) || $value === '') {
            return $value;
        }

        // Leading spaces/tabs don't stop every parser from seeing the
        // trigger, so probe the first non-whitespace character as well.
        $probe = ltrim($value, " \t");
        $first = $probe[0] ?? '';

        if (str_contains('=+-@', $first)
            || str_starts_with($value, "\t")
            || str_starts_with($value, "\r")) {
            return "'".$value;
        }

        return $value;
    }

    /** Sanitize every value of a CSV row. */
    public static function row(array $row): array
    {
        return array_map([self::class, 'cell'], $row);
    }
}
