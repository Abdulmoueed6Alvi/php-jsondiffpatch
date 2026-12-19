<?php

declare(strict_types=1);

namespace JsonDiffPatch\Tests;

use JsonDiffPatch\DiffPatcher;
use JsonDiffPatch\Formatters\JsonPatch;
use JsonDiffPatch\Util;
use PHPUnit\Framework\TestCase;

/**
 * Compare this library with jsondiffpatch, the JavaScript library it ports.
 *
 * These tests run tests/js/compat.mjs with Node.js. They are skipped when Node.js or the
 * npm package are missing; install them with `cd tests/js && npm install`. Set
 * JSONDIFFPATCH_REQUIRE_JS=1 to make a missing setup an error (CI does).
 */
final class JsCompatTest extends TestCase
{
    private const JS_DIR = __DIR__ . '/js';

    protected function setUp(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '' || !is_dir(self::JS_DIR . '/node_modules/jsondiffpatch')) {
            if (getenv('JSONDIFFPATCH_REQUIRE_JS')) {
                self::fail('Node.js and tests/js/node_modules/jsondiffpatch are required');
            }
            self::markTestSkipped('Node.js or the jsondiffpatch npm package is not installed');
        }
    }

    private static function hasTextDiff(): bool
    {
        return class_exists(\DiffMatchPatch\DiffMatchPatch::class);
    }

    /**
     * Run scenarios in JavaScript. jsondiffpatch caches its text-diff engine globally once
     * any instance uses it, so scenarios with and without text diffs run in separate processes.
     */
    private static function runJs(array $scenarios): array
    {
        $groups = [[], []];
        foreach ($scenarios as $i => $s) {
            $groups[empty($s['options']['text_diff']) ? 0 : 1][] = $i;
        }
        $results = [];
        foreach ($groups as $group) {
            if ($group === []) {
                continue;
            }
            $input = json_encode(array_map(static fn ($i) => $scenarios[$i], $group), JSON_THROW_ON_ERROR);
            $process = proc_open(['node', 'compat.mjs'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, self::JS_DIR);
            fwrite($pipes[0], $input);
            fclose($pipes[0]);
            $output = stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($process) !== 0) {
                self::fail('compat.mjs failed');
            }
            foreach (json_decode($output, false, 512, JSON_THROW_ON_ERROR) as $k => $result) {
                $results[$group[$k]] = $result;
            }
        }
        ksort($results);
        return $results;
    }

    /** Order every object the way JavaScript orders keys, then encode, so JSON text can be compared. */
    private static function canonical(mixed $value): string
    {
        $value = json_decode(json_encode($value, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
        return json_encode(self::jsLike($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** Like canonical(), but with every object's keys sorted: for comparing documents, not deltas. */
    private static function sorted(mixed $value): string
    {
        $value = json_decode(json_encode($value, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $sort = static function (mixed $v) use (&$sort): mixed {
            if (!is_array($v)) {
                return $v;
            }
            $v = array_map($sort, $v);
            if (!array_is_list($v)) {
                ksort($v, SORT_STRING);
            }
            return $v;
        };
        return json_encode($sort($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function jsLike(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $entries = [];
            foreach ($value as $key => $item) {
                $entries[(string) $key] = self::jsLike($item);
            }
            return Util::jsOrdered($entries);
        }
        if (is_array($value)) {
            return array_map([self::class, 'jsLike'], $value);
        }
        return $value;
    }

    private static function phpResults(array $s): array
    {
        try {
            $options = $s['options'];
            $dp = Scenarios::patcher($options);
            $res = [];
            $delta = $dp->diff(Util::clone($s['left']), Util::clone($s['right']));
            $res['delta'] = $delta;
            if ($delta !== null) {
                if (empty($options['omit_removed_values'])) {
                    $res['reverse'] = $dp->reverse(Util::clone($delta));
                    $res['unpatched'] = $dp->unpatch(Util::clone($s['right']), Util::clone($delta));
                }
                $res['patched'] = $dp->patch(Util::clone($s['left']), Util::clone($delta));
                try {
                    $res['jsonpatch'] = JsonPatch::format(Util::clone($delta));
                } catch (\InvalidArgumentException) {
                    $res['jsonpatch_error'] = true;
                }
            }
            return $res;
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage()];
        }
    }

    /** @return int the number of scenarios where jsondiffpatch reversed an array delta wrongly and we did not */
    private function check(array $scenarios): int
    {
        if (!self::hasTextDiff()) {
            $scenarios = array_values(array_filter($scenarios, static fn ($s) => empty($s['options']['text_diff'])));
        }
        // Both sides read the same JSON text.
        $scenarios = json_decode(json_encode($scenarios, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        foreach ($scenarios as &$s) {
            $s['left'] = json_decode(json_encode($s['left']), false);
            $s['right'] = json_decode(json_encode($s['right']), false);
            $s['options'] ??= [];
        }
        unset($s);
        $js = self::runJs($scenarios);
        $fixed = 0;
        $mismatches = [];
        foreach ($scenarios as $i => $s) {
            $php = self::phpResults($s);
            $jsResult = (array) $js[$i];
            $left = self::canonical($s['left']);
            if (isset($jsResult['error']) && !isset($php['error']) && self::canonical($php['unpatched'] ?? null) === $left) {
                // jsondiffpatch failed to unpatch (wrong reversed index); we did not.
                if (self::canonical($jsResult['delta'] ?? null) !== self::canonical($php['delta'])) {
                    $mismatches[] = [$i, 'delta'];
                }
                $fixed++;
                continue;
            }
            if (isset($jsResult['error']) || isset($php['error'])) {
                $mismatches[] = [$i, 'error', $php['error'] ?? null, $jsResult['error'] ?? null, json_encode($s)];
                continue;
            }
            foreach (['delta', 'reverse', 'patched', 'unpatched', 'jsonpatch', 'jsonpatch_error'] as $key) {
                $a = array_key_exists($key, $php) ? self::canonical($php[$key]) : '<absent>';
                $b = array_key_exists($key, $jsResult) ? self::canonical($jsResult[$key]) : '<absent>';
                if ($a !== $b) {
                    if (in_array($key, ['reverse', 'unpatched'], true)
                        && self::canonical($jsResult['unpatched'] ?? null) !== $left
                        && self::canonical($php['unpatched']) === $left) {
                        $fixed++; // jsondiffpatch reversed this array delta wrongly; we fix that
                        continue 2;
                    }
                    $mismatches[] = [$i, $key, $a, $b, json_encode($s)];
                    continue 2;
                }
            }
            // The exact JSON text of the delta, key order included.
            if ($jsResult['delta_json'] !== null && $jsResult['delta_json'] !== 'null'
                && self::canonical($php['delta']) !== json_encode(
                    json_decode($jsResult['delta_json']),
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                )) {
                $mismatches[] = [$i, 'delta key order'];
            }
        }
        self::assertSame([], array_slice($mismatches, 0, 3));
        self::assertLessThanOrEqual(max(2, intdiv(count($scenarios), 10)), $fixed);
        return $fixed;
    }

    public function testHandpicked(): void
    {
        $long = 'The quick brown fox jumps over the lazy dog. Pack my box with five dozen liquor jugs. '
            . 'How vexingly quick daft zebras jump! Sphinx of black quartz, judge my vow. ';
        $o = static fn (array $a) => (object) $a;
        $this->check([
            ['left' => [1, 2, 3, 4, 5], 'right' => [5, 1, 2, 3, 4], 'options' => []],
            ['left' => [1, 2, 3, 4, 5, 6, 7], 'right' => [7, 3, 1, 6, 2, 5, 4], 'options' => []],
            ['left' => ['a', 'b', 'c', 'd'], 'right' => ['d', 'c', 'b', 'a'], 'options' => []],
            ['left' => [1, 2, 3], 'right' => [1, 2, 3, 4, 5], 'options' => []],
            ['left' => [1, 2, 3, 4, 5], 'right' => [1, 5], 'options' => []],
            [
                'left' => [$o(['id' => 1, 'v' => 1]), $o(['id' => 2, 'v' => 2]), $o(['id' => 3])],
                'right' => [$o(['id' => 3]), $o(['id' => 1, 'v' => 9])],
                'options' => ['object_hash_key' => 'id'],
            ],
            ['left' => [$o(['a' => 1]), $o(['b' => 2])], 'right' => [$o(['a' => 2]), $o(['b' => 2]), $o(['c' => 3])], 'options' => []],
            ['left' => [null, $o(['a' => 1])], 'right' => [$o(['b' => 1]), $o(['a' => 1])], 'options' => []],
            ['left' => $o(['a/b' => 1, 'c~d' => [1, 2]]), 'right' => $o(['a/b' => 2, 'c~d' => [2, 1]]), 'options' => []],
            [
                'left' => $o(['10' => 1, '2' => 2, 'b' => 3, 'a' => 4]),
                'right' => $o(['10' => 0, '2' => 0, 'b' => 0, 'a' => 0, '1' => 9]),
                'options' => [],
            ],
            ['left' => 1, 'right' => '1', 'options' => []],
            ['left' => true, 'right' => 1, 'options' => []],
            ['left' => [], 'right' => new \stdClass(), 'options' => []],
            ['left' => null, 'right' => $o(['a' => null]), 'options' => []],
            ['left' => $o(['x' => [1, [2, [3, 4]]]]), 'right' => $o(['x' => [1, [2, [4, 3, 5]]]]), 'options' => []],
            ['left' => 1.5, 'right' => 1.25, 'options' => []],
            ['left' => [1, 2.0, 3], 'right' => [1, 2, 3], 'options' => []],
            ['left' => $long, 'right' => str_replace('lazy', 'sleepy', $long), 'options' => ['text_diff' => true]],
            ['left' => $o(['t' => str_repeat($long, 3)]), 'right' => $o(['t' => str_replace('box', 'crate', str_repeat($long, 3))]), 'options' => ['text_diff' => true]],
            ['left' => 'short', 'right' => 'shorter', 'options' => ['text_diff' => true]],
        ]);
    }

    public function testRandomDocuments(): void
    {
        foreach ([1, 2, 3] as $seed) {
            $sets = self::hasTextDiff() ? [...Scenarios::OPTION_SETS, ...Scenarios::TEXT_OPTION_SETS] : Scenarios::OPTION_SETS;
            $this->check((new Scenarios($seed))->make(240, $sets));
        }
    }

    public function testPhpDeltasApplyInJavaScript(): void
    {
        $scenarios = (new Scenarios(9))->make(120);
        $scenarios = json_decode(json_encode($scenarios), false);
        $input = [];
        foreach ($scenarios as $s) {
            $options = (array) $s->options;
            $delta = Scenarios::patcher($options)->diff(Util::clone($s->left), Util::clone($s->right));
            $input[] = ['left' => $s->left, 'right' => $s->right, 'options' => $options, 'foreign_delta' => $delta];
        }
        $js = self::runJs($input);
        foreach ($input as $i => $s) {
            if ($s['foreign_delta'] === null) {
                continue;
            }
            $result = (array) $js[$i];
            if (empty($s['options']['omit_removed_values'])) {
                self::assertSame(self::sorted($s['right']), self::sorted($result['foreign_patched']), json_encode($s));
                self::assertSame(self::sorted($s['left']), self::sorted($result['foreign_unpatched']), json_encode($s));
            }
        }
    }

    public function testRoundTrip(): void
    {
        foreach ((new Scenarios(42))->make(400) as $s) {
            $options = $s['options'];
            if (isset($options['exclude'])) {
                continue;
            }
            $dp = Scenarios::patcher($options);
            $delta = $dp->diff($s['left'], $s['right']);
            self::assertSame(self::sorted($s['right']), self::sorted($dp->patch(Util::clone($s['left']), Util::clone($delta))));
            if (empty($options['omit_removed_values'])) {
                self::assertSame(self::sorted($s['left']), self::sorted($dp->unpatch(Util::clone($s['right']), Util::clone($delta))));
                self::assertSame(self::sorted($delta), self::sorted($dp->reverse($dp->reverse($delta))));
            }
        }
    }
}
