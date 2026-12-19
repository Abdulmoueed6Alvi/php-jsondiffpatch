<?php

declare(strict_types=1);

namespace JsonDiffPatch;

/**
 * Computes and applies deltas between JSON-like values, in jsondiffpatch's delta format.
 *
 * A delta made here can be applied, reversed or visualized by jsondiffpatch in JavaScript,
 * and the other way round. Use `json_decode($json)` (objects as stdClass) for inputs so that
 * `{}` and `[]` stay apart; associative arrays are accepted as objects too.
 *
 * Deltas come back as PHP values ready for `json_encode()`: a list for a change to one
 * value, a stdClass for changes inside an object or array, or null when nothing changed.
 */
class DiffPatcher
{
    public const ARRAY_MOVE = 3;
    public const TEXT_DIFF = 2;
    public const DEFAULT_TEXT_DIFF_MIN_LENGTH = 60;

    /** @var null|\Closure(mixed, int): mixed */
    private ?\Closure $objectHash;
    private ?bool $matchByPosition;
    private bool $detectMove;
    private bool $includeValueOnMove;
    private bool $textDiff;
    private int $textDiffMinLength;
    /** @var null|\Closure(string, DiffContext): bool */
    private ?\Closure $propertyFilter;
    /** @var bool|\Closure(mixed): mixed */
    private bool|\Closure $cloneDiffValues;
    private bool $omitRemovedValues;
    private ?object $dmp = null;

    /**
     * @param null|callable(mixed, int): mixed $objectHash returns a key that identifies an object inside
     *        an array (for example `fn ($o) => $o->id ?? null`), so moved or edited items are matched
     *        instead of replaced. Return null when an item has no key.
     * @param ?bool $matchByPosition without objectHash, match objects in arrays by position. By default
     *        this is decided per array, as jsondiffpatch does.
     * @param bool $detectMove detect items that moved inside arrays
     * @param bool $includeValueOnMove keep the moved item's value in move deltas (bigger deltas)
     * @param bool $textDiff make character diffs of long strings with diff-match-patch
     *        (composer require yetanotherape/diff-match-patch)
     * @param int $textDiffMinLength strings shorter than this (in UTF-16 units, as in JavaScript) are replaced whole
     * @param null|callable(string, DiffContext): bool $propertyFilter return false for object properties to ignore
     * @param bool|callable(mixed): mixed $cloneDiffValues copy objects put in the delta (true, or a copy function)
     * @param bool $omitRemovedValues leave old values out of the delta (0 in their place); smaller, but
     *        such deltas cannot be reversed or unpatched
     */
    public function __construct(
        ?callable $objectHash = null,
        ?bool $matchByPosition = null,
        bool $detectMove = true,
        bool $includeValueOnMove = false,
        bool $textDiff = false,
        int $textDiffMinLength = self::DEFAULT_TEXT_DIFF_MIN_LENGTH,
        ?callable $propertyFilter = null,
        bool|callable $cloneDiffValues = false,
        bool $omitRemovedValues = false,
    ) {
        $this->objectHash = $objectHash === null ? null : \Closure::fromCallable($objectHash);
        $this->matchByPosition = $matchByPosition;
        $this->detectMove = $detectMove;
        $this->includeValueOnMove = $includeValueOnMove;
        $this->textDiff = $textDiff;
        $this->textDiffMinLength = $textDiffMinLength > 0 ? $textDiffMinLength : self::DEFAULT_TEXT_DIFF_MIN_LENGTH;
        $this->propertyFilter = $propertyFilter === null ? null : \Closure::fromCallable($propertyFilter);
        $this->cloneDiffValues = is_bool($cloneDiffValues) ? $cloneDiffValues : \Closure::fromCallable($cloneDiffValues);
        $this->omitRemovedValues = $omitRemovedValues;
    }

    // -- public API ----------------------------------------------------------------

    /** The delta that turns $left into $right, or null when they are equal. */
    public function diff(mixed $left, mixed $right): mixed
    {
        $result = $this->diffValues($left, $right, null, null);
        return $result instanceof Missing ? null : $result;
    }

    /**
     * Apply $delta to $left and return the result.
     *
     * Like jsondiffpatch, stdClass objects inside $left are changed in place; arrays are
     * values in PHP, so always use the returned value. Pass `JsonDiffPatch::clone($left)`
     * to keep the original untouched.
     */
    public function patch(mixed $left, mixed $delta): mixed
    {
        if ($delta === null) {
            return $left;
        }
        $result = $this->patchValue($left, $delta);
        return $result instanceof Missing ? null : $result;
    }

