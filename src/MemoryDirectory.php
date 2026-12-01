<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Memory;

use Componenta\Filesystem\{CopyableDirectoryInterface, CreatableDirectoryInterface, DirectoryIterator, MovableDirectoryInterface, RecursiveDeletableDirectoryInterface, StoragePath, WritableDirectoryInterface};

final class MemoryDirectory implements WritableDirectoryInterface, CreatableDirectoryInterface, RecursiveDeletableDirectoryInterface, CopyableDirectoryInterface, MovableDirectoryInterface
{
    public string $name { get => $this->path->basename; }
    public ?self $parent { get => $this->path->parent === null ? null : $this->filesystem->directory($this->path->parent); }

    /** @internal Obtain handles from MemoryFilesystem. */
    public function __construct(private readonly MemoryFilesystem $filesystem, private readonly MemoryStore $store, public readonly StoragePath $path) {}
    public function exists(): bool { return $this->store->exists($this->path, true); }
    public function file(string $name): MemoryFile { return $this->filesystem->file($this->path->join($name)); }
    public function directory(string $name): self { return $this->filesystem->directory($this->path->join($name)); }
    public function getIterator(): DirectoryIterator { return $this->filesystem->iteratorFor($this->path); }
    public function create(bool $recursive = false): void { $this->store->createDirectory($this->path, $recursive); }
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
