<?php

declare(strict_types=1);

namespace JsonDiffPatch\Tests;

use JsonDiffPatch\DiffContext;
use JsonDiffPatch\DiffPatcher;
use JsonDiffPatch\Formatters\JsonPatch;
use JsonDiffPatch\JsonDiffPatch;
use JsonDiffPatch\PatchException;
use PHPUnit\Framework\TestCase;

final class DiffPatcherTest extends TestCase
{
    private static function j(string $json): mixed
    {
        return json_decode($json, false, 512, JSON_THROW_ON_ERROR);
    }

    private static function enc(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public function testReadmeExample(): void
    {
        $left = self::j('{"name": "Ada", "langs": ["en", "fr"]}');
        $right = self::j('{"name": "Ada Lovelace", "langs": ["en", "fr", "it"]}');
        $delta = JsonDiffPatch::diff($left, $right);
        self::assertSame('{"name":["Ada","Ada Lovelace"],"langs":{"2":["it"],"_t":"a"}}', self::enc($delta));
        self::assertSame(self::enc($right), self::enc(JsonDiffPatch::patch(JsonDiffPatch::clone($left), $delta)));
        self::assertSame(self::enc($left), self::enc(JsonDiffPatch::unpatch(JsonDiffPatch::clone($right), $delta)));
        self::assertSame('{"name":["Ada Lovelace","Ada"],"langs":{"_t":"a","_2":["it",0,0]}}', self::enc(JsonDiffPatch::reverse($delta)));
    }

    public function testEqualValuesGiveNull(): void
    {
        self::assertNull(JsonDiffPatch::diff(self::j('{"a":[1,{"b":2}]}'), self::j('{"a":[1,{"b":2}]}')));
        self::assertNull(JsonDiffPatch::diff(1, 1.0));
        self::assertNull(JsonDiffPatch::diff('x', 'x'));
        self::assertSame(5, JsonDiffPatch::patch(5, null));
    }

    public function testScalarsAndTypes(): void
    {
        self::assertSame([1, '1'], JsonDiffPatch::diff(1, '1'));
        self::assertSame([null, 0], JsonDiffPatch::diff(null, 0));
        self::assertSame('[[],{}]', self::enc(JsonDiffPatch::diff([], new \stdClass())));
        self::assertSame('{"a":[1,0,0],"b":[2]}', self::enc(JsonDiffPatch::diff(self::j('{"a":1}'), self::j('{"b":2}'))));
    }

    public function testJavaScriptKeyOrder(): void
    {
        $delta = JsonDiffPatch::diff(self::j('{"b":1,"10":1,"a":1,"2":1}'), self::j('{"b":2,"10":2,"a":2,"2":2}'));
        self::assertSame('{"2":[1,2],"10":[1,2],"b":[1,2],"a":[1,2]}', self::enc($delta));
    }

    public function testArrayMovesWithObjectHash(): void
    {
        $dp = new DiffPatcher(objectHash: static fn ($o) => $o->id ?? null);
        $left = self::j('[{"id":1,"v":1},{"id":2,"v":2},{"id":3}]');
        $right = self::j('[{"id":3},{"id":1,"v":9}]');
        $delta = $dp->diff($left, $right);
        self::assertSame('{"1":{"v":[1,9]},"_t":"a","_1":[{"id":2,"v":2},0,0],"_2":["",0,3]}', self::enc($delta));
        self::assertSame(self::enc($right), self::enc($dp->patch(JsonDiffPatch::clone($left), $delta)));
        self::assertSame(self::enc($left), self::enc($dp->unpatch(JsonDiffPatch::clone($right), $delta)));
        $withValue = new DiffPatcher(objectHash: static fn ($o) => $o->id ?? null, includeValueOnMove: true);
        self::assertSame('[{"id":3},0,3]', self::enc($withValue->diff($left, $right)->_2));
    }

    public function testNoMoveDetection(): void
    {
        $delta = (new DiffPatcher(detectMove: false))->diff([1, 2, 3], [3, 1, 2]);
        self::assertSame('{"0":[3],"_t":"a","_2":[3,0,0]}', self::enc($delta));
    }

    public function testPropertyFilter(): void
    {
        $seen = [];
        $dp = new DiffPatcher(propertyFilter: static function (string $name, DiffContext $context) use (&$seen): bool {
            $seen[] = $name;
            return $name !== 'secret';
        });
        $delta = $dp->diff(self::j('{"a":1,"secret":1}'), self::j('{"a":2,"secret":2,"b":3}'));
        self::assertSame('{"a":[1,2],"b":[3]}', self::enc($delta));
        self::assertSame(['a', 'secret', 'b'], $seen);
    }

    public function testOmitRemovedValues(): void
    {
        $dp = new DiffPatcher(omitRemovedValues: true);
        $delta = $dp->diff(self::j('{"a":"long old value","b":[1,2]}'), self::j('{"a":"new","b":[1]}'));
        self::assertSame('{"a":[0,"new"],"b":{"_t":"a","_1":[0,0,0]}}', self::enc($delta));
        self::assertSame('{"a":"new","b":[1]}', self::enc($dp->patch(self::j('{"a":"long old value","b":[1,2]}'), $delta)));
    }

    public function testCloneDiffValues(): void
    {
        $right = self::j('{"a":{"x":1}}');
        $delta = (new DiffPatcher(cloneDiffValues: true))->diff(new \stdClass(), $right);
        $right->a->x = 2;
        self::assertSame('{"a":[{"x":1}]}', self::enc($delta));
    }

    public function testAssociativeArraysWork(): void
    {
        $left = json_decode('{"user":{"name":"Ada","tags":["a","b"]},"n":1}', true);
        $right = json_decode('{"user":{"name":"Ada L","tags":["b","a"]},"n":1}', true);
        $delta = JsonDiffPatch::diff($left, $right);
        self::assertSame('{"user":{"name":["Ada","Ada L"],"tags":{"_t":"a","_1":["",0,3]}}}', self::enc($delta));
        self::assertSame($right, JsonDiffPatch::patch($left, $delta));
        self::assertSame($left, JsonDiffPatch::unpatch($right, $delta));
        // deltas decoded as associative arrays apply too
        $assocDelta = json_decode(self::enc($delta), true);
        self::assertSame($right, JsonDiffPatch::patch($left, $assocDelta));
        self::assertSame(self::enc(JsonDiffPatch::reverse($delta)), self::enc(JsonDiffPatch::reverse($assocDelta)));
    }

    public function testDeltaFromJavaScriptJsonApplies(): void
    {
        $left = self::j('{"items":[{"id":1},{"id":2},{"id":3}],"title":"x"}');
        // what jsondiffpatch (objectHash by id) gives for [1, 2, 3] -> [3, 1], plus two property changes
        $delta = self::j('{"items":{"_t":"a","_1":[{"id":2},0,0],"_2":["",0,3]},"title":["x","y"],"new":[true]}');
        $patched = JsonDiffPatch::patch(JsonDiffPatch::clone($left), $delta);
        self::assertSame('{"items":[{"id":3},{"id":1}],"title":"y","new":true}', self::enc($patched));
        self::assertSame(self::enc($left), self::enc(JsonDiffPatch::unpatch($patched, $delta)));
    }

    public function testPatchErrors(): void
    {
        $this->expectException(PatchException::class);
        JsonDiffPatch::patch([1, 2], self::j('{"_t":"a","1":[1,2,3,4]}'));
    }

    public function testArrayDeltaOnNonArrayFails(): void
    {
        $this->expectException(PatchException::class);
        JsonDiffPatch::patch(self::j('{"a":1}'), self::j('{"_t":"a","0":[1]}'));
    }

    public function testUnknownDeltaTypeFails(): void
    {
        $this->expectException(PatchException::class);
        JsonDiffPatch::patch(self::j('{"a":1}'), self::j('{"_t":"x"}'));
    }

    public function testDates(): void
    {
        $a = new \DateTimeImmutable('2024-05-01T10:00:00Z');
        $b = new \DateTimeImmutable('2024-05-01T10:00:00Z');
        self::assertNull(JsonDiffPatch::diff(['d' => $a], ['d' => $b]));
        $c = new \DateTimeImmutable('2024-05-02T10:00:00Z');
        self::assertSame([$a, $c], JsonDiffPatch::diff($a, $c));
        $revived = JsonDiffPatch::reviveDates(self::j('{"at":"2024-05-01T10:30:00.250Z","n":"hello"}'));
        self::assertInstanceOf(\DateTimeImmutable::class, $revived->at);
        self::assertSame('2024-05-01 10:30:00.250', $revived->at->format('Y-m-d H:i:s.v'));
        self::assertSame('hello', $revived->n);
    }

    public function testJsonPatchFormatter(): void
    {
        $ops = JsonPatch::format(JsonDiffPatch::diff(self::j('{"a":1,"tags":["x"],"a/b":1}'), self::j('{"a":2,"tags":["x","y"]}')));
        self::assertSame(
            '[{"op":"replace","path":"/a","value":2},{"op":"add","path":"/tags/1","value":"y"},{"op":"remove","path":"/a~1b"}]',
            self::enc($ops),
        );
        $moves = JsonPatch::format(JsonDiffPatch::diff([1, 2, 3, 4, 5], [5, 1, 2, 3, 4]));
        self::assertSame('[{"op":"move","from":"/4","path":"/0"}]', self::enc($moves));
    }

    public function testTextDiffs(): void
    {
        if (!class_exists(\DiffMatchPatch\DiffMatchPatch::class)) {
            self::markTestSkipped('yetanotherape/diff-match-patch is not installed');
        }
        $dp = new DiffPatcher(textDiff: true);
        $long = str_repeat('The quick brown fox jumps over the lazy dog. ', 3);
        $changed = str_replace('lazy', 'sleepy', $long);
        $delta = $dp->diff($long, $changed);
        self::assertSame(DiffPatcher::TEXT_DIFF, $delta[2]);
        self::assertSame($changed, $dp->patch($long, $delta));
        self::assertSame($long, $dp->unpatch($changed, $delta));
        self::assertSame(['short', 'shorter'], $dp->diff('short', 'shorter'));
    }
}
