<?php

declare(strict_types=1);

use Componenta\Filesystem\{DirectoryTransfer, StoragePath};
use Componenta\Filesystem\Exception\{EntryAlreadyExistsException, EntryNotFoundException, EntryTypeMismatchException, InvalidOperationException, SizeLimitExceededException, TransferSourceDeletionException, TraversalLimitExceededException};
use Componenta\Filesystem\Memory\MemoryFilesystem;

require __DIR__.'/metadata-transfer.php';
$before = $checks;
$clock->time = new DateTimeImmutable('2026-01-01T00:00:00Z');
$left = new MemoryFilesystem($factory, $clock);
$right = new MemoryFilesystem($factory, $clock);
$rootTime = $left->root->metadata();
$clock->time = $clock->time->modify('+1 second');
$left->directory('tree/empty')->create(true);
// An untouched empty directory must already have its own timestamps;
// a later child mutation must not be needed to initialize metadata.
$emptyMetadata=$left->directory('tree/empty')->metadata();
same($clock->time->format('U.u'),$emptyMetadata->createdAt?->format('U.u'));
same($clock->time->format('U.u'),$emptyMetadata->modifiedAt?->format('U.u'));
same(null,$emptyMetadata->accessedAt);
$left->directory('tree/nested')->create();
$tree = $left->directory('tree');
$created = $tree->metadata()->createdAt;
same('2026-01-01T00:00:01+00:00',$created->format(DATE_ATOM));
same('2026-01-01T00:00:00+00:00',$rootTime->modifiedAt->format(DATE_ATOM));
same($created->format('U'),$left->root->metadata()->modifiedAt->format('U'));
$clock->time = $clock->time->modify('+1 second');
$tree->file('0')->write("a\0b");
$tree->directory('nested')->file('x')->write('xy');
$tree->file('empty-file')->write('');
$modified = $tree->metadata()->modifiedAt;
same($clock->time->format('U'),$modified->format('U'));
$clock->time = $clock->time->modify('+1 second');
$tree->file('0')->write("a\0b");same($modified->format('U'),$tree->metadata()->modifiedAt->format('U'));
same(null,$tree->metadata()->accessedAt);
$dest = $right->directory('tree');
fails(TraversalLimitExceededException::class,static fn()=>DirectoryTransfer::copy($tree,$dest,5,5));same(false,$dest->exists());
fails(SizeLimitExceededException::class,static fn()=>DirectoryTransfer::move($tree,$dest,6,4));same(false,$dest->exists());same(true,$tree->exists());
fails(EntryNotFoundException::class,static fn()=>DirectoryTransfer::copy($tree,$right->directory('missing/target')));
fails(InvalidOperationException::class,static fn()=>DirectoryTransfer::copy($tree,$right->root));
fails(InvalidOperationException::class,static fn()=>DirectoryTransfer::move($left->root,$dest));
fails(InvalidOperationException::class,static fn()=>DirectoryTransfer::copy($tree,$tree));
fails(InvalidOperationException::class,static fn()=>DirectoryTransfer::move($tree,$left->directory('tree/inside')));same(false,$tree->directory('inside')->exists());
DirectoryTransfer::copy($tree,$dest,6,5);same(true,$dest->directory('empty')->exists());same("a\0b",$dest->file('0')->read());same('xy',$dest->directory('nested')->file('x')->read());same('',$dest->file('empty-file')->read());
same($clock->time->format('U'),$dest->metadata()->createdAt->format('U'));same($clock->time->format('U'),$dest->directory('empty')->metadata()->modifiedAt->format('U'));
fails(EntryAlreadyExistsException::class,static fn()=>DirectoryTransfer::move($tree,$dest));same(true,$tree->exists());
$right->file('occupied')->write('keep');fails(EntryAlreadyExistsException::class,static fn()=>DirectoryTransfer::copy($tree,$right->directory('occupied')));same('keep',$right->file('occupied')->read());
$clock->time = $clock->time->modify('+1 second');
$moved = $tree->moveTo(new StoragePath('moved'));same($created->format('U'),$moved->metadata()->createdAt->format('U'));same($modified->format('U'),$moved->metadata()->modifiedAt->format('U'));same($clock->time->format('U'),$left->root->metadata()->modifiedAt->format('U'));
$copied = $moved->copyTo(new StoragePath('copy'));same($clock->time->format('U'),$copied->metadata()->createdAt->format('U'));
$clock->time = $clock->time->modify('+1 second');$copied->file('0')->delete();same($clock->time->format('U'),$copied->metadata()->modifiedAt->format('U'));
$clock->fail = true;fails(RuntimeException::class,static fn()=> $copied->deleteRecursively());same(true,$copied->exists());$clock->fail = false;
$dest->deleteRecursively();DirectoryTransfer::move($moved,$dest,6,5);same(false,$moved->exists());same('xy',$dest->directory('nested')->file('x')->read());
DirectoryTransfer::copy($right->root,$left->directory('root-copy'));same('keep',$left->file('root-copy/occupied')->read());
$plain = new MemoryFilesystem($factory);same(null,$plain->root->metadata()->createdAt);$plain->directory('a')->create();same(null,$plain->directory('a')->metadata()->modifiedAt);
fails(EntryNotFoundException::class,static fn()=> $plain->directory('missing')->metadata());$plain->file('f')->write('x');fails(EntryTypeMismatchException::class,static fn()=> $plain->directory('f')->metadata());
$plain->directory('empty')->create();DirectoryTransfer::copy($plain->directory('empty'),$right->directory('empty'),1,0);same(true,$right->directory('empty')->exists());
// Clock callback may mutate the destination before publication: never overwrite it.
$reentrantClock = new class implements \Psr\Clock\ClockInterface {
    public ?Closure $callback = null;
    public function now(): DateTimeImmutable { $cb=$this->callback;$this->callback=null;if($cb!==null)$cb();return new DateTimeImmutable('2026-01-01Z'); }
};
$race = new MemoryFilesystem($factory,$reentrantClock);
$reentrantClock->callback=static fn()=> $race->file('target')->write('competitor');
fails(EntryAlreadyExistsException::class,static fn()=>DirectoryTransfer::copy($plain->directory('empty'),$race->directory('target')));same('competitor',$race->file('target')->read());
printf("PASS memory tree transfer and directory metadata: %d additional checks\n",$checks-$before);
