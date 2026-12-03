# Testing

The standalone runner uses a real Guzzle PSR-17 factory by default. It executes the portable writable storage contract from the installed core package, then tests input stream ownership, size-limit failures, tree copying/moving and 500 seeded binary content round trips.

Until the dependency releases exist, CI explicitly checks out the core and StreamReader at reviewed commit IDs. It uses path repositories with declared development versions in the root fixture only; it does not mark development code as a stable release. The production manifest continues to require the intended stable version ranges. No registry-only installation has been verified by this fixture.

To reproduce CI locally, use the checkout IDs and commands in [ci.yml](../.github/workflows/ci.yml), or install a compatible stable dependency set once available. Run `composer test` afterwards. `composer analyse` is a separate PHPStan entry point; no static-analysis result is asserted here.

For controlled offline runs, the runner accepts an explicit autoloader and test-only stream factory through environment variables. These are fixture switches, not production configuration. Offline test doubles are not evidence of compatibility with the actual Guzzle package.

The new metadata/transfer runner includes the original standalone suite (3043 checks) and 42 additional checks with a deterministic PSR-20 clock, conditional stream writes, isolated stores, timestamp copy/move semantics and injected clock failure. This was executed on PHP 8.4.24/Linux with the offline native fixture and a local declaration of the PSR-20 interface; the real Composer dependency and Guzzle path are verified separately by CI.

`tests/tree-transfer.php` includes the preceding runners and adds 44 assertions for directory metadata, stable source/destination import, byte and entry budgets, root/alias rejection, and a reentrant clock callback creating a competing destination before publication. PHP 8.4.24/Linux offline results: 3129 total checks passed with the native test stream factory and local PSR declarations. New-revision PHP 8.5 and Composer/Guzzle checks are separate CI evidence.

The temporary-resource suite runs the existing regression runners plus the core portable lifecycle contract, exclusive directory creation and a reentrant clock collision. The pinned core fixture contains the new optional exclusive-creation interface. New-revision results are reported by CI.

`tests/timestamps.php` includes the earlier runners and exercises the portable timestamp contract with and without a PSR-20 clock, root timestamps, microseconds, pre-epoch values, creation-time preservation, copy/move semantics, explicit access-time retention, invalidation of unknown modification time, and accurate size after writes. Results are reported by CI.

The stream-failure runner exercises unreadable and non-seekable streams, nonzero starting offsets, factory and stream method failures, simultaneous validation and close failure, and caller ownership on write failures. The new read-cleanup regression failed against the previous implementation before correction; targeted mutations cover the cleanup and admission guards.

The automatic operator audit exposed exact-limit and iterator-termination gaps. The boundary fixture verifies empty and minimal content, negative ranges, exact and zero byte limits, and bounded iterator exhaustion before any unbounded collection. It also checks native same-path transfer refusal and metadata of a newly created untouched directory. The clockless all-null metadata allocation guard is a potential equivalent mutation at the public API level; it is retained for resource efficiency, not artificially excluded from the raw score. Runtime-error outcomes are reported separately from explicit test rejection and timeouts.

The independent `store-invariants.php` suite checks public outcomes and complete namespace snapshots after successes and rejected operations, including empty files, numeric names, wrong entry kinds, conditional writes, subtree transfers, import budgets and clocked metadata. Unexpected native errors are captured as failed operation-specific assertions with their type and message, not treated as successful contract outcomes.

The audit integration fixture pins Core `65a22d110db338eef8569e6c23808d3a22b7b113` for the deterministic UTF-8 glob behavior and updated verification tools. Production dependency ranges are unchanged.

The remaining surviving `touchDirectory` guard mutation allocates all-null directory metadata instead of omitting it when no clock or previous metadata exists. Both return equivalent public metadata under those conditions. The guard is retained for resource efficiency; no mutation is excluded from the raw score.

Additional fault injection verifies a seekable wrapper that silently ignores rewind, a seekable wrapper whose position query fails, and simultaneous position verification and close failure. The post-rewind check is enforced by a dedicated targeted mutation; it does not modify the stored file.

