<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Memory;

use Componenta\Filesystem\{DirectoryInterface, DirectoryMetadata, DirectoryTreePlan, FileMetadata, StoragePath, WriteMode};
use Psr\Clock\ClockInterface;
use Componenta\Filesystem\Exception\{DirectoryNotEmptyException, EntryAlreadyExistsException, EntryNotFoundException, EntryTypeMismatchException, InvalidOperationException, SizeLimitExceededException};

/** @internal Indexed tree, string data for files, null for directories. */
final class MemoryStore
{
    /** @var array<string, string|null> */
    private array $nodes = ['/'=>null];
    /** @var array<string, array<string, true>> */
    private array $children = ['/'=>[]];
    /** @var array<string, FileMetadata|DirectoryMetadata> Clock observations and explicit timestamp updates. */
    private array $metadata = [];

    /** Null disables logical content accounting. */
    private ?int $remainingBytes;

    public function __construct(private readonly ?ClockInterface $clock = null, public readonly ?int $maxStoredBytes = null)
    {
        if ($maxStoredBytes !== null && $maxStoredBytes < 0) {
            throw new \InvalidArgumentException('Storage byte quota must be nonnegative.');
        }
        $this->remainingBytes = $maxStoredBytes;
        if ($clock !== null) {
            $now = $this->sampleTime();
            $this->metadata['/'] = new DirectoryMetadata($now, $now);
        }
    }

    /** Validate and detach the injected value before observing mutable state. */
    private function sampleTime(): ?\DateTimeImmutable
    {
        $now = $this->clock?->now();
        return $now === null ? null : \DateTimeImmutable::createFromInterface($now);
    }

    private function touchDirectory(string $key, ?\DateTimeImmutable $now): void
    {
        $previous = $this->metadata[$key] ?? null;
        if ($now !== null || $previous !== null) {
            $this->metadata[$key] = new DirectoryMetadata(
                $previous === null ? $now : $previous->createdAt,
                $now,
                $previous?->accessedAt,
            );
        }
    }

    private static function key(StoragePath $path): string { return '/' . $path->value; }
    private static function path(string $key): StoragePath { return new StoragePath(substr($key, 1)); }

    public function exists(StoragePath $path, bool $directory): bool
    {
        $key = self::key($path);
        return array_key_exists($key, $this->nodes) && ($this->nodes[$key] === null) === $directory;
    }

    private function requireNode(StoragePath $path, bool $directory): string
    {
        $key = self::key($path);
        if (!array_key_exists($key, $this->nodes)) throw new EntryNotFoundException('Storage entry does not exist.');
        if (($this->nodes[$key] === null) !== $directory) throw new EntryTypeMismatchException('Unexpected storage entry kind.');
        return $key;
    }

    private function requireParent(StoragePath $path): string
    {
        $parent = $path->parent;
        if ($parent === null) throw new InvalidOperationException('Cannot replace or remove storage root.');
        return $this->requireNode($parent, true);
    }

    private function add(string $key, ?string $content, string $parent, FileMetadata|DirectoryMetadata|null $metadata = null): void
    {
        $this->nodes[$key] = $content;
        $this->children[$parent][$key] = true;
        if ($content === null) $this->children[$key] = [];
        if ($metadata !== null) $this->metadata[$key] = $metadata;
    }

    public function read(StoragePath $path): string
    {
        $key = $this->requireNode($path, false);
        $content = $this->nodes[$key];
        if ($content === null) throw new \LogicException('Expected file content.');
        return $content;
    }

    public function metadata(StoragePath $path): FileMetadata
    {
        $key = $this->requireNode($path, false);
        $metadata = $this->metadata[$key] ?? null;
        return $metadata instanceof FileMetadata ? $metadata : new FileMetadata(strlen($this->nodes[$key] ?? throw new \LogicException('Expected file content.')));
    }

    public function directoryMetadata(StoragePath $path): DirectoryMetadata
    {
        $key = $this->requireNode($path, true);
        $metadata = $this->metadata[$key] ?? null;
        return $metadata instanceof DirectoryMetadata ? $metadata : new DirectoryMetadata();
    }