    /** The delta that undoes $delta. */
    public function reverse(mixed $delta): mixed
    {
        if ($delta === null) {
            return null;
        }
        $result = $this->reverseValue($delta, null);
        return $result instanceof Missing ? null : $result;
    }

    /** Undo $delta on $right (changes stdClass objects in place, like patch()). */
    public function unpatch(mixed $right, mixed $delta): mixed
    {
        return $this->patch($right, $this->reverse($delta));
    }

    /** A deep copy of a JSON-like value. */
    public static function clone(mixed $value): mixed
    {
        return Util::clone($value);
    }

    // -- diff -----------------------------------------------------------------------

    /** jsondiffpatch's prepareDeltaResult for a leaf delta. */
    private function prepare(array $result): array
    {
        if ($this->omitRemovedValues && count($result) > 1
            && (count($result) === 2 || $result[2] === 0 || $result[2] === self::ARRAY_MOVE)) {
            $result[0] = 0;
        }
        if ($this->cloneDiffValues !== false) {
            $copy = $this->cloneDiffValues instanceof \Closure ? $this->cloneDiffValues : [Util::class, 'clone'];
            for ($i = 0; $i < 2 && $i < count($result); $i++) {
                if (is_object($result[$i]) || is_array($result[$i])) {
                    $result[$i] = $copy($result[$i]);
                }
            }
        }
        return $result;
    }

    private function diffValues(mixed $left, mixed $right, ?DiffContext $parent, string|int|null $name): mixed
    {
        $leftMissing = $left instanceof Missing;
        $rightMissing = $right instanceof Missing;
        if (!$leftMissing && !$rightMissing && Util::strictEqual($left, $right)) {
            return Missing::value();
        }
        if ($leftMissing) {
            return $rightMissing ? Missing::value() : $this->prepare([$right]);
        }
        if ($rightMissing) {
            return $this->prepare([$left, 0, 0]);
        }
        if ($left instanceof \Closure || $right instanceof \Closure) {
            throw new \InvalidArgumentException('functions are not supported');
        }
        $lk = Util::kind($left);
        $rk = Util::kind($right);
        $lt = Util::jsTypeof($left);
        $rt = Util::jsTypeof($right);
        if ($lk === 'null' || $rk === 'null') {
            // typeof null is "object" in JavaScript, but null never equals an object or array
            return $this->prepare([$left, $right]);
        }
        if ($lt !== $rt || $lt === 'boolean' || $lt === 'number') {
            return $this->prepare([$left, $right]);
        }
        if (($lk === 'array') !== ($rk === 'array')) {
            return $this->prepare([$left, $right]);
        }
        if ($lk === 'date' || $rk === 'date') {
            if ($lk === 'date' && $rk === 'date' && $left == $right && get_class($left) === get_class($right)) {
                return Missing::value();
            }
            return $this->prepare([$left, $right]);
        }
        if ($lt === 'string') {
            if (!$this->textDiff
                || Util::jsLength($left) < $this->textDiffMinLength
                || Util::jsLength($right) < $this->textDiffMinLength) {
                return $this->prepare([$left, $right]);
            }
            return $this->prepare([$this->textPatchMake($left, $right), 0, self::TEXT_DIFF]);
        }
        if ($lk === 'other' || $rk === 'other') {
            return $left == $right ? Missing::value() : $this->prepare([$left, $right]);
        }
        $context = new DiffContext($left, $right, $parent, $name);
        if ($lk === 'object') {
            return $this->diffObjects($left, $right, $context);
        }
        return $this->diffArrays($left, $right, $context);
    }

    private function diffObjects(object|array $left, object|array $right, DiffContext $context): mixed
    {
        $filter = $this->propertyFilter;
        $result = [];
        $leftKeys = Util::keys($left);
        foreach ($leftKeys as $name) {
            if ($filter !== null && !$filter($name, $context)) {
                continue;
            }
            $child = $this->diffValues(Util::get($left, $name), Util::get($right, $name), $context, $name);
            if (!$child instanceof Missing) {
                $result[$name] = $child;
            }
        }
        $seen = array_flip($leftKeys);
        foreach (Util::keys($right) as $name) {
            if (isset($seen[$name]) || ($filter !== null && !$filter($name, $context))) {
                continue;
            }
            $child = $this->diffValues(Missing::value(), Util::get($right, $name), $context, $name);
            if (!$child instanceof Missing) {
                $result[$name] = $child;
            }
        }
        return $result === [] ? Missing::value() : Util::jsOrdered($result);
    }

