<?php

declare(strict_types=1);

return [
    ['clock-admission-before-commit','src/MemoryStore.php','return $now === null ? null : \DateTimeImmutable::createFromInterface($now);','return $now;','tests/store-invariants.php'],
    ['create-overwrites','src/MemoryStore.php','if ($exists && $mode === WriteMode::Create)','if (false)','tests/timestamps.php'],
    ['replace-creates','src/MemoryStore.php','if (!$exists && $mode === WriteMode::Replace)','if (false)','tests/timestamps.php'],
    ['append-loses-prefix','src/MemoryStore.php','$content = $prefix . $content;','$content = $content;','tests/timestamps.php'],
    ['quota-replacement-charge','src/MemoryStore.php','$available -= $size;','/* bytes not charged */','tests/store-invariants.php'],
    ['quota-copy-charge','src/MemoryStore.php','$capacity -= $size;','/* copy bytes not charged */','tests/store-invariants.php'],
    ['delete-parent-admission-before-commit','src/MemoryStore.php',"\$parentKey = self::key(\$path->parent ?? throw new \\LogicException('Unexpected root.'));","\$parentKey = '/';",'tests/store-invariants.php'],
    ['quota-delete-release','src/MemoryStore.php',"\$available += strlen(\$this->nodes[\$node] ?? '');","\$available += 0;",'tests/store-invariants.php'],
    ['quota-import-late-check','src/MemoryStore.php','$charge > $this->remainingBytes','false','tests/store-invariants.php'],
    ['quota-import-charge','src/MemoryStore.php','$this->remainingBytes -= $charge;','/* import bytes not charged */','tests/store-invariants.php'],
    ['transfer-parent-transition','src/MemoryStore.php',"\$parents[] = \$previousParentKey;\n            \$metadataPlan[]", "\$parents[] = \$destinationParent;\n            \$metadataPlan[]",'tests/store-invariants.php'],
    ['import-parent-transition','src/MemoryStore.php',"\$parents[] = \$previousParentKey;\n        }\n        // Source reads", "\$parents[] = '/';\n        }\n        // Source reads",'tests/store-invariants.php'],
    ['move-keeps-source','src/MemoryStore.php','for ($i = count($keys) - 1; $i >= 0; --$i) $this->remove($keys[$i]);','/* source deletion skipped */','tests/timestamps.php'],
    ['aggregate-byte-budget','src/MemoryStore.php','$remaining -= $size;','/* aggregate size not charged */','tests/timestamps.php'],
    ['import-late-collision', 'src/MemoryStore.php', "if (array_key_exists(self::key(\$destination), \$this->nodes)) {\n            throw new EntryAlreadyExistsException('Destination already exists.');\n        }", '/* late condition skipped */', 'tests/timestamps.php'],
    ['replacement-stale-modification','src/MemoryStore.php', "\$previous === null ? \$now : \$previous->createdAt,\n            \$now,\n            \$previous?->accessedAt,", "\$previous === null ? \$now : \$previous->createdAt,\n            \$now ?? \$previous?->modifiedAt,\n            \$previous?->accessedAt,", 'tests/timestamps.php'],
    ['move-discards-metadata','src/MemoryStore.php','$metadata = $move ? ($this->metadata[$key] ?? null)','$metadata = false ? ($this->metadata[$key] ?? null)','tests/timestamps.php'],
    ['file-byte-limit','src/MemoryFile.php','strlen($content) > $maxBytes','strlen($content) > $maxBytes + 1','tests/timestamps.php'],
    ['read-cleanup-loses-error','src/MemoryFile.php','throw new ReadCleanupException($cleanup, $failure);','throw $failure;','tests/stream-failures.php'],
    ['nonseekable-offset-admission','src/MemoryFile.php','$stream->tell() !== 0','false','tests/stream-failures.php'],
    ['readable-stream-admission','src/MemoryFile.php','if (!$stream->isReadable())','if (false)','tests/stream-failures.php'],
    ['seekable-position-verification','src/MemoryFile.php','if ($stream->tell() !== 0)','if (!$stream->isSeekable() && $stream->tell() !== 0)','tests/stream-failures.php'],
];
