<?php

declare(strict_types=1);

use Componenta\Filesystem\{StoragePath, TemporaryResource};
use Componenta\Filesystem\Exception\EntryAlreadyExistsException;
use Componenta\Filesystem\Memory\MemoryFilesystem;
use Componenta\Filesystem\Tests\Contract\TemporaryResourceContract;

require __DIR__.'/tree-transfer.php';
require dirname((new ReflectionClass(StoragePath::class))->getFileName(),2).'/tests/Contract/TemporaryResourceContract.php';
$before=$checks;
TemporaryResourceContract::verify(new MemoryFilesystem($factory),same(...),fails(...));
// Exclusive mkdir uses the clock sample before observing namespace state.
$clock = new class implements \Psr\Clock\ClockInterface {
    public ?Closure $callback = null;
    public function now(): DateTimeImmutable {
        $cb=$this->callback; $this->callback=null;
        if ($cb!==null) $cb();
        return new DateTimeImmutable('2026-01-02T03:04:05.123456Z');
    }
};
$storage=new MemoryFilesystem($factory,$clock);
$clock->callback=static fn()=>$storage->file('target')->write('competitor');
fails(EntryAlreadyExistsException::class,static fn()=>$storage->directory('target')->createExclusive());
same('competitor',$storage->file('target')->read());
$lease=TemporaryResource::createDirectory($storage->root);
same('2026-01-02T03:04:05.123456Z',$lease->entry->metadata()->createdAt->format('Y-m-d\TH:i:s.u\Z'));
$lease->close();
same(false,$lease->entry->exists());
// Conditional stream creation also rejects an occupied directory, never
// reclassifying a wrong-kind parent as a target collision.
$storage->directory('occupied-dir')->create();
$input=$factory->createStream('wrong');
try {
    fails(EntryAlreadyExistsException::class,static fn()=>$storage->file('occupied-dir')->writeStreamWithMode($input,\Componenta\Filesystem\WriteMode::Create));
    same(true,$storage->directory('occupied-dir')->exists());
    same(true,$input->isReadable());
} finally {$input->close();}
printf("PASS memory temporary resources: %d additional checks\n",$checks-$before);
