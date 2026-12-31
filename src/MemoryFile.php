<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Memory;

use Componenta\Filesystem\{AppendableFileInterface, ConditionalStreamWritableFileInterface, ConditionalWritableFileInterface, CopyableFileInterface, DeletableFileInterface, FileIterator, FileMetadata, FileMetadataProviderInterface, FileReadSourceInterface, MovableFileInterface, RangeReadableFileInterface, StoragePath, TimestampWritableEntryInterface, WriteMode};
use Componenta\Filesystem\Exception\{FilesystemExceptionInterface, InvalidOperationException, ReadCleanupException, ReadException, SizeLimitExceededException, WriteException};
use Componenta\Stdlib\{StreamReader, StreamReadMode};
use Componenta\Stdlib\Exception\StreamSizeLimitException;
use Psr\Http\Message\{StreamFactoryInterface, StreamInterface};

use function min;
use function strpos;
use function substr;

final class MemoryFile implements ConditionalWritableFileInterface, ConditionalStreamWritableFileInterface, AppendableFileInterface, DeletableFileInterface, RangeReadableFileInterface, CopyableFileInterface, MovableFileInterface, FileMetadataProviderInterface, FileReadSourceInterface, TimestampWritableEntryInterface
{
    public string $name { get => $this->path->basename; }
    public ?string $extension { get => $this->path->extension; }
    public MemoryDirectory $parent { get => $this->filesystem->directory($this->path->parent ?? throw new \LogicException('Unexpected root file.')); }

    /** @internal Obtain handles from MemoryFilesystem. */
    public function __construct(private readonly MemoryFilesystem $filesystem, private readonly MemoryStore $store, public readonly StoragePath $path, private readonly StreamFactoryInterface $streams)
    {
        if ($path->isRoot) throw new InvalidOperationException('The storage root is a directory.');
    }

    public function exists(): bool { return $this->store->exists($this->path, false); }
    public function getIterator(): FileIterator { return new FileIterator($this); }
    public function read(?int $maxBytes = null): string
    {
        if ($maxBytes !== null && $maxBytes < 0) throw new \InvalidArgumentException('Limit must be nonnegative.');
        $content = $this->store->read($this->path);
        if ($maxBytes !== null && strlen($content) > $maxBytes) throw new SizeLimitExceededException('File exceeds the byte limit.');
        return $content;
    }
    public function readStream(): StreamInterface
    {
        $content = $this->read();
        $stream = null;
        try {
            $stream = $this->streams->createStream($content);
            if (!$stream->isReadable()) throw new \RuntimeException('Stream factory returned an unreadable stream.');
            if ($stream->isSeekable()) $stream->rewind();
            // A factory wrapper may fail to reposition without throwing.
            // Verify the starting position for both seekable and non-seekable streams.
            if ($stream->tell() !== 0) throw new \RuntimeException('Stream must start at position zero.');
            return $stream;
        } catch (\Throwable $failure) {
            if ($stream !== null) {
                try {
                    $stream->close();
                } catch (\Throwable $cleanup) {
                    throw new ReadCleanupException($cleanup, $failure);
                }
            }
            throw match (true) {
                $failure instanceof FilesystemExceptionInterface => $failure,
                $failure instanceof \RuntimeException => new ReadException('Cannot create readable file stream.', previous: $failure),
                default => $failure,
            };
        }
    }
    public function readRange(int $offset, int $length): string
    {
        if ($offset < 0 || $length < 0) throw new \InvalidArgumentException('Range must be nonnegative.');
        return substr($this->read(), $offset, $length);
    }
    public function readChunks(int $chunkSize, ?int $maxBytes): iterable
    {
        if ($chunkSize < 1) throw new \InvalidArgumentException('Chunk size must be positive.');
        $content = $this->read($maxBytes);
        $size = strlen($content);
        for ($offset = 0; $offset < $size;) {
            $length = min($chunkSize, $size - $offset);
            yield substr($content, $offset, $length);
            $offset += $length;
        }
    }
    public function readLines(int $maxLineBytes, ?int $maxBytes): iterable
    {
        if ($maxLineBytes < 1) throw new \InvalidArgumentException('Line limit must be positive.');
        $content = $this->read($maxBytes);
        $size = strlen($content);
        for ($offset = 0; $offset < $size;) {
            $end = strpos($content, "\n", $offset);
            $length = $end === false ? $size - $offset : $end - $offset + 1;
            if ($length > $maxLineBytes) throw new SizeLimitExceededException('Line exceeds the byte limit.');
            yield substr($content, $offset, $length);
            $offset += $length;
        }
    }
    public function metadata(): FileMetadata { return $this->store->metadata($this->path); }
    public function setTimestamps(\DateTimeImmutable $modifiedAt, \DateTimeImmutable $accessedAt): void
    {
        $this->store->setTimestamps($this->path, false, $modifiedAt, $accessedAt);
    }
    public function write(string $content): void { $this->writeWithMode($content, WriteMode::Upsert); }
    public function writeWithMode(string $content, WriteMode $mode): void { $this->store->write($this->path, $content, $mode); }
    public function writeStream(StreamInterface $stream, ?int $maxBytes = null): void
    {
        $this->writeStreamWithMode($stream, WriteMode::Upsert, $maxBytes);
    }
    public function writeStreamWithMode(StreamInterface $stream, WriteMode $mode, ?int $maxBytes = null): void
    {
        $capacity = $this->store->maxStoredBytes;
        if ($capacity !== null) $maxBytes = min($maxBytes ?? $capacity, $capacity);
        try { $content = StreamReader::read($stream, $maxBytes, StreamReadMode::Consume); }
        catch (StreamSizeLimitException $e) { throw new SizeLimitExceededException('Stream exceeds byte limit.', previous: $e); }
        catch (\RuntimeException $e) { throw new WriteException('Cannot consume input stream.', previous: $e); }
        $this->writeWithMode($content, $mode);
    }
    public function append(string $content): void { $this->store->append($this->path, $content); }
    public function delete(): void { $this->store->delete($this->path, false); }
    public function copyTo(StoragePath $destination): self
    {
        $this->store->transfer($this->path, $destination, false, false);
        return $this->filesystem->file($destination);
    }
    public function moveTo(StoragePath $destination): self
    {
        $this->store->transfer($this->path, $destination, false, true);
        return $this->filesystem->file($destination);
    }
}
