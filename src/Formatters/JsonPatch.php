<?php

declare(strict_types=1);

namespace JsonDiffPatch\Formatters;

use JsonDiffPatch\Util;

/**
 * Convert a delta into JSON Patch (RFC 6902) operations, like jsondiffpatch's jsonpatch formatter.
 *
 * ```php
 * $ops = JsonPatch::format(JsonDiffPatch::diff($left, $right));
 * echo json_encode($ops); // [{"op":"replace","path":"/a","value":2}, ...]
 * ```
 */
final class JsonPatch
{
    /** Escape a property name for a JSON Pointer (`~` becomes `~0`, `/` becomes `~1`). */
    public static function formatPropertyName(string|int $name): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], (string) $name);
    }

    /**
     * The JSON Patch operations equivalent to $delta, as associative arrays ready for json_encode().
     *
     * @throws \InvalidArgumentException for text diffs, which JSON Patch cannot express
     * @return list<array<string, mixed>>
     */
    public static function format(mixed $delta): array
    {
        $ops = [];
        $stack = [['path' => '', 'delta' => $delta]];
        while ($stack !== []) {
            $current = array_pop($stack);
            $d = $current['delta'];
            if ($d === null || $d === [] || $d === false || $d === 0 || $d === '') {
                break;
            }
            $path = $current['path'];
            if (is_array($d) && array_is_list($d)) {
                $n = count($d);
                if ($n === 1) {
                    $ops[] = ['op' => 'add', 'path' => $path, 'value' => $d[0]];
                }
                if ($n === 2) {
                    $ops[] = ['op' => 'replace', 'path' => $path, 'value' => $d[1]];
                }
                if ($n > 2 && $d[2] === 0) {
                    $ops[] = ['op' => 'remove', 'path' => $path];
                }
                if ($n > 2 && $d[2] === 2) {
                    throw new \InvalidArgumentException(
                        "JSONPatch (RFC 6902) doesn't support text diffs, disable the textDiff option",
                    );
                }
                continue;
            }
            $entries = [];
            foreach ($d as $key => $value) {
                $entries[(string) $key] = $value;
            }
            if (($entries['_t'] ?? null) === 'a') {
                $deletes = [];
                $indexDelta = [];
                $inserts = [];
                $updates = [];
                foreach (Util::jsKeyOrder(array_keys($entries)) as $key) {
                    if ($key === '_t') {
                        continue;
                    }
                    $item = $entries[$key];
                    $isList = is_array($item) && array_is_list($item);
                    if ($key[0] === '_') {
                        $index = (int) substr($key, 1);
                        if (!$item) {
                            continue;
                        }
                        if (!$isList) {
                            $updates[] = ['to' => $index, 'delta' => $item];
                        } elseif (count($item) === 3) {
                            if ($item[2] === 3) {
                                $indexDelta[] = ['from' => $index, 'to' => (int) $item[1]];
                            } elseif ($item[2] === 0) {
                                $deletes[] = $index;
                            }
                        }
                    } else {
                        $index = (int) $key;
                        if ($item) {
                            if (!$isList) {
                                $updates[] = ['to' => $index, 'delta' => $item];
                            } elseif (count($item) === 1) {
                                $inserts[] = ['to' => $index, 'value' => $item[0]];
                            } elseif (count($item) === 2) {
                                $updates[] = ['to' => $index, 'delta' => $item];
                            } elseif (count($item) === 3 && $item[2] === 3) {
                                throw new \InvalidArgumentException(
                                    "JSONPatch (RFC 6902) doesn't support text diffs, disable the textDiff option",
                                );
                            }
                        }
                    }
                }
                usort($inserts, static fn (array $a, array $b): int => $a['to'] <=> $b['to']);
                rsort($deletes);
                foreach ($deletes as $index) {
                    $ops[] = ['op' => 'remove', 'path' => "$path/$index"];
                    foreach ($indexDelta as &$move) {
                        if ($index < $move['from']) {
                            $move['from']--;
                        }
                    }
                    unset($move);
                }
                if ($indexDelta !== []) {
                    foreach (array_reverse($inserts) as $insert) {
                        foreach ($indexDelta as &$move) {
                            if ($insert['to'] < $move['to']) {
                                $move['to']--;
                            }
                        }
                        unset($move);
                    }
                    foreach (Moves::fromPositionDeltas($indexDelta) as $move) {
                        $ops[] = ['op' => 'move', 'from' => "$path/{$move['from']}", 'path' => "$path/{$move['to']}"];
                    }
                }
                foreach ($inserts as $insert) {
                    $ops[] = ['op' => 'add', 'path' => "$path/{$insert['to']}", 'value' => $insert['value']];
                }
                $stackUpdates = [];
                foreach ($updates as $update) {
                    $item = $update['delta'];
                    if (is_array($item) && array_is_list($item)) {
                        if (count($item) === 2) {
                            $ops[] = ['op' => 'replace', 'path' => "$path/{$update['to']}", 'value' => $item[1]];
                        }
                    } else {
                        $stackUpdates[] = ['path' => "$path/{$update['to']}", 'delta' => $item];
                    }
                }
                foreach (array_reverse($stackUpdates) as $update) {
                    $stack[] = $update;
                }
            } else {
                foreach (array_reverse(Util::jsKeyOrder(array_keys($entries))) as $key) {
                    $stack[] = ['path' => $path . '/' . self::formatPropertyName($key), 'delta' => $entries[$key]];
                }
            }
        }
        return $ops;
    }
}
