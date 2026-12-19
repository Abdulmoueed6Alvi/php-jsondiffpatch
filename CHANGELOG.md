# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow
[Semantic Versioning](https://semver.org/).

## [0.1.0] - 2026-12-19

### Added

- `DiffPatcher` with `diff`, `patch`, `unpatch` and `reverse`: a PHP port of
  jsondiffpatch 0.7.7. Deltas use jsondiffpatch's JSON format, key order included, so they
  can be exchanged with the JavaScript library in both directions.
- Array diffs with LCS, move detection, `objectHash` and `matchByPosition`.
- Options: `includeValueOnMove`, `propertyFilter`, `cloneDiffValues`, `omitRemovedValues`,
  and text diffs of long strings (`textDiff`, with the optional
  yetanotherape/diff-match-patch package).
- Works with `json_decode()` objects (stdClass) and with associative arrays.
- `JsonPatch::format()` to turn a delta into JSON Patch (RFC 6902) operations.
- `JsonDiffPatch::reviveDates()`, like jsondiffpatch's `dateReviver`.
- Fixes a jsondiffpatch bug: reversing an array delta with several inserted items before a
  changed item gave a wrong index, so `unpatch` failed. The index is computed directly here.
- Tests that run the same diffs in jsondiffpatch (Node.js) and compare every result.