    public function setTimestamps(StoragePath $path, bool $directory, \DateTimeImmutable $modifiedAt, \DateTimeImmutable $accessedAt): void
    {
        $key = $this->requireNode($path, $directory);
        $previous = $this->metadata[$key] ?? null;
        $this->metadata[$key] = $directory
            ? new DirectoryMetadata($previous?->createdAt, $modifiedAt, $accessedAt)
            : new FileMetadata(
                strlen($this->nodes[$key] ?? throw new \LogicException('Expected file content.')),
                $previous?->createdAt,
                $modifiedAt,
                $accessedAt,
            );
    }

    public function write(StoragePath $path, string $content, WriteMode $mode): void
    {
        // Sample an injected clock before observing mutable store state.
        $this->writeAt($path, $content, $mode, $this->sampleTime());
    }

    private function writeAt(StoragePath $path, string $content, WriteMode $mode, ?\DateTimeImmutable $now): void
    {
        $key = self::key($path);
        $parent = $this->requireParent($path);
        $exists = array_key_exists($key, $this->nodes);
        if ($exists && $mode === WriteMode::Create) throw new EntryAlreadyExistsException('Destination already exists.');
        if ($exists && $this->nodes[$key] === null) throw new EntryTypeMismatchException('Cannot write a directory.');
        if (!$exists && $mode === WriteMode::Replace) throw new EntryNotFoundException('File does not exist.');
        $available = $this->remainingBytes;
        if ($available !== null) {
            // Previous content already counts against the quota; it can be
            // replaced without allocating that logical capacity a second time.
            if ($exists) $available += strlen($this->nodes[$key] ?? '');
            $size = strlen($content);
            if ($size > $available) throw new SizeLimitExceededException('Memory storage byte quota exceeded.');
            $available -= $size;
        }
        $previous = $this->metadata[$key] ?? null;
        $metadata = $now === null && $previous === null ? null : new FileMetadata(
            strlen($content),
            $previous === null ? $now : $previous->createdAt,
            $now,
            $previous?->accessedAt,
        );
        if ($exists) {
            $this->nodes[$key] = $content;
            if ($metadata !== null) $this->metadata[$key] = $metadata;
        } else {
            $this->add($key, $content, $parent, $metadata);
            $this->touchDirectory($parent, $now);
        }
        $this->remainingBytes = $available;
    }

    public function append(StoragePath $path, string $content): void
    {
        $now = $this->sampleTime();
        $key = self::key($path);
        if (array_key_exists($key, $this->nodes)) {
            $prefix = $this->read($path);
            if ($this->remainingBytes !== null && strlen($content) > $this->remainingBytes) {
                throw new SizeLimitExceededException('Memory storage byte quota exceeded.');
            }
            $content = $prefix . $content;
        }
        $this->writeAt($path, $content, WriteMode::Upsert, $now);
    }

    public function createDirectoryExclusive(StoragePath $path): void
    {
        $now = $this->sampleTime();
        $parent = $this->requireParent($path);
        $key = self::key($path);
        if (array_key_exists($key, $this->nodes)) throw new EntryAlreadyExistsException('Destination already exists.');
        $this->add($key, null, $parent, self::newMetadata(null, $now));
        $this->touchDirectory($parent, $now);
    }

    public function createDirectory(StoragePath $path, bool $recursive): void
    {
        $now = $this->sampleTime();
        $missing = [];
        $current = $path;
        while (!$this->exists($current, true)) {
            $key = self::key($current);
            if (array_key_exists($key, $this->nodes)) throw new EntryTypeMismatchException('File occupies directory path.');
            $missing[] = $current;
            $current = $current->parent ?? throw new \LogicException('Missing root.');
            if (!$recursive) {
                $this->requireNode($current, true);
                break;
            }
        }
        for ($i = count($missing) - 1; $i >= 0; --$i) {
            $child = $missing[$i];
            $parent = $this->requireParent($child);
            $this->add(self::key($child), null, $parent, $now === null ? null : new DirectoryMetadata($now, $now));
            $this->touchDirectory($parent, $now);
        }
    }

