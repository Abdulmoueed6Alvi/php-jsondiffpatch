<?php

declare(strict_types=1);

namespace JsonDiffPatch;

/**
 * Longest common subsequence, as jsondiffpatch computes it (same tie breaking).
 *
 * @internal
 */
final class Lcs
{
    /**
     * @param list<mixed> $array1
     * @param list<mixed> $array2
     * @param callable(list<mixed>, list<mixed>, int, int): bool $match
     * @return array{0: list<int>, 1: list<int>} the matched indices in each array
     */
    public static function get(array $array1, array $array2, callable $match): array
    {
        $len1 = count($array1);
        $len2 = count($array2);
        $matrix = array_fill(0, $len1 + 1, array_fill(0, $len2 + 1, 0));
        for ($x = 1; $x <= $len1; $x++) {
            for ($y = 1; $y <= $len2; $y++) {
                if ($match($array1, $array2, $x - 1, $y - 1)) {
                    $matrix[$x][$y] = $matrix[$x - 1][$y - 1] + 1;
                } else {
                    $matrix[$x][$y] = max($matrix[$x - 1][$y], $matrix[$x][$y - 1]);
                }
            }
        }
        $indices1 = [];
        $indices2 = [];
        $i1 = $len1;
        $i2 = $len2;
        while ($i1 !== 0 && $i2 !== 0) {
            if ($match($array1, $array2, $i1 - 1, $i2 - 1)) {
                $indices1[] = $i1 - 1;
                $indices2[] = $i2 - 1;
                $i1--;
                $i2--;
            } elseif ($matrix[$i1][$i2 - 1] > $matrix[$i1 - 1][$i2]) {
                $i2--;
            } else {
                $i1--;
            }
        }
        return [array_reverse($indices1), array_reverse($indices2)];
    }
}
