<?php

declare(strict_types=1);

namespace JsonDiffPatch;

/**
 * Helpers that reproduce the JavaScript behaviour jsondiffpatch relies on.
 *
 * JSON objects are `stdClass` objects (what `json_decode($json)` returns); associative
 * arrays are accepted as objects too. JSON arrays are PHP lists.
 *
 * @internal
 */
final class Util
{
    /** The JavaScript-style type of a JSON-like value. */
    public static function kind(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => 'boolean',
            is_int($value), is_float($value) => 'number',
            is_string($value) => 'string',
            is_array($value) => array_is_list($value) ? 'array' : 'object',
            $value instanceof \stdClass => 'object',
            $value instanceof \DateTimeInterface => 'date',
            default => 'other',
        };
    }

    /** JavaScript's `typeof` for those kinds: arrays, dates and null are "object". */
    public static function jsTypeof(mixed $value): string
    {
        return match (self::kind($value)) {
            'boolean' => 'boolean',
            'number' => 'number',
            'string' => 'string',
            default => 'object',
        };
    }

    public static function isMissing(mixed $value): bool
    {
        return $value instanceof Missing;
    }

    /**
     * JavaScript's `===`: primitives compare by value (1 and 1.0 are the same number),
     * objects by identity. PHP arrays have no identity, so two arrays are never the same.
     */
    public static function strictEqual(mixed $a, mixed $b): bool
    {
        $ka = self::kind($a);
        $kb = self::kind($b);
        if ($ka === 'number' || $kb === 'number') {
            if ($ka !== $kb) {
                return false;
            }
            if (is_float($a) && is_nan($a) || is_float($b) && is_nan($b)) {
                return false;
            }
            return $a == $b;
        }
        if (in_array($ka, ['string', 'boolean', 'null'], true) || in_array($kb, ['string', 'boolean', 'null'], true)) {
            return $a === $b;
        }
        if (is_object($a) && is_object($b)) {
            return $a === $b;
        }
        return false;
    }

    /** Length of a UTF-8 string in UTF-16 code units, as JavaScript's `String.length` counts it. */
    public static function jsLength(string $text): int
    {
        if ($text === '') {
            return 0;
        }
        $converted = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
        return intdiv(strlen($converted), 2);
    }

    private static function isArrayIndex(string $key): bool
    {
        return $key !== '' && ctype_digit($key) && ($key === '0' || $key[0] !== '0')
            && (strlen($key) < 10 || (strlen($key) === 10 && strcmp($key, '4294967295') < 0));
    }

    /**
     * Order keys the way JavaScript's `Object.keys` does: integer-like keys first, ascending.
     *
     * @param iterable<int|string> $keys
     * @return list<string>
     */
    public static function jsKeyOrder(iterable $keys): array
    {
        $numeric = [];
        $other = [];
        foreach ($keys as $key) {
            $key = (string) $key;
            if (self::isArrayIndex($key)) {
                $numeric[] = $key;
            } else {
                $other[] = $key;
            }
        }
        if ($numeric === []) {
            return $other;
        }
        usort($numeric, static fn (string $a, string $b): int => strlen($a) <=> strlen($b) ?: strcmp($a, $b));
        return [...$numeric, ...$other];
    }

    /**
     * The keys of an object (stdClass or associative array), as strings.
     *
     * @return list<string>
     */
    public static function keys(object|array $object): array
    {
        $keys = [];
        foreach ($object as $key => $_) {
            $keys[] = (string) $key;
        }
        return $keys;
    }

    public static function has(object|array $object, string $key): bool
    {
        if (is_array($object)) {
            return array_key_exists($key, $object);
        }
        return property_exists($object, $key);
    }

    public static function get(object|array $object, string $key): mixed
    {
        if (is_array($object)) {
            return array_key_exists($key, $object) ? $object[$key] : Missing::value();
        }
        return property_exists($object, $key) ? $object->{$key} : Missing::value();
    }

    /** An object with these entries, as a stdClass, in JavaScript key order. */
    public static function jsOrdered(array $entries): \stdClass
    {
        $result = new \stdClass();
        foreach (self::jsKeyOrder(array_keys($entries)) as $key) {
            $result->{$key} = $entries[$key];
        }
        return $result;
    }

    /** A deep copy of a JSON-like value (objects, arrays and dates). */
    public static function clone(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $copy = new \stdClass();
            foreach ($value as $key => $item) {
                $copy->{$key} = self::clone($item);
            }
            return $copy;
        }
        if (is_array($value)) {
            return array_map([self::class, 'clone'], $value);
        }
        if ($value instanceof \DateTimeInterface) {
            return clone $value;
        }
        return $value;
    }
}
