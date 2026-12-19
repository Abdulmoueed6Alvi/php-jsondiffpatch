<?php

declare(strict_types=1);

namespace JsonDiffPatch;

/**
 * Shortcuts with the default options, like jsondiffpatch's top-level functions.
 *
 * ```php
 * $left = json_decode('{"name": "Ada", "langs": ["en", "fr"]}');
 * $right = json_decode('{"name": "Ada Lovelace", "langs": ["en", "fr", "it"]}');
 * $delta = JsonDiffPatch::diff($left, $right);
 * echo json_encode($delta); // {"name":["Ada","Ada Lovelace"],"langs":{"2":["it"],"_t":"a"}}
 * ```
 */
final class JsonDiffPatch
{
    private static ?DiffPatcher $default = null;

    private static function instance(): DiffPatcher
    {
        return self::$default ??= new DiffPatcher();
    }

    /**
     * A DiffPatcher with options (named arguments of DiffPatcher's constructor).
     *
     * @param mixed ...$options
     */
    public static function create(mixed ...$options): DiffPatcher
    {
        return new DiffPatcher(...$options);
    }

    /** The delta that turns $left into $right, or null when they are equal. */
    public static function diff(mixed $left, mixed $right): mixed
    {
        return self::instance()->diff($left, $right);
    }

    /** Apply $delta to $left and return the result (stdClass objects are changed in place). */
    public static function patch(mixed $left, mixed $delta): mixed
    {
        return self::instance()->patch($left, $delta);
    }

    /** Undo $delta on $right and return the result (stdClass objects are changed in place). */
    public static function unpatch(mixed $right, mixed $delta): mixed
    {
        return self::instance()->unpatch($right, $delta);
    }

    /** The delta that undoes $delta. */
    public static function reverse(mixed $delta): mixed
    {
        return self::instance()->reverse($delta);
    }

    /** A deep copy of a JSON-like value. */
    public static function clone(mixed $value): mixed
    {
        return Util::clone($value);
    }

    /**
     * Turn ISO 8601 date strings (as JSON.stringify writes dates) into DateTimeImmutable,
     * everywhere inside $value, like jsondiffpatch's dateReviver.
     *
     * The time zone offset is ignored and the time is read as UTC, as dateReviver does.
     */
    public static function reviveDates(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $result = new \stdClass();
            foreach ($value as $key => $item) {
                $result->{$key} = self::reviveDates($item);
            }
            return $result;
        }
        if (is_array($value)) {
            return array_map([self::class, 'reviveDates'], $value);
        }
        if (is_string($value)
            && preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.(\d*))?(Z|([+-])(\d{2}):(\d{2}))$/', $value, $m)) {
            $millis = isset($m[7]) && $m[7] !== '' ? (int) substr(str_pad($m[7], 3, '0'), 0, 3) : 0;
            if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                return $value;
            }
            $date = new \DateTimeImmutable(sprintf('%s-%s-%sT00:00:00', $m[1], $m[2], $m[3]), new \DateTimeZone('UTC'));
            $seconds = (int) $m[4] * 3600 + (int) $m[5] * 60 + (int) $m[6];
            return $date->modify("+$seconds seconds")->modify("+$millis milliseconds");
        }
        return $value;
    }
}