    private function matchItems(array $array1, array $array2, int $index1, int $index2, MatchContext $ctx): bool
    {
        $value1 = $array1[$index1];
        $value2 = $array2[$index2];
        if (Util::strictEqual($value1, $value2)) {
            return true;
        }
        if (Util::jsTypeof($value1) !== 'object' || Util::jsTypeof($value2) !== 'object') {
            return false;
        }
        $hash = $this->objectHash;
        if ($hash === null) {
            return (bool) $ctx->matchByPosition && $index1 === $index2;
        }
        if (!array_key_exists($index1, $ctx->hashCache1)) {
            $ctx->hashCache1[$index1] = $hash($value1, $index1);
        }
        $hash1 = $ctx->hashCache1[$index1];
        if ($hash1 === null) {
            return false;
        }
        if (!array_key_exists($index2, $ctx->hashCache2)) {
            $ctx->hashCache2[$index2] = $hash($value2, $index2);
        }
        $hash2 = $ctx->hashCache2[$index2];
        if ($hash2 === null) {
            return false;
        }
        return Util::strictEqual($hash1, $hash2);
    }

    private static function arraysHaveMatchByRef(array $array1, array $array2): bool
    {
        foreach ($array1 as $i1 => $v1) {
            foreach ($array2 as $i2 => $v2) {
                if ($i1 !== $i2 && Util::strictEqual($v1, $v2)) {
                    return true;
                }
            }
        }
        return false;
    }

    private function diffArrays(array $array1, array $array2, DiffContext $context): mixed
    {
        $ctx = new MatchContext($this->matchByPosition);
        $len1 = count($array1);
        $len2 = count($array2);
        $children = []; // [index2, left item, right item]
        if ($len1 > 0 && $len2 > 0 && $this->objectHash === null && $ctx->matchByPosition === null) {
            $ctx->matchByPosition = !self::arraysHaveMatchByRef($array1, $array2);
        }

        $head = 0;
        while ($head < $len1 && $head < $len2 && $this->matchItems($array1, $array2, $head, $head, $ctx)) {
            $children[] = [$head, $array1[$head], $array2[$head]];
            $head++;
        }
        $tail = 0;
        while ($tail + $head < $len1 && $tail + $head < $len2
            && $this->matchItems($array1, $array2, $len1 - 1 - $tail, $len2 - 1 - $tail, $ctx)) {
            $children[] = [$len2 - 1 - $tail, $array1[$len1 - 1 - $tail], $array2[$len2 - 1 - $tail]];
            $tail++;
        }

        if ($head + $tail === $len1) {
            $result = null;
            if ($len1 !== $len2) {
                // a block of items was added
                $result = ['_t' => 'a'];
                for ($index = $head; $index < $len2 - $tail; $index++) {
                    $result[(string) $index] = $this->prepare([$array2[$index]]);
                }
            }
            return $this->collectArray($result, $children, $context);
        }
        if ($head + $tail === $len2) {
            // a block of items was removed
            $result = ['_t' => 'a'];
            for ($index = $head; $index < $len1 - $tail; $index++) {
                $result["_$index"] = $this->prepare([$array1[$index], 0, 0]);
            }
            return $this->collectArray($result, $children, $context);
        }

        $ctx->hashCache1 = [];
        $ctx->hashCache2 = [];
        $trimmed1 = array_slice($array1, $head, $len1 - $tail - $head);
        $trimmed2 = array_slice($array2, $head, $len2 - $tail - $head);
        [$indices1, $indices2] = Lcs::get(
            $trimmed1,
            $trimmed2,
            fn (array $a, array $b, int $i, int $j): bool => $this->matchItems($a, $b, $i, $j, $ctx),
        );
        $inSeq1 = array_flip($indices1);
        $posInSeq2 = array_flip($indices2);
        $removedItems = [];
        $result = ['_t' => 'a'];
        for ($index = $head; $index < $len1 - $tail; $index++) {
            if (!isset($inSeq1[$index - $head])) {
                $result["_$index"] = $this->prepare([$array1[$index], 0, 0]);
                $removedItems[] = $index;
            }
        }
        for ($index = $head; $index < $len2 - $tail; $index++) {
            $seqPos = $posInSeq2[$index - $head] ?? null;
            if ($seqPos === null) {
                $isMove = false;
                if ($this->detectMove && $removedItems !== []) {
                    foreach ($removedItems as $k => $index1) {
                        if (isset($result["_$index1"])
                            && $this->matchItems($trimmed1, $trimmed2, $index1 - $head, $index - $head, $ctx)) {
                            $result["_$index1"][1] = $index;
                            $result["_$index1"][2] = self::ARRAY_MOVE;
                            if (!$this->includeValueOnMove) {
                                $result["_$index1"][0] = '';
                            }
                            $children[] = [$index, $array1[$index1], $array2[$index]];
                            array_splice($removedItems, $k, 1);
                            $isMove = true;
                            break;
                        }
                    }
                }
                if (!$isMove) {
                    $result[(string) $index] = $this->prepare([$array2[$index]]);
                }
            } else {
                $index1 = $indices1[$seqPos] + $head;
                $index2 = $indices2[$seqPos] + $head;
                $children[] = [$index2, $array1[$index1], $array2[$index2]];
            }
        }
        return $this->collectArray($result, $children, $context);
    }

