<?php

declare(strict_types=1);

use Componenta\Filesystem\Exception\{ReadCleanupException, ReadException, WriteException};
use Componenta\Filesystem\Memory\MemoryFilesystem;
use Psr\Http\Message\{StreamFactoryInterface, StreamInterface};

require __DIR__.'/timestamps.php';
$before=$checks;

final class FaultStream implements StreamInterface
{
    public int $closeCalls=0;
    public function __construct(
        private readonly StreamInterface $delegate,
        private readonly string $mode,
        public readonly ?Throwable $fault=null,
        public readonly ?Throwable $closeFailure=null,
    ) {}
    public function __toString(): string { return (string)$this->delegate; }
    public function close(): void {
        ++$this->closeCalls;
        $this->delegate->close();
        if($this->closeFailure!==null)throw $this->closeFailure;
    }
    public function detach() { return $this->delegate->detach(); }
    public function getSize(): ?int { return $this->delegate->getSize(); }
    public function tell(): int {
        if(in_array($this->mode,['tell-fail','seekable-tell-fail'],true))throw $this->fault;
        return $this->delegate->tell();
    }
    public function eof(): bool {
        if($this->mode==='eof-fail')throw $this->fault;
        return $this->delegate->eof();
    }
    public function isSeekable(): bool {
        return !in_array($this->mode,['nonseekable','nonseekable-offset','tell-fail'],true) && $this->delegate->isSeekable();
    }
    public function seek(int $offset,int $whence=SEEK_SET): void { $this->delegate->seek($offset,$whence); }
    public function rewind(): void {
        if($this->mode==='rewind-fail')throw $this->fault;
        if($this->mode==='rewind-noop')return;
        $this->delegate->rewind();
    }
    public function isWritable(): bool { return $this->delegate->isWritable(); }
    public function write(string $string): int { return $this->delegate->write($string); }
    public function isReadable(): bool {
        if($this->mode==='readable-fail')throw $this->fault;
        return $this->mode!=='unreadable' && $this->delegate->isReadable();
    }
    public function read(int $length): string {
        if($this->mode==='read-fail')throw $this->fault;
        return $this->delegate->read($length);
    }
    public function getContents(): string { return $this->delegate->getContents(); }
    public function getMetadata(?string $key=null) { return $this->delegate->getMetadata($key); }
}

final class FaultFactory implements StreamFactoryInterface
{
    public string $mode='ok';
    public ?Throwable $failure=null;
    public ?Throwable $closeFailure=null;
    public ?FaultStream $last=null;
    public function __construct(private readonly StreamFactoryInterface $delegate) {}
    public function createStream(string $content=''): StreamInterface {
        if($this->mode==='factory-fail')throw $this->failure;
        $stream=$this->delegate->createStream($content);
        if(in_array($this->mode,['offset','nonseekable-offset','rewind-noop'],true))$stream->seek(2);
        return $this->last=new FaultStream($stream,$this->mode,$this->failure,$this->closeFailure);
    }
    public function createStreamFromFile(string $filename,string $mode='r'): StreamInterface { return $this->delegate->createStreamFromFile($filename,$mode); }
    public function createStreamFromResource($resource): StreamInterface { return $this->delegate->createStreamFromResource($resource); }
}

$faultFactory=new FaultFactory($factory);
$storage=new MemoryFilesystem($faultFactory);
$file=$storage->file('f');$file->write("payload\0");

foreach(['offset','nonseekable'] as $mode){
    $faultFactory->mode=$mode;
    $stream=$file->readStream();
    same(0,$stream->tell());same("payload\0",$stream->getContents());
    same(0,$faultFactory->last->closeCalls);
    $stream->close();same(1,$faultFactory->last->closeCalls);
}
foreach(['unreadable','nonseekable-offset','rewind-fail','rewind-noop','tell-fail','seekable-tell-fail','readable-fail'] as $mode){
    $faultFactory->mode=$mode;
    $faultFactory->failure=new RuntimeException('probe '.$mode);
    $error=fails(ReadException::class,static fn()=>$file->readStream());
    same(true,$error->getPrevious() instanceof RuntimeException);
    same(1,$faultFactory->last->closeCalls);
    same("payload\0",$file->read());
}
$faultFactory->mode='factory-fail';$faultFactory->last=null;
$faultFactory->failure=new RuntimeException('factory refused input');
$error=fails(ReadException::class,static fn()=>$file->readStream());
same($faultFactory->failure,$error->getPrevious());
same(null,$faultFactory->last);

// Only ordinary runtime failures are wrapped. Preserve domain failures and
// programming errors from the factory even when they occur after allocation.
foreach ([new ReadException('source refused'), new LogicException('invalid factory state')] as $failure) {
    $faultFactory->failure = $failure;
    $faultFactory->mode = 'readable-fail';
    same($failure, fails($failure::class, static fn() => $file->readStream()));
    same(1, $faultFactory->last->closeCalls);
    same("payload\0", $file->read());
}

$faultFactory->mode='rewind-fail';
$faultFactory->failure=new RuntimeException('rewind failure');
$faultFactory->closeFailure=new RuntimeException('close failure');
$error=fails(ReadCleanupException::class,static fn()=>$file->readStream());
same($faultFactory->failure,$error->readFailure);
same($faultFactory->closeFailure,$error->getPrevious());
same(1,$faultFactory->last->closeCalls);
same("payload\0",$file->read());

// A failed post-rewind position check also participates in the shared
// dual-failure cleanup contract, preserving the original cause.
$faultFactory->mode='rewind-noop';
$faultFactory->closeFailure=new RuntimeException('post-rewind close failure');
$error=fails(ReadCleanupException::class,static fn()=>$file->readStream());
same('Stream must start at position zero.',$error->readFailure->getMessage());
same($faultFactory->closeFailure,$error->getPrevious());
same(1,$faultFactory->last->closeCalls);
same("payload\0",$file->read());

// The caller still owns input even when consumption fails.
foreach(['read-fail','eof-fail'] as $mode){
    $input=new FaultStream($factory->createStream('replacement'),$mode,new RuntimeException('input failure'));
    try {
        $error=fails(WriteException::class,static fn()=>$file->writeStream($input));
        same(true,$error->getPrevious() instanceof RuntimeException);
        same(0,$input->closeCalls);
        same("payload\0",$file->read());
    } finally { $input->close(); }
}
printf("PASS memory stream failure paths: %d additional checks\n",$checks-$before);
