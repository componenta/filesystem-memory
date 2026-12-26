# Componenta Filesystem Memory

Process-local, indexed-tree reference adapter for `componenta/filesystem`. Requires PHP 8.4+, a PSR-17 `StreamFactoryInterface` and `componenta/stream-reader` for consuming caller-owned input streams.

```php
use Componenta\Filesystem\Memory\MemoryFilesystem;
use GuzzleHttp\Psr7\HttpFactory;

$storage = new MemoryFilesystem(new HttpFactory());
$file = $storage->file('example.txt');
$file->write("a\nb");
foreach ($file as $line) {
    // Includes original LF terminators.
}
```

Create parent directories explicitly. Files and directories share one logical namespace; a path cannot simultaneously identify both. Copies and moves are same-storage and fail when the destination exists. The root is not deletable or movable. `writeStream()` consumes from the current input position, never closes the input, and only updates storage after successful complete consumption. `readStream()` creates a separate stream over the content at read time. File iteration uses in-memory byte slices, not a cache of previously yielded values.

Not durable, shared between workers, or suitable as production object storage. All content resides in process memory. The optional logical byte quota described below is not a bound on PHP process memory. Use the adapter for development and contract verification. Other adapters must be tested independently.

## Development

CI exercises PHP 8.4 and 8.5 with published Filesystem and Stream Reader archives and the Guzzle stream factory. To run the shared development tools locally, prepare the pinned fixture in [Testing](docs/testing.md), then run `composer test`.

Storage instances have a single process-local identity. Cloning and PHP serialization/deserialization are prohibited; serializing a bound file or directory handle also fails rather than implicitly persisting the entire storage contents. Create a new storage instance for isolation.

## Conditional stream writes and timestamps

`MemoryFile` implements `ConditionalStreamWritableFileInterface`. The existence condition is enforced after complete input consumption, at the synchronous store mutation; the input may be consumed on a conflict. `FileTransfer` from the core can transfer content to/from other capable storage adapters.

```php
$storage = new MemoryFilesystem($streamFactory, $clock); // PSR-20 ClockInterface
$file = $storage->file('example.txt');
$file->write('data');
$metadata = $file->metadata();
```

An optional PSR-20 clock enables logical creation and modification timestamps. Without it, timestamp values are null. Creation time is retained by replacement/append; successful writes use the sampled clock for modification time. Copies receive new timestamps, same-storage moves preserve them, and deletions discard them. Access time is not tracked. Clock sampling happens before mutable store state is observed; clock failures do not apply the requested mutation. Each sample is validated and copied into a base DateTimeImmutable, so even malformed date subclasses are rejected before committing changes. Invalid samples are rejected even if the operation would otherwise be a no-op. Observations are immutable and normalized to UTC. The clock contract allows a fixed test clock or Componenta Clock without requiring DI or configuration packages.

## Directory import and metadata

`MemoryDirectory` implements `TreeImportableDirectoryInterface` and `DirectoryMetadataProviderInterface`. Portable directory imports prepare all data in memory, then validate the destination again and publish without running source or clock callbacks during the commit. The entry and total content-byte budgets are optional; they do not limit all memory overhead. Portable transfers between handles of the same memory store are refused; use native same-store operations instead.

With a PSR-20 clock, root creation is sampled during storage construction. Directories receive creation and modification times, and their modification time changes when direct child names are added or removed. File-content replacement does not update the parent's logical timestamp. Native moves preserve moved directory metadata while updating affected parents; copies and imports receive new timestamps. All clock-enabled mutations may sample the clock before checking state, including some no-ops. Access times remain unavailable; without a clock all directory timestamps are null.

## Temporary resources

`MemoryDirectory` supports exclusive non-recursive creation through `createExclusive()`. It checks the complete namespace (including files at the address), and samples the optional clock before inspecting mutable state. `TemporaryResource::createFile($parent)` and `TemporaryResource::createDirectory($parent)` allocate ordinary logical entries with explicit close/release semantics. No destructor or expiry removes entries. Keep the allocated path and its ancestors under exclusive application control until cleanup or release. See the core temporary-resource contract.

## Explicit timestamp updates

File and directory handles implement `TimestampWritableEntryInterface`. `setTimestamps($modifiedAt, $accessedAt)` modifies only existing entries, preserves their creation time, and does not consult the clock. Dates retain microsecond precision and are normalized to UTC. Reads do not automatically update access time. Ordinary writes or namespace changes update the relevant modification timestamp using the configured clock, or invalidate it to null when no clock is available. An explicitly assigned access timestamp is retained until deletion, including content replacement and same-storage moves; copies/imports receive new metadata rather than preserving timestamps. Explicit updates work even without a clock, and later writes still report the current size.

Conditional file creation now classifies a supported directory at the exact destination as an occupied-target collision (`EntryAlreadyExistsException`), including stream writes. Wrong-kind parents and non-Create file writes still report their ordinary type errors.

`composer coverage` measures executable-line coverage with Xdebug and the pinned Core development fixture in `.ci/filesystem`. CI reports PHP 8.4 line coverage as a downloadable artifact, including per-file uncovered lines; ordinary tests and PHPStan continue on PHP 8.4/8.5. Normally terminating PHP script workers are included, but killed workers and `php -r` invocations cannot supply records through the prepend hook. This is not branch or mutation coverage.

`composer mutate:targeted` runs the selected behavioral mutation manifest using the pinned Core tool. It tests a private copy, verifies the baseline and syntax, and reports survived, invalid and inconclusive mutations separately. This is a targeted regression sensitivity check, not an exhaustive automatic mutation score.

Memory validates factory-created streams before handing ownership to the caller. Failed validation closes the stream once; if that cleanup also fails, the shared `ReadCleanupException` preserves the primary failure and cleanup failure. Input streams passed to writes remain caller-owned on failure.

`composer mutate:automatic` followed by `composer mutate:report` runs the shared Core automatic operator audit over all supported operator occurrences in this adapter's `src/`. Tests are not excluded based on coverage. The conservative kill ratio is restricted to the declared operator families and retains inconclusive outcomes; it is not a general MSI. The pinned development fixture includes the mutation tools. The ordinary CI gate still uses the targeted mutation manifest; the automatic audit is exercised on its dedicated audit branch.

For a seekable factory-created read stream, Memory rewinds and then verifies `tell() === 0`; for a non-seekable stream, it checks the initial position directly. Both paths reject an unconfirmed start position before transferring ownership.

## Optional logical content quota

Pass `maxStoredBytes: 1048576` to `MemoryFilesystem` to cap the total logical byte lengths of stored files. The default `null` preserves unlimited behavior; zero permits only empty files. Negative quotas are invalid. Replacements reuse the previous file's capacity, appends charge added bytes, copies charge all copied contents even when PHP shares string allocations, moves do not change usage, and deletion releases removed content. Directory imports take the minimum of the explicit byte budget and total quota, then recheck available capacity after source/clock callbacks before publication. Stream input is additionally capped by the absolute quota but remains caller-owned. Exceeded quotas raise `SizeLimitExceededException` without partially publishing the requested mutation. Directories, path indexes, metadata, open streams, staging/read buffers, and PHP allocator overhead are not accounted; this is a logical quota, not an actual memory limit or an entry-count limit. The store is still process-local.