Run 46915411595 verified the post-rewind validation on PHP 8.4 and 8.5, including 57 stream-failure assertions, maximum-level PHPStan and all 13 targeted mutation probes. Line coverage was 269/271 (99.26%).

The core fixture now includes per-part type, nonempty string, line/chunk and cumulative byte-budget verification in `FileIterator`, together with directory cursor lifecycle regressions. All production dependency constraints remain unchanged.

Core integration fixture includes whole-path validation, equivalent join admission and inline iterator checks. The production constraints are unchanged; CI exercises the same Memory behavior against the optimized Core revision.

The logical quota audit exercises replacement, append, copy/move, recursive deletion, stream ownership, and reentrant import publication. Run 47203502511 detected 86 of 88 generated operator mutations; the quota comparison survivor (> versus >=) exposed a missing exact-remaining-capacity import assertion. The follow-up tests exact capacity and zero-byte imports. The older clockless touchDirectory allocation guard remains a candidate equivalent mutation at the public metadata boundary, not a silently excluded mutant.

Memory tree removal and recursive creation use reverse indexing over the existing packed plan instead of allocating reversed arrays. Removal derives the parent key from validated internal rooted keys, never bypassing validation of public addresses or transfer targets. Differential cases compare namespace, insertion order, content, metadata and exceptions to the frozen former store across numeric/Unicode names, move/copy/delete and exact quota reuse. The paired tree benchmark builds 20,000 files outside timing, measures move/delete, checks stale indexes and full quota reuse and reports PHP peak allocation above the baseline.

Paired run 47217740158 measured 20,000-file tree deletion at 32.325 -> 5.153 ms and tree move at 67.417 -> 40.833 ms (seven samples). Additional peak PHP allocation in deletion fell from 1,057,240 to 528,632 bytes; move peak remained 10,415,520 bytes. The current fixture pins Core 8c77458208b199a03f985f2a8945cfa30901473e for integration verification. No stable dependency constraint was changed.

Transfer and import materialize parallel packed columns instead of a separate PHP array per entry. They preserve the original preparation order, full path/parent checks, frozen contents/metadata, late import destination/quota admission and parent-before-child publication. The existing previous-store differential now compares all timestamps and includes derived-path failure, exact and exceeded import budgets, collisions and quota reuse. The new benchmark compares the immediately preceding store against the current store on 20,000-file move/copy/import, checking order, content, source state and quota accounting after each timed sample.

Paired run 47222576947 measured packed plans at 31.715 -> 30.749 ms (move), 29.653 -> 28.593 ms (copy), and 88.310 -> 85.311 ms (import). The respective additional peak PHP bytes fell from 10,415,600 to 7,680,376 for move/copy, and from 21,376,384 to 18,112,616 for import. All 123 invariant checks, 18 targeted mutations and both PHP versions passed. Pin Core 1099fdc6035635d9eddffb07f539b1eda9f1194b for the next integration verification; stable Composer constraints remain unchanged.

Packed transfer/import plans now reuse the most recent rooted parent key for consecutive siblings. Each target and its parent still undergoes the original validation; only duplicate internal string allocation is avoided. The reuse variables are local to the operation, and source callbacks, clock sampling, quota checks and publication order are unchanged. Additional parent-group differential checks cover root, numeric and Unicode transitions across import, copy, move, deletion and quota reuse. The plan benchmark retains the tuple and immediately preceding packed implementations and rotates three variants across seven samples.

Run 47226210689 confirmed the parent-key reuse experiment: relative to the preceding packed plan, additional peak allocation fell from 7,680,376 to 6,880,464 bytes in move/copy, and from 18,112,616 to 17,312,704 in import. Medians were 41.597 -> 40.464 ms (move), 39.610 -> 38.566 ms (copy) and 120.493 -> 114.467 ms (import). The 131 invariant checks, 20 targeted mutants and PHPStan MAX passed on PHP 8.4/8.5. Pin Core 56e73031b7adb25441d19c914e9ed61ec1a94b88 for integration verification; no release dependency range has changed.