    private function collectArray(?array $result, array $children, DiffContext $context): mixed
    {
        foreach ($children as [$index, $leftValue, $rightValue]) {
            $child = $this->diffValues($leftValue, $rightValue, $context, $index);
            if ($child instanceof Missing) {
                continue;
            }
            $result ??= [];
            $result[(string) $index] = $child;
        }
        if ($result === null) {
            return Missing::value();
        }
        $result['_t'] = 'a';
        return Util::jsOrdered($result);
    }

    // -- text diffs -------------------------------------------------------------------

    private function dmp(): object
    {
        if ($this->dmp === null) {
            if (!class_exists(\DiffMatchPatch\DiffMatchPatch::class)) {
                throw new TextDiffUnavailableException(
                    'Text diffs need diff-match-patch: composer require yetanotherape/diff-match-patch',
                );
            }
            $this->dmp = new \DiffMatchPatch\DiffMatchPatch();
            // jsondiffpatch uses the JavaScript diff-match-patch, which works with
            // 32-bit integers; the PHP port defaults to 64. The limit decides how much
            // context a patch carries, so match it to get the same deltas.
            $this->dmp->Match_MaxBits = 32;
        }
        return $this->dmp;
    }

    private function textPatchMake(string $text1, string $text2): string
    {
        $dmp = $this->dmp();
        return $dmp->patch_toText($dmp->patch_make($text1, $text2));
    }

    private function textPatchApply(string $text, string $patchText): string
    {
        $dmp = $this->dmp();
        [$result, $applied] = $dmp->patch_apply($dmp->patch_fromText($patchText), $text);
        foreach ($applied as $ok) {
            if (!$ok) {
                throw new PatchException('text patch failed');
            }
        }
        return $result;
    }

    private static function reverseTextDelta(string $delta): string
    {
        $lines = explode("\n", $delta);
        $count = count($lines);
        for ($i = 0; $i < $count; $i++) {
            $line = $lines[$i];
            $start = substr($line, 0, 1);
            if ($start === '@') {
                if (preg_match('/^@@ +-(\d+),(\d+) +\+(\d+),(\d+) +@@$/', $line, $m)) {
                    $lines[$i] = "@@ -{$m[3]},{$m[4]} +{$m[1]},{$m[2]} @@";
                }
            } elseif ($start === '+') {
                $lines[$i] = '-' . substr($line, 1);
                if ($i > 0 && substr($lines[$i - 1], 0, 1) === '+') {
                    [$lines[$i], $lines[$i - 1]] = [$lines[$i - 1], $lines[$i]];
                }
            } elseif ($start === '-') {
                $lines[$i] = '+' . substr($line, 1);
            }
        }
        return implode("\n", $lines);
    }

    // -- reading deltas (stdClass or decoded as associative arrays) --------------------------

    /** A leaf delta is a JSON array: a non-empty PHP list. */
    private static function isLeaf(mixed $delta): bool
    {
        return is_array($delta) && $delta !== [] && array_is_list($delta);
    }

