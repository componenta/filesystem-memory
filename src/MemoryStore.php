<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Memory;

use Componenta\Filesystem\{StoragePath, WriteMode};
use Componenta\Filesystem\Exception\{DirectoryNotEmptyException, EntryAlreadyExistsException, EntryNotFoundException, EntryTypeMismatchException, InvalidOperationException};

/** @internal Indexed tree, string data for files, null for directories. */
final class MemoryStore
{
    /** @var array<string, string|null> */
    private array $nodes = ['/'=>null];
    /** @var array<string, array<string, true>> */
    private array $children = ['/'=>[]];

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

    private function add(string $key, ?string $content, string $parent): void
    {
        $this->nodes[$key] = $content;
        $this->children[$parent][$key] = true;
        if ($content === null) $this->children[$key] = [];
    }

    public function read(StoragePath $path): string
    {
        $key = $this->requireNode($path, false);
        $content = $this->nodes[$key];
        if ($content === null) throw new \LogicException('Expected file content.');
        return $content;
    }

    public function write(StoragePath $path, string $content, WriteMode $mode): void
    {
        $key = self::key($path);
        $parent = $this->requireParent($path);
        $exists = array_key_exists($key, $this->nodes);
        if ($exists && $this->nodes[$key] === null) throw new EntryTypeMismatchException('Cannot write a directory.');
        if ($exists && $mode === WriteMode::Create) throw new EntryAlreadyExistsException('File already exists.');
        if (!$exists && $mode === WriteMode::Replace) throw new EntryNotFoundException('File does not exist.');
        if ($exists) $this->nodes[$key] = $content;
        else $this->add($key, $content, $parent);
    }

    public function append(StoragePath $path, string $content): void
    {
        $key = self::key($path);
        if (array_key_exists($key, $this->nodes)) $content = $this->read($path) . $content;
        $this->write($path, $content, WriteMode::Upsert);
    }

    public function createDirectory(StoragePath $path, bool $recursive): void
    {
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
        foreach (array_reverse($missing) as $child) {
            $this->add(self::key($child), null, $this->requireParent($child));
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
        $parent = self::path($key)->parent ?? throw new InvalidOperationException('Cannot remove storage root.');
        unset($this->children[self::key($parent)][$key], $this->children[$key], $this->nodes[$key]);
    }

    public function delete(StoragePath $path, bool $directory, bool $recursive = false): void
    {
        if ($path->isRoot) throw new InvalidOperationException('Cannot remove storage root.');
        $key = self::key($path);
        if (!array_key_exists($key, $this->nodes)) return;
        $this->requireNode($path, $directory);
        if ($directory && $this->children[$key] !== [] && !$recursive) {
            throw new DirectoryNotEmptyException('Directory is not empty.');
        }
        $keys = $this->subtree($key);
        foreach (array_reverse($keys) as $node) $this->remove($node);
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
        $sourceKey = $this->requireNode($source, $directory);
        if ($source->isRoot || $source->equals($destination) || $source->isAncestorOf($destination)) {
            throw new InvalidOperationException('Invalid transfer destination.');
        }
        $this->requireParent($destination);
        $destinationKey = self::key($destination);
        if (array_key_exists($destinationKey, $this->nodes)) throw new EntryAlreadyExistsException('Destination already exists.');
        $keys = $this->subtree($sourceKey);
        // Validate every derived destination before mutation (including path byte limits).
        $plan = [];
        foreach ($keys as $key) {
            $target = $destinationKey . substr($key, strlen($sourceKey));
            $targetPath = self::path($target);
            $parent = $targetPath->parent ?? throw new \LogicException('Unexpected root.');
            $plan[] = [$target, $this->nodes[$key], self::key($parent)];
        }
        foreach ($plan as [$target, $content, $parent]) $this->add($target, $content, $parent);
        if ($move) foreach (array_reverse($keys) as $key) $this->remove($key);
    }
}
