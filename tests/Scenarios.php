<?php

declare(strict_types=1);

namespace JsonDiffPatch\Tests;

use JsonDiffPatch\DiffPatcher;
use JsonDiffPatch\Util;

/** Random JSON documents, edits of them, and the option sets the compatibility tests use. */
final class Scenarios
{
    private const WORDS = ['alpha', 'beta', 'gamma', 'δέλτα', '東京', 'café', 'naïve', 'x', '', 'a/b', 'c~d', '10', '2', '_t', 'id'];
    private const LONG_TEXT = 'The quick brown fox jumps over the lazy dog. Pack my box with five dozen liquor jugs. '
        . 'How vexingly quick daft zebras jump! Sphinx of black quartz, judge my vow. ';

    /** Option sets, as compat.mjs reads them. */
    public const OPTION_SETS = [
        [],
        ['object_hash_key' => 'id'],
        ['object_hash_key' => 'id', 'include_value_on_move' => true],
        ['detect_move' => false],
        ['object_hash_key' => 'id', 'detect_move' => false],
        ['match_by_position' => true],
        ['match_by_position' => false],
        ['object_hash_index' => true],
        ['exclude' => ['k2', '_t']],
        ['omit_removed_values' => true, 'object_hash_key' => 'id'],
    ];

    public const TEXT_OPTION_SETS = [
        ['text_diff' => true],
        ['text_diff' => true, 'text_diff_min_length' => 20, 'object_hash_key' => 'id'],
    ];

    private int $nextId = 0;

    public function __construct(int $seed)
    {
        mt_srand($seed);
    }

    /** @return list<string> */
    private static function keyNames(): array
    {
        // jsondiffpatch cannot patch objects with a "_t" key (it marks array deltas)
        return [...array_values(array_filter(self::WORDS, static fn ($w) => $w !== '_t')), 'k1', 'k2', 'k3', 'nested'];
    }

    private function random(): float
    {
        return mt_rand() / mt_getrandmax();
    }

    private function pick(array $items): mixed
    {
        return $items[mt_rand(0, count($items) - 1)];
    }

    private function scalar(): mixed
    {
        $r = $this->random();
        return match (true) {
            $r < 0.2 => mt_rand(-5, 50),
            $r < 0.3 => round($this->random() * 20 - 10, 3),
            $r < 0.4 => (bool) mt_rand(0, 1),
            $r < 0.45 => null,
            $r < 0.55 => substr(self::LONG_TEXT, 0, mt_rand(40, strlen(self::LONG_TEXT))),
            default => $this->pick(self::WORDS),
        };
    }

    public function value(int $depth): mixed
    {
        $r = $this->random();
        if ($depth > 3 || $r < 0.5) {
            return $this->scalar();
        }
        if ($r < 0.75) {
            $items = [];
            for ($i = mt_rand(0, 7); $i > 0; $i--) {
                $items[] = $this->value($depth + 1);
            }
            return $items;
        }
        if ($r < 0.85) {
            $items = [];
            for ($i = mt_rand(0, 6); $i > 0; $i--) {
                $items[] = (object) ['id' => ++$this->nextId, 'name' => $this->pick(self::WORDS), 'v' => $this->scalar()];
            }
            return $items;
        }
        $object = new \stdClass();
        for ($i = mt_rand(0, 6); $i > 0; $i--) {
            $object->{$this->pick(self::keyNames())} = $this->value($depth + 1);
        }
        return $object;
    }

    public function mutate(mixed $value, int $depth = 0): mixed
    {
        if ($value instanceof \stdClass) {
            $out = new \stdClass();
            foreach ($value as $key => $item) {
                $r = $this->random();
                if ($r < 0.15) {
                    continue;
                }
                $out->{$key} = $r < 0.5 ? $this->mutate($item, $depth + 1) : $item;
            }
            if ($this->random() < 0.4) {
                $out->{$this->pick([...self::keyNames(), 'new1', 'new2'])} = $this->value($depth + 1);
            }
            return $out;
        }
        if (is_array($value)) {
            $items = array_map(fn ($v) => $this->random() < 0.3 ? $this->mutate($v, $depth + 1) : $v, $value);
            for ($i = mt_rand(0, 3); $i > 0; $i--) {
                $op = $this->random();
                if ($op < 0.3 && $items !== []) {
                    array_splice($items, mt_rand(0, count($items) - 1), 1);
                } elseif ($op < 0.6) {
                    array_splice($items, mt_rand(0, count($items)), 0, [$this->value($depth + 1)]);
                } elseif ($items !== []) {
                    $item = array_splice($items, mt_rand(0, count($items) - 1), 1)[0];
                    array_splice($items, mt_rand(0, count($items)), 0, [$item]);
                }
            }
            return $items;
        }
        if (is_string($value) && strlen($value) > 30 && $this->random() < 0.7 && mb_check_encoding($value, 'ASCII')) {
            $cut = mt_rand(0, strlen($value) - 1);
            return substr($value, 0, $cut) . $this->pick([' brave new ', '', '!', ' lazy ']) . substr($value, $cut + 5);
        }
        return $this->random() < 0.6 ? $this->scalar() : $value;
    }

    /**
     * @param list<array<string, mixed>> $optionSets
     * @return list<array{left: mixed, right: mixed, options: array<string, mixed>}>
     */
    public function make(int $count, array $optionSets = self::OPTION_SETS): array
    {
        $scenarios = [];
        for ($i = 0; $i < $count; $i++) {
            $this->nextId = 0;
            $left = $this->value(0);
            if ($this->random() < 0.7) {
                $left = (object) ['root' => $left, 'list' => $this->value(2), 'objs' => $this->value(3)];
            }
            $right = $this->mutate(Util::clone($left));
            $scenarios[] = ['left' => $left, 'right' => $right, 'options' => $optionSets[$i % count($optionSets)]];
        }
        return $scenarios;
    }

    /** A DiffPatcher configured like compat.mjs configures jsondiffpatch for these options. */
    public static function patcher(array $options): DiffPatcher
    {
        $args = [];
        if (isset($options['object_hash_key'])) {
            $key = $options['object_hash_key'];
            $args['objectHash'] = static fn ($obj) => $obj instanceof \stdClass && isset($obj->{$key}) ? $obj->{$key} : null;
        }
        if (!empty($options['object_hash_index'])) {
            $args['objectHash'] = static fn ($obj, int $index) => '$$index:' . $index;
        }
        if (array_key_exists('match_by_position', $options)) {
            $args['matchByPosition'] = $options['match_by_position'];
        }
        if (array_key_exists('detect_move', $options)) {
            $args['detectMove'] = $options['detect_move'];
        }
        if (array_key_exists('include_value_on_move', $options)) {
            $args['includeValueOnMove'] = $options['include_value_on_move'];
        }
        if (!empty($options['text_diff'])) {
            $args['textDiff'] = true;
        }
        if (isset($options['text_diff_min_length'])) {
            $args['textDiffMinLength'] = $options['text_diff_min_length'];
        }
        if (isset($options['exclude'])) {
            $names = array_flip($options['exclude']);
            $args['propertyFilter'] = static fn (string $name) => !isset($names[$name]);
        }
        if (!empty($options['omit_removed_values'])) {
            $args['omitRemovedValues'] = true;
        }
        return new DiffPatcher(...$args);
    }
}
