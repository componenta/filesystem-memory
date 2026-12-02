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

Not durable, shared between workers, or suitable as production object storage. All content resides in process memory; read and write size budgets do not constitute a global storage quota. Use the adapter for development and contract verification. Other adapters must be tested independently.

## Development

Use the explicit pinned dependency fixture described in [Testing](docs/testing.md) until stable dependency releases are verified. Run `composer test`; CI exercises PHP 8.4/8.5 with the actual Guzzle stream factory.

Storage instances have a single process-local identity. Cloning and PHP serialization/deserialization are prohibited; serializing a bound file or directory handle also fails rather than implicitly persisting the entire storage contents. Create a new storage instance for isolation.

## Conditional stream writes and timestamps

`MemoryFile` implements `ConditionalStreamWritableFileInterface`. The existence condition is enforced after complete input consumption, at the synchronous store mutation; the input may be consumed on a conflict. `FileTransfer` from the core can transfer content to/from other capable storage adapters.

```php
$storage = new MemoryFilesystem($streamFactory, $clock); // PSR-20 ClockInterface
$file = $storage->file('example.txt');
$file->write('data');
$metadata = $file->metadata();
```

An optional PSR-20 clock enables logical creation and modification timestamps. Without it, timestamp values are null. Creation time is retained by replacement/append; successful writes use the sampled clock for modification time. Copies receive new timestamps, same-storage moves preserve them, and deletions discard them. Access time is not tracked. Clock sampling happens before mutable store state is observed; clock failures do not apply the requested mutation. Observations are immutable and normalized to UTC. The clock contract allows a fixed test clock or Componenta Clock without requiring DI or configuration packages.
