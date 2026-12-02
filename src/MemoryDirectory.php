<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Memory;

use Componenta\Filesystem\{CopyableDirectoryInterface, DirectoryInterface, DirectoryIterator, DirectoryMetadata, DirectoryMetadataProviderInterface, ExclusiveCreatableDirectoryInterface, MovableDirectoryInterface, RecursiveDeletableDirectoryInterface, StoragePath, TimestampWritableEntryInterface, TreeImportableDirectoryInterface, WritableDirectoryInterface};

final class MemoryDirectory implements DirectoryMetadataProviderInterface, TreeImportableDirectoryInterface, WritableDirectoryInterface, ExclusiveCreatableDirectoryInterface, RecursiveDeletableDirectoryInterface, CopyableDirectoryInterface, MovableDirectoryInterface, TimestampWritableEntryInterface
{
    public string $name { get => $this->path->basename; }
    public ?self $parent { get => $this->path->parent === null ? null : $this->filesystem->directory($this->path->parent); }

    /** @internal Obtain handles from MemoryFilesystem. */
    public function __construct(private readonly MemoryFilesystem $filesystem, private readonly MemoryStore $store, public readonly StoragePath $path) {}
    public function exists(): bool { return $this->store->exists($this->path, true); }
    public function file(string $name): MemoryFile { return $this->filesystem->file($this->path->join($name)); }
    public function directory(string $name): self { return $this->filesystem->directory($this->path->join($name)); }
    /** @return DirectoryIterator<\Componenta\Filesystem\FilesystemEntryInterface> */
    public function getIterator(): DirectoryIterator { return $this->filesystem->iteratorFor($this->path); }
    public function metadata(): DirectoryMetadata { return $this->store->directoryMetadata($this->path); }
    public function setTimestamps(\DateTimeImmutable $modifiedAt, \DateTimeImmutable $accessedAt): void
    {
        $this->store->setTimestamps($this->path, true, $modifiedAt, $accessedAt);
    }
    public function importFrom(DirectoryInterface $source, ?int $maxEntries = null, ?int $maxBytes = null): void
    {
        if ($source instanceof self && $source->store === $this->store) {
            throw new \Componenta\Filesystem\Exception\InvalidOperationException('Use native directory operations within one memory storage.');
        }
        $this->store->importTree($source, $this->path, $maxEntries, $maxBytes);
    }
    public function create(bool $recursive = false): void { $this->store->createDirectory($this->path, $recursive); }
    public function createExclusive(): void { $this->store->createDirectoryExclusive($this->path); }
    public function delete(): void { $this->store->delete($this->path, true); }
    public function deleteRecursively(): void { $this->store->delete($this->path, true, true); }
    public function copyTo(StoragePath $destination): self
    {
        $this->store->transfer($this->path, $destination, true, false);
        return $this->filesystem->directory($destination);
    }
    public function moveTo(StoragePath $destination): self
    {
        $this->store->transfer($this->path, $destination, true, true);
        return $this->filesystem->directory($destination);
    }
}