    /** @return array<string, mixed> the entries of an object or array delta */
    private static function entries(mixed $delta): array
    {
        if (!is_array($delta) && !$delta instanceof \stdClass) {
            throw new PatchException('invalid delta: ' . json_encode($delta));
        }
        $entries = [];
        foreach ($delta as $key => $value) {
            $entries[(string) $key] = $value;
        }
        return $entries;
    }

    private static function leafCode(array $leaf): mixed
    {
        return count($leaf) > 2 ? $leaf[2] : null;
    }

    // -- patch --------------------------------------------------------------------------

    private function patchValue(mixed $left, mixed $delta): mixed
    {
        if ($delta === null || $delta instanceof Missing) {
            return $left;
        }
        if (self::isLeaf($delta)) {
            $n = count($delta);
            if ($n === 1) {
                return $delta[0];
            }
            if ($n === 2) {
                return $delta[1];
            }
            if ($n === 3 && $delta[2] === 0) {
                return Missing::value();
            }
            if ($n === 3 && $delta[2] === self::TEXT_DIFF) {
                if (!is_string($left)) {
                    throw new PatchException('a text diff can only be applied to a string');
                }
                return $this->textPatchApply($left, $delta[0]);
            }
            throw new PatchException('cannot apply delta ' . json_encode($delta));
        }
        $entries = self::entries($delta);
        if ($entries === []) {
            return $left;
        }
        $type = $entries['_t'] ?? null;
        if ($type === 'a') {
            return $this->patchArray($left, $entries);
        }
        if ($type !== null) {
            throw new PatchException('unknown delta type: ' . json_encode($type));
        }
        return $this->patchObject($left, $entries);
    }

    private function patchObject(mixed $left, array $entries): mixed
    {
        $isObject = Util::kind($left) === 'object' || $left === [];
        $results = [];
        foreach (Util::jsKeyOrder(array_keys($entries)) as $name) {
            if ($name === '__proto__') {
                continue;
            }
            $current = $isObject ? Util::get($left, $name) : Missing::value();
            $results[] = [$name, $this->patchValue($current, $entries[$name])];
        }
        if ($results === [] || !$isObject) {
            return $left;
        }
        foreach ($results as [$name, $value]) {
            if (is_array($left)) {
                if ($value instanceof Missing) {
                    unset($left[$name]);
                } else {
                    $left[$name] = $value;
                }
            } elseif ($value instanceof Missing) {
                unset($left->{$name});
            } elseif (!property_exists($left, $name) || !Util::strictEqual($left->{$name}, $value)) {
                $left->{$name} = $value;
            }
        }
        return $left;
    }