    /** @return \Generator<int, array{StoragePath,bool}> */
    public function children(StoragePath $path): \Generator
    {
        $key = $this->requireNode($path, true);
        // Snapshot names for one listing; removed children are omitted when encountered.
        foreach ($this->children[$key] as $child => $_) {
            if (array_key_exists($child, $this->nodes)) {
                yield [self::path($child), $this->nodes[$child] === null];
            }
        }
    }

    private function remove(string $key): void
    {
        // All stored keys were produced from validated, rooted StoragePaths.
        // Derive the parent index directly without constructing two new paths.
        if ($key === '/') throw new InvalidOperationException('Cannot remove storage root.');
        $separator = strrpos($key, '/');
        if ($separator === false) throw new \LogicException('Unrooted internal storage key.');
        $parentKey = $separator === 0 ? '/' : substr($key, 0, $separator);
        unset($this->children[$parentKey][$key], $this->children[$key], $this->nodes[$key], $this->metadata[$key]);
    }

    public function delete(StoragePath $path, bool $directory, bool $recursive = false): void
    {
        if ($path->isRoot) throw new InvalidOperationException('Cannot remove storage root.');
        $now = $this->sampleTime();
        $key = self::key($path);
        if (!array_key_exists($key, $this->nodes)) return;
        $this->requireNode($path, $directory);
        if ($directory && $this->children[$key] !== [] && !$recursive) {
            throw new DirectoryNotEmptyException('Directory is not empty.');
        }
        // Resolving a parent revalidates its StoragePath. Complete that
        // potentially failing operation before deleting any indexed nodes.
        $parentKey = self::key($path->parent ?? throw new \LogicException('Unexpected root.'));
        $keys = $this->subtree($key);
        $available = $this->remainingBytes;
        for ($i = count($keys) - 1; $i >= 0; --$i) {
            $node = $keys[$i];
            if ($available !== null) $available += strlen($this->nodes[$node] ?? '');
            $this->remove($node);
        }
        $this->remainingBytes = $available;
        $this->touchDirectory($parentKey, $now);
    }

    /** @return list<string> Parent-before-child order, iterative. */
    private function subtree(string $key): array
    {
        $keys = [$key];
        for ($i = 0; $i < count($keys); ++$i) {
            foreach ($this->children[$keys[$i]] ?? [] as $child => $_) $keys[] = $child;
        }
        return $keys;
    }

    public function transfer(StoragePath $source, StoragePath $destination, bool $directory, bool $move): void
    {
        $now = $this->sampleTime();
        $sourceKey = $this->requireNode($source, $directory);
        if ($source->isRoot || $source->equals($destination) || $source->isAncestorOf($destination)) {
            throw new InvalidOperationException('Invalid transfer destination.');
        }
        $destinationParent = $this->requireParent($destination);
        $destinationKey = self::key($destination);
        if (array_key_exists($destinationKey, $this->nodes)) throw new EntryAlreadyExistsException('Destination already exists.');
        $keys = $this->subtree($sourceKey);
        // Validate every derived destination before mutation (including path byte limits).
        // Parallel packed lists avoid one PHP hash table per planned entry.
        // All columns are appended together; content and metadata are frozen
        // before publication, just as in the former tuple-based plan.
        $targets = $contents = $parents = $metadataPlan = [];
        $capacity = $this->remainingBytes;
        $prefixLength = strlen($sourceKey);
        $previousParentValue = null;
        $previousParentKey = '';
        foreach ($keys as $key) {
            $target = $destinationKey . substr($key, $prefixLength);
            $targetPath = self::path($target);
            $parent = $targetPath->parent ?? throw new \LogicException('Unexpected root.');
            $content = $this->nodes[$key];
            if (!$move && $content !== null && $capacity !== null) {
                $size = strlen($content);
                if ($size > $capacity) throw new SizeLimitExceededException('Memory storage byte quota exceeded.');
                $capacity -= $size;
            }
            $metadata = $move ? ($this->metadata[$key] ?? null)
                : self::newMetadata($content, $now);
            $targets[] = $target;
            $contents[] = $content;
            // Siblings share the same validated parent string. Reuse its
            // rooted key rather than allocating another identical string.
            if ($parent->value !== $previousParentValue) {
                $previousParentValue = $parent->value;
                $previousParentKey = self::key($parent);
            }
            $parents[] = $previousParentKey;
            $metadataPlan[] = $metadata;
        }
        // Resolve the source parent before publishing the destination.
        // No path admission must remain after the first committed change.
        $sourceParent = $move ? self::key($source->parent ?? throw new \LogicException('Unexpected root.')) : null;
        foreach ($targets as $i => $target) {
            $this->add($target, $contents[$i], $parents[$i], $metadataPlan[$i]);
        }
        $this->remainingBytes = $capacity;
        $this->touchDirectory($destinationParent, $now);
        if ($move) {
            for ($i = count($keys) - 1; $i >= 0; --$i) $this->remove($keys[$i]);
            $this->touchDirectory($sourceParent ?? throw new \LogicException('Missing source parent.'), $now);
        }
    }

