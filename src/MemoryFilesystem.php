<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Memory;

use Componenta\Filesystem\{DirectoryEntrySourceInterface, DirectoryIterator, FilesystemEntryInterface, StoragePath, WritableFilesystemInterface};
use Componenta\Filesystem\Exception\InvalidOperationException;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Clock\ClockInterface;

/** Process-local reference implementation; not a shared or durable store. */
final class MemoryFilesystem implements WritableFilesystemInterface, DirectoryEntrySourceInterface
{
    public MemoryDirectory $root { get => $this->directory(); }
    private readonly MemoryStore $store;

    public function __construct(
        private readonly StreamFactoryInterface $streams,
        ?ClockInterface $clock = null,
        public readonly ?int $maxStoredBytes = null,
    ) {
        $this->store = new MemoryStore($clock, $maxStoredBytes);
    }

    // A storage object identifies one mutable process-local backend. Do not copy or persist it implicitly.
    private function __clone() {}

    /** @return never */
    public function __serialize(): array
    {
        throw new InvalidOperationException('Memory storage cannot be serialized.');
    }

    /** @param array<mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new InvalidOperationException('Memory storage cannot be unserialized.');
    }

    public function file(StoragePath|string $path): MemoryFile
    {
        return new MemoryFile($this, $this->store, self::path($path), $this->streams);
    }

    public function directory(StoragePath|string $path = ''): MemoryDirectory
    {
        return new MemoryDirectory($this, $this->store, self::path($path));
    }

    /** @return iterable<FilesystemEntryInterface> */
    public function entries(StoragePath $path): iterable
    {
        foreach ($this->store->children($path) as [$child, $directory]) {
            yield $directory ? $this->directory($child) : $this->file($child);
        }
    }

    /** @return DirectoryIterator<FilesystemEntryInterface> */
    public function iteratorFor(StoragePath $path): DirectoryIterator
    {
        return new DirectoryIterator($this, $path);
    }

    private static function path(StoragePath|string $path): StoragePath
    {
        return is_string($path) ? new StoragePath($path) : $path;
    }
}
