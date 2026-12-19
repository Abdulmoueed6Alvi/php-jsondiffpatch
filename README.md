# php-jsondiffpatch

Diff and patch JSON in PHP, with array move detection. **Deltas are compatible with
[jsondiffpatch](https://github.com/benjamine/jsondiffpatch)**, the JavaScript library, so a
PHP backend and a JavaScript frontend can create, apply, reverse and display the same deltas.

It is a port of jsondiffpatch 0.7.7. The test suite runs the same diffs in jsondiffpatch and
checks that both give the same delta (down to the order of keys in the JSON), the same patch,
unpatch and reverse results, and the same JSON Patch output.

## Install

```bash
composer require abdulmoueed6alvi/jsondiffpatch
```

PHP 8.1 or newer. For text diffs of long strings, also
`composer require yetanotherape/diff-match-patch`.

## Quick start

```php
use JsonDiffPatch\JsonDiffPatch;

$left  = json_decode('{"name": "Ada", "langs": ["en", "fr"]}');
$right = json_decode('{"name": "Ada Lovelace", "langs": ["en", "fr", "it"]}');

$delta = JsonDiffPatch::diff($left, $right);
echo json_encode($delta);
// {"name":["Ada","Ada Lovelace"],"langs":{"2":["it"],"_t":"a"}}

$patched  = JsonDiffPatch::patch(JsonDiffPatch::clone($left), $delta);   // == $right
$restored = JsonDiffPatch::unpatch(JsonDiffPatch::clone($right), $delta); // == $left
$undo     = JsonDiffPatch::reverse($delta);
```

`diff()` returns `null` when nothing changed. Like jsondiffpatch, `patch()` changes the
objects it is given; pass a `clone()` to keep the original, and always use the return value
(PHP arrays are copied, not shared).

Decode JSON with `json_decode($json)` (objects as `stdClass`) so that `{}` and `[]` stay
different. Associative arrays (`json_decode($json, true)`) work too, for documents and for
deltas.

## Why

- **Audit logs and history**: store the delta of every change, show it in the browser with
  jsondiffpatch's HTML formatter, and undo it with `unpatch`.
- **Syncing**: send small deltas between a JavaScript client and a PHP server instead of whole
  documents.
- **Moves, not delete + insert**: with `objectHash`, reordered or edited items in lists are
  matched by their id.

## Arrays of objects

```php
use JsonDiffPatch\DiffPatcher;

$differ = new DiffPatcher(objectHash: fn ($item) => $item->id ?? null);

$delta = $differ->diff(
    json_decode('[{"id":1,"v":1},{"id":2,"v":2},{"id":3}]'),
    json_decode('[{"id":3},{"id":1,"v":9}]'),
);
echo json_encode($delta);
// {"1":{"v":[1,9]},"_t":"a","_1":[{"id":2,"v":2},0,0],"_2":["",0,3]}
```

Without `objectHash`, objects in arrays are matched by position (decided per array, as in
jsondiffpatch), and other values by equality.

## Options

All are named arguments of `new DiffPatcher(...)` (or `JsonDiffPatch::create(...)`):

| Option | jsondiffpatch | Meaning |
| --- | --- | --- |
| `objectHash` | `objectHash` | `fn ($item, int $index)` returning an id for array items, or null |
| `matchByPosition` | `matchByPosition` | match array objects by position when there is no hash |
| `detectMove` | `arrays.detectMove` | detect moved array items (default true) |
| `includeValueOnMove` | `arrays.includeValueOnMove` | keep the moved value in the delta |
| `textDiff`, `textDiffMinLength` | `textDiff.diffMatchPatch`, `textDiff.minLength` | character diffs for strings of 60+ characters |
| `propertyFilter` | `propertyFilter` | `fn (string $name, DiffContext $context): bool`; false skips the property |
| `cloneDiffValues` | `cloneDiffValues` | copy values put in the delta (true, or a callable) |
| `omitRemovedValues` | `omitRemovedValues` | smaller deltas without old values (they can't be reversed) |

## JSON Patch (RFC 6902)

```php
use JsonDiffPatch\Formatters\JsonPatch;

echo json_encode(JsonPatch::format($delta), JSON_UNESCAPED_SLASHES);
// [{"op":"replace","path":"/name","value":"Ada Lovelace"},{"op":"add","path":"/langs/2","value":"it"}]
```

## The delta format

The same as jsondiffpatch's:

| Change | Delta |
| --- | --- |
| added | `[newValue]` |
| modified | `[oldValue, newValue]` |
| deleted | `[oldValue, 0, 0]` |
| object | `{"prop": delta, ...}` |
| array | `{"_t": "a", "index": delta, "_oldIndex": [oldValue, 0, 0], "_oldIndex": ["", newIndex, 3]}` |
| text diff | `[unidiffText, 0, 2]` |

Deltas come back as PHP values ready for `json_encode()`: lists for single changes and
`stdClass` objects for objects and arrays.

## Differences from jsondiffpatch

- jsondiffpatch can compute a wrong index when it reverses an array delta with several
  inserted items before a changed item, and its `unpatch` then fails. This library computes
  that index directly, so `unpatch` works; the deltas themselves are the same.
- PHP arrays have no identity, so two separate arrays are never "the same object" the way two
  references to one JavaScript array are. For JSON input this makes no difference.
- Text diffs count characters as JavaScript does for text inside the Basic Multilingual Plane;
  text with emoji or other characters outside it can give a different (still valid) text delta.

## Development

```bash
composer install
(cd tests/js && npm install)   # jsondiffpatch, for the compatibility tests
vendor/bin/phpunit
```

The compatibility tests are skipped without Node.js; set `JSONDIFFPATCH_REQUIRE_JS=1` to make
them required, as CI does. Without Composer, `php tests/mini-phpunit.php` runs the same tests
with a small built-in runner.

## License

MIT. See [LICENSE](LICENSE). Copyright 2026 Abdul Moueed Alvi. Port of jsondiffpatch,
Copyright (c) 2018 Benjamin Eidelman.