    private static function newMetadata(?string $content, ?\DateTimeImmutable $now): FileMetadata|DirectoryMetadata|null
    {
        if ($now === null) return null;
        return $content === null ? new DirectoryMetadata($now, $now) : new FileMetadata(strlen($content), $now, $now);
    }

    public function importTree(DirectoryInterface $source, StoragePath $destination, ?int $maxEntries, ?int $maxBytes): void
    {
        DirectoryTreePlan::validateLimits($maxEntries, $maxBytes);
        // No incoming tree can fit if its content alone exceeds total capacity,
        // even if source callbacks release all other stored content.
        if ($this->maxStoredBytes !== null) $maxBytes = min($maxBytes ?? $this->maxStoredBytes, $this->maxStoredBytes);
        $this->requireParent($destination);
        if (array_key_exists(self::key($destination), $this->nodes)) throw new EntryAlreadyExistsException('Destination already exists.');
        $plan = DirectoryTreePlan::build($source, $destination, $maxEntries);
        $remaining = $maxBytes;
        // Keep the content snapshot and plan alive across the same
        // source reads and clock callback, without per-entry data tuples.
        $targets = $contents = $parents = [];
        $previousParentValue = null;
        $previousParentKey = '';
        foreach ($plan as [$target, $entry]) {
            $content = $entry === true ? null : $entry->read($remaining);
            if ($content !== null && $remaining !== null) {
                $size = strlen($content);
                if ($size > $remaining) throw new SizeLimitExceededException('Directory import byte budget exceeded.');
                $remaining -= $size;
            }
            $parent = $target->parent ?? throw new \LogicException('Unexpected root.');
            $targets[] = self::key($target);
            $contents[] = $content;
            if ($parent->value !== $previousParentValue) {
                $previousParentValue = $parent->value;
                $previousParentKey = self::key($parent);
            }
            $parents[] = $previousParentKey;
        }
        // Source reads and clock sampling may run arbitrary code. Recheck destination
        // only after those calls, then publish without invoking user code.
        $now = $this->sampleTime();
        $parent = $this->requireParent($destination);
        if (array_key_exists(self::key($destination), $this->nodes)) {
            throw new EntryAlreadyExistsException('Destination already exists.');
        }
        $charge = ($maxBytes ?? 0) - ($remaining ?? 0);
        // Source reads and the clock may have changed capacity. Revalidate it
        // immediately before publishing, with no callbacks in the commit.
        if ($this->remainingBytes !== null && $charge > $this->remainingBytes) {
            throw new SizeLimitExceededException('Memory storage byte quota exceeded.');
        }
        foreach ($targets as $i => $key) {
            $content = $contents[$i];
            $this->add($key, $content, $parents[$i], self::newMetadata($content, $now));
        }
        if ($this->remainingBytes !== null) $this->remainingBytes -= $charge;
        $this->touchDirectory($parent, $now);
    }
}