    private function patchArray(mixed $left, array $entries): array
    {
        if (!is_array($left) || !array_is_list($left)) {
            throw new PatchException('an array delta can only be applied to an array');
        }
        $array = $left;
        $toRemove = [];
        $toInsert = [];
        $toModify = [];
        foreach (Util::jsKeyOrder(array_keys($entries)) as $key) {
            if ($key === '_t') {
                continue;
            }
            $item = $entries[$key];
            if ($key[0] === '_') {
                if (self::isLeaf($item) && count($item) === 3 && ($item[2] === 0 || $item[2] === self::ARRAY_MOVE)) {
                    $toRemove[] = (int) substr($key, 1);
                } else {
                    $code = self::isLeaf($item) ? self::leafCode($item) : null;
                    throw new PatchException(
                        'only removal or move can be applied at original array indices, invalid diff type: '
                        . json_encode($code),
                    );
                }
            } elseif (self::isLeaf($item) && count($item) === 1) {
                $toInsert[] = [(int) $key, $item[0]];
            } else {
                $toModify[] = [(int) $key, $item];
            }
        }
        sort($toRemove);
        foreach (array_reverse($toRemove) as $index1) {
            $item = $entries["_$index1"];
            $removed = Missing::value();
            if ($index1 < count($array)) {
                $removed = $array[$index1];
                array_splice($array, $index1, 1);
            }
            if ($item[2] === self::ARRAY_MOVE) {
                $toInsert[] = [(int) $item[1], $removed];
            }
        }
        usort($toInsert, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        foreach ($toInsert as [$index, $value]) {
            array_splice($array, $index, 0, [$value instanceof Missing ? null : $value]);
        }
        foreach ($toModify as [$index, $itemDelta]) {
            $current = $index >= 0 && $index < count($array) ? $array[$index] : Missing::value();
            $value = $this->patchValue($current, $itemDelta);
            while (count($array) <= $index) {
                $array[] = null;
            }
            $array[$index] = $value instanceof Missing ? null : $value;
        }
        return $array;
    }

    // -- reverse ------------------------------------------------------------------------

    private function reverseValue(mixed $delta, ?string $childName): mixed
    {
        if ($delta === null || $delta instanceof Missing) {
            return Missing::value();
        }
        if (self::isLeaf($delta)) {
            $n = count($delta);
            if ($n === 1) {
                return [$delta[0], 0, 0];
            }
            if ($n === 2) {
                return [$delta[1], $delta[0]];
            }
            if ($n === 3 && $delta[2] === 0) {
                return [$delta[0]];
            }
            if ($n === 3 && $delta[2] === self::TEXT_DIFF) {
                return [self::reverseTextDelta($delta[0]), 0, self::TEXT_DIFF];
            }
            if ($n === 3 && $delta[2] === self::ARRAY_MOVE && $childName !== null) {
                return [$delta[0], (int) substr($childName, 1), self::ARRAY_MOVE];
            }
            throw new PatchException('cannot reverse delta ' . json_encode($delta));
        }
        $entries = self::entries($delta);
        if (($entries['_t'] ?? null) === 'a') {
            return $this->reverseArray($entries);
        }
        $result = [];
        foreach (Util::jsKeyOrder(array_keys($entries)) as $name) {
            if ($name === '__proto__') {
                continue;
            }
            $child = $this->reverseValue($entries[$name], null);
            if (!$child instanceof Missing) {
                $result[$name] = $child;
            }
        }
        return Util::jsOrdered($result);
    }

    private function reverseArray(array $entries): \stdClass
    {
        $result = ['_t' => 'a'];
        foreach (Util::jsKeyOrder(array_keys($entries)) as $name) {
            if ($name === '_t') {
                continue;
            }
            $item = $entries[$name];
            $newName = null;
            if (self::isLeaf($item) && count($item) === 3 && $item[2] === self::ARRAY_MOVE) {
                if ($name[0] !== '_') {
                    throw new PatchException("a move must be at an original index, not $name");
                }
                $newName = '_' . $item[1];
                $child = [$item[0], (int) substr($name, 1), self::ARRAY_MOVE];
            } else {
                $child = $this->reverseValue($item, $name);
            }
            $newName ??= (string) self::reverseArrayDeltaIndex($entries, $name, $child);
            $result[$newName] = $child;
        }
        return Util::jsOrdered($result);
    }

    /**
     * Where an item of the new array was in the old one, for reversing an array delta.
     *
     * jsondiffpatch adjusts the index while walking the delta and can get it wrong when
     * several items were inserted before it (its unpatch then fails). This computes it
     * directly: items that were not inserted or moved keep their order, so the k-th of
     * them in the new array is the k-th old item that was not removed or moved away.
     */
    private static function reverseArrayDeltaIndex(array $entries, string $index, mixed $itemDelta): int|string
    {
        if ($index[0] === '_') {
            return (int) substr($index, 1);
        }
        if (self::isLeaf($itemDelta) && count($itemDelta) > 2 && $itemDelta[2] === 0) {
            return "_$index";
        }
        $newIndex = (int) $index;
        $removed = [];
        $targets = [];
        foreach ($entries as $key => $item) {
            $key = (string) $key;
            if ($key === '_t' || !self::isLeaf($item)) {
                continue;
            }
            if ($key[0] === '_') {
                $code = self::leafCode($item);
                if ($code === 0 || $code === self::ARRAY_MOVE) {
                    $removed[(int) substr($key, 1)] = true;
                }
                if ($code === self::ARRAY_MOVE) {
                    if ((int) $item[1] === $newIndex) {
                        return (int) substr($key, 1);
                    }
                    $targets[] = (int) $item[1];
                }
            } elseif (count($item) === 1) {
                $targets[] = (int) $key;
            }
        }
        $remaining = $newIndex - count(array_filter($targets, static fn (int $t): bool => $t < $newIndex));
        for ($oldIndex = 0; ; $oldIndex++) {
            if (!isset($removed[$oldIndex])) {
                if ($remaining === 0) {
                    return $oldIndex;
                }
                $remaining--;
            }
        }
    }
}
