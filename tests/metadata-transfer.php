<?php

declare(strict_types=1);

use Componenta\Filesystem\{FileTransfer, StoragePath, WriteMode};
use Componenta\Filesystem\Exception\{EntryAlreadyExistsException, EntryNotFoundException, SizeLimitExceededException};
use Componenta\Filesystem\Memory\MemoryFilesystem;
use Psr\Clock\ClockInterface;

require __DIR__.'/run.php';
$before = $checks;
$clock = new class implements ClockInterface {
    public DateTimeImmutable $time;
    public bool $fail = false;
    public function now(): DateTimeImmutable { if ($this->fail) throw new RuntimeException('clock failure'); return $this->time; }
};
$clock->time = new DateTimeImmutable('2026-01-02T03:04:05.123456+05:00');
$first = $clock->time->format('U.u');
$fs = new MemoryFilesystem($factory,$clock);
$plain = new MemoryFilesystem($factory);
$plain->file('f')->write('x');same(null,$plain->file('f')->metadata()->createdAt);same(null,$plain->file('f')->metadata()->modifiedAt);
$fs->directory('source')->create();$f=$fs->file('source/f');$f->write('one');
$original=$f->metadata();same(3,$original->size);same('UTC',$original->createdAt->getTimezone()->getName());same($first,$original->createdAt->format('U.u'));same($first,$original->modifiedAt->format('U.u'));same(null,$original->accessedAt);
$clock->time=$clock->time->modify('+1 second');$second=$clock->time->format('U.u');
$f->append('two');same(6,$f->metadata()->size);same($first,$f->metadata()->createdAt->format('U.u'));same($second,$f->metadata()->modifiedAt->format('U.u'));same(3,$original->size);
$input=$factory->createStream('prefix-data');$input->seek(7);$f->writeStreamWithMode($input,WriteMode::Replace,4);same('data',$f->read());same(11,$input->tell());same(true,$input->isReadable());$input->close();
$clock->time=$clock->time->modify('+1 second');$third=$clock->time->format('U.u');
$copy=$fs->directory('source')->copyTo(new StoragePath('copy'));same($third,$copy->file('f')->metadata()->createdAt->format('U.u'));same($third,$copy->file('f')->metadata()->modifiedAt->format('U.u'));
$moved=$fs->directory('source')->moveTo(new StoragePath('moved'));$f=$moved->file('f');same($first,$f->metadata()->createdAt->format('U.u'));same($second,$f->metadata()->modifiedAt->format('U.u'));
$clock->fail=true;fails(RuntimeException::class,static fn()=>$f->write('fail'));same('data',$f->read());same($second,$f->metadata()->modifiedAt->format('U.u'));fails(RuntimeException::class,static fn()=>$moved->copyTo(new StoragePath('denied')));same(false,$fs->directory('denied')->exists());$clock->fail=false;
// Copy between distinct storage instances at an identical logical path; no overwrite by default.
$other=new MemoryFilesystem($factory,$clock);$other->directory('moved')->create();$target=$other->file('moved/f');
FileTransfer::copy($f,$target,4);same('data',$target->read());same('data',$f->read());same($third,$target->metadata()->createdAt->format('U.u'));
$target->write('existing');fails(EntryAlreadyExistsException::class,static fn()=>FileTransfer::move($f,$target));same('existing',$target->read());same('data',$f->read());
FileTransfer::copy($f,$target,mode:WriteMode::Replace);same('data',$target->read());
$target->delete();fails(SizeLimitExceededException::class,static fn()=>FileTransfer::move($f,$target,3));same(false,$target->exists());same('data',$f->read());
FileTransfer::move($f,$target,4);same(false,$f->exists());same('data',$target->read());
$f->write('again');same($third,$f->metadata()->createdAt->format('U.u'));same(5,$f->metadata()->size);
$input=$factory->createStream('no');try{fails(EntryNotFoundException::class,static fn()=>$other->file('absent')->writeStreamWithMode($input,WriteMode::Replace));same(true,$input->isReadable());}finally{$input->close();}
$input=$factory->createStream('blocked');try{fails(EntryAlreadyExistsException::class,static fn()=>$target->writeStreamWithMode($input,WriteMode::Create));same('data',$target->read());same(true,$input->isReadable());}finally{$input->close();}
printf("PASS memory metadata and transfers: %d additional checks\n",$checks-$before);
