<?php

declare(strict_types=1);

namespace JsonDiffPatch\Formatters;

/**
 * Turn array position deltas into a sequence of single moves (for JSON Patch).
 *
 * @internal
 */
final class Moves
{
    /**
     * @param list<array{from: int, to: int}> $indexDelta
     * @return list<array{from: int, to: int}>
     */
    public static function fromPositionDeltas(array $indexDelta): array
    {
        $ops = [];
        $pending = $indexDelta;
        $extraCount = 0;
        while ($pending !== []) {
            [$next, $extra] = self::pickNextMove($pending);
            if ($next['from'] !== $next['to']) {
                $ops[] = ['from' => $next['from'], 'to' => $next['to']];
                foreach ($pending as &$delta) {
                    if ($next['from'] === $delta['from']) {
                        throw new \LogicException('trying to move the same item twice');
                    }
                    if ($next['from'] < $delta['from']) {
                        $delta['from']--;
                    }
                    if ($next['to'] <= $delta['from']) {
                        $delta['from']++;
                    }
                }
                unset($delta);
            }
            if ($extra !== null) {
                if (++$extraCount > 100) {
                    throw new \LogicException('failed to apply all array moves');
                }
                $pending[] = $extra;
            }
        }
        return $ops;
    }

    /**
     * @param list<array{from: int, to: int}> $deltas
     * @return array{0: array{from: int, to: int}, 1: ?array{from: int, to: int}}
     */
    private static function pickNextMove(array &$deltas): array
    {
        if (count($deltas) === 1) {
            return [array_shift($deltas), null];
        }
        $leftmostToI = -1;
        $rightmostToI = -1;
        foreach ($deltas as $i => $move) {
            if ($leftmostToI < 0 || $move['to'] < $deltas[$leftmostToI]['to']) {
                $leftmostToI = $i;
            }
            if ($rightmostToI < 0 || $move['to'] > $deltas[$rightmostToI]['to']) {
                $rightmostToI = $i;
            }
        }
        $leftmostFromI = -1;
        $rightmostFromI = -1;
        foreach ($deltas as $i => $move) {
            if ($i !== $leftmostToI && ($leftmostFromI < 0 || $move['from'] < $deltas[$leftmostFromI]['from'])) {
                $leftmostFromI = $i;
            }
            if ($i !== $rightmostToI && ($rightmostFromI < 0 || $move['from'] > $deltas[$rightmostFromI]['from'])) {
                $rightmostFromI = $i;
            }
        }
        $leftmostTo = $deltas[$leftmostToI];
        $rightmostTo = $deltas[$rightmostToI];
        if ($leftmostFromI < 0
            || $leftmostTo['to'] < $deltas[$leftmostFromI]['from']
            || ($leftmostTo['to'] < $leftmostTo['from'] && $leftmostTo['to'] === $deltas[$leftmostFromI]['from'])) {
            return [self::take($deltas, $leftmostToI), null];
        }
        if ($rightmostFromI < 0
            || $rightmostTo['to'] > $deltas[$rightmostFromI]['from']
            || ($rightmostTo['to'] > $rightmostTo['from'] && $rightmostTo['to'] === $deltas[$rightmostFromI]['from'])) {
            return [self::take($deltas, $rightmostToI), null];
        }
        $move = self::take($deltas, $leftmostFromI);
        $futureShift = 0;
        foreach ($deltas as $m) {
            $futureShift += ($m['to'] < $move['to'] ? -1 : 0) + ($m['from'] < $move['to'] ? 1 : 0);
        }
        $correctedTo = $move['to'] + $futureShift;
        return [['from' => $move['from'], 'to' => $correctedTo], ['from' => $correctedTo, 'to' => $move['to']]];
    }

    /** @param list<array{from: int, to: int}> $deltas */
    private static function take(array &$deltas, int $index): array
    {
        $item = $deltas[$index];
        array_splice($deltas, $index, 1);
        return $item;
    }
}
