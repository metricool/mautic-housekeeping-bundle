<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Service;

/**
 * Reads the values the database returns as the types the cleanup works with, and rejects any value that cannot be one.
 */
final class DatabaseValue
{
    /**
     * Reads a whole number, given as an integer or as text of digits with an optional minus sign.
     *
     * @param mixed $value the value the database returned
     *
     * @return int the number
     */
    public static function toInt(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && 1 === preg_match('/\A-?\d+\z/', $value)) {
            return (int) $value;
        }

        throw self::unexpected($value, 'a whole number');
    }

    /**
     * Reads a whole number that may be NULL.
     *
     * @param mixed $value the value the database returned
     *
     * @return int|null the number, or null for NULL
     */
    public static function toNullableInt(mixed $value): ?int
    {
        return null === $value ? null : self::toInt($value);
    }

    /**
     * Reads a condition the database computed, where NULL and a missing row count as false.
     *
     * @param mixed $value the value the database returned
     *
     * @return bool true for 1, false for 0 and NULL
     */
    public static function toFlag(mixed $value): bool
    {
        if (in_array($value, [true, 1, '1'], true)) {
            return true;
        }

        if (in_array($value, [false, 0, '0', null], true)) {
            return false;
        }

        throw self::unexpected($value, '1, 0 or NULL');
    }

    /**
     * Reads a text value.
     *
     * @param mixed $value the value the database returned
     *
     * @return string the text
     */
    public static function toText(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        throw self::unexpected($value, 'text');
    }

    /**
     * Reads a list of whole numbers.
     *
     * @param list<mixed> $values the values the database returned
     *
     * @return ($values is non-empty-list ? non-empty-list<int> : list<int>) the numbers, in the same order
     */
    public static function toIntList(array $values): array
    {
        return array_map(self::toInt(...), $values);
    }

    /**
     * Reads a list of text values.
     *
     * @param list<mixed> $values the values the database returned
     *
     * @return list<string> the texts, in the same order
     */
    public static function toTextList(array $values): array
    {
        return array_map(self::toText(...), $values);
    }

    /**
     * Builds the error for a value that cannot be read as expected. It names the value's type, never the value.
     *
     * @param mixed  $value the value the database returned
     * @param string $kind  what was expected
     *
     * @return \UnexpectedValueException the error to throw
     */
    private static function unexpected(mixed $value, string $kind): \UnexpectedValueException
    {
        return new \UnexpectedValueException('The database returned '.get_debug_type($value).' where '.$kind.' was expected.');
    }
}
