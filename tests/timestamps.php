<?php

declare(strict_types=1);

use Componenta\Filesystem\StoragePath;
use Componenta\Filesystem\Memory\MemoryFilesystem;
use Componenta\Filesystem\Tests\Contract\TimestampMutationContract;

require __DIR__.'/temporary.php';
require dirname((new ReflectionClass(StoragePath::class))->getFileName(),2).'/tests/Contract/TimestampMutationContract.php';
$before=$checks;

TimestampMutationContract::verify(new MemoryFilesystem($factory),true,same(...),fails(...));
TimestampMutationContract::verify(new MemoryFilesystem($factory,$clock),true,same(...),fails(...));

$mtime = new DateTimeImmutable('1969-12-31T23:59:59.123456Z');
$atime = new DateTimeImmutable('2026-03-04T05:06:07.654321+03:00');
$plain = new MemoryFilesystem($factory);
$plain->root->setTimestamps($mtime,$atime);
$rootBefore = $plain->root->metadata();
same($mtime->format('U.u'),$rootBefore->modifiedAt->format('U.u'));
$plain->directory('dir')->create();
same(null,$plain->root->metadata()->modifiedAt);
same($atime->format('U.u'),$plain->root->metadata()->accessedAt->format('U.u'));
$dir=$plain->directory('dir');$file=$dir->file('f');$file->write('x');
$dir->setTimestamps($mtime,$atime);$file->setTimestamps($mtime,$atime);
$beforeFile=$file->metadata();
$file->write('longer');
same(6,$file->metadata()->size);same(null,$file->metadata()->modifiedAt);
same($atime->format('U.u'),$file->metadata()->accessedAt->format('U.u'));
same(null,$file->metadata()->createdAt);
same(1,$beforeFile->size);same($mtime->format('U.u'),$beforeFile->modifiedAt->format('U.u'));
same($mtime->format('U.u'),$dir->metadata()->modifiedAt->format('U.u'));
$file->setTimestamps($mtime,$atime);$file->append('!');
same(7,$file->metadata()->size);same(null,$file->metadata()->modifiedAt);
same($atime->format('U.u'),$file->metadata()->accessedAt->format('U.u'));
$file->setTimestamps($mtime,$atime);
$moved=$file->moveTo(new StoragePath('dir/renamed'));
same($mtime->format('U.u'),$moved->metadata()->modifiedAt->format('U.u'));
same($atime->format('U.u'),$moved->metadata()->accessedAt->format('U.u'));
same(null,$dir->metadata()->modifiedAt);
same($atime->format('U.u'),$dir->metadata()->accessedAt->format('U.u'));
$copy=$moved->copyTo(new StoragePath('dir/copy'));
same(null,$copy->metadata()->modifiedAt);same(null,$copy->metadata()->accessedAt);
$dir->setTimestamps($mtime,$atime);
$copy->delete();same(null,$dir->metadata()->modifiedAt);same($atime->format('U.u'),$dir->metadata()->accessedAt->format('U.u'));
$dir->setTimestamps($mtime,$atime);
$newDir=$dir->moveTo(new StoragePath('moved'));
same($mtime->format('U.u'),$newDir->metadata()->modifiedAt->format('U.u'));
same($atime->format('U.u'),$newDir->metadata()->accessedAt->format('U.u'));
$newDir->deleteRecursively();$plain->directory('moved')->create();
same(null,$plain->directory('moved')->metadata()->modifiedAt);
same(null,$plain->directory('moved')->metadata()->accessedAt);

// With a clock, content and namespace mutations update mtime but preserve explicit atime.
$fixed = new class implements \Psr\Clock\ClockInterface {
    public DateTimeImmutable $time;
    public bool $fail = false;
    public int $calls = 0;
    public function now(): DateTimeImmutable {
        ++$this->calls;
        if($this->fail) throw new RuntimeException('Unexpected clock call.');
        return $this->time;
    }
};
$fixed->time=new DateTimeImmutable('2026-01-01T00:00:00Z');
$timed=new MemoryFilesystem($factory,$fixed);$timed->directory('d')->create();
$f=$timed->file('d/f');$f->write('old');$created=$f->metadata()->createdAt->format('U.u');
$dir=$timed->directory('d');$calls=$fixed->calls;$fixed->fail=true;
$f->setTimestamps($mtime,$atime);$dir->setTimestamps($mtime,$atime);
same($calls,$fixed->calls);
$fixed->fail=false;$fixed->time=$fixed->time->modify('+1 day');
$f->append('!');same($created,$f->metadata()->createdAt->format('U.u'));
same($fixed->time->format('U.u'),$f->metadata()->modifiedAt->format('U.u'));
same($atime->format('U.u'),$f->metadata()->accessedAt->format('U.u'));
same($mtime->format('U.u'),$dir->metadata()->modifiedAt->format('U.u'));
$dir->file('new')->write('x');
same($fixed->time->format('U.u'),$dir->metadata()->modifiedAt->format('U.u'));
same($atime->format('U.u'),$dir->metadata()->accessedAt->format('U.u'));

printf("PASS memory timestamp mutation: %d additional checks\n",$checks-$before);
