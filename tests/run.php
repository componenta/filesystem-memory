<?php

declare(strict_types=1);

use Componenta\Filesystem\{DirectoryTraversalMode as Mode, FileReadMode, StoragePath, WriteMode};
use Componenta\Filesystem\Exception\{DirectoryNotEmptyException, EntryAlreadyExistsException, InvalidOperationException, SizeLimitExceededException};
use Componenta\Filesystem\Memory\MemoryFilesystem;
use Componenta\Filesystem\Tests\Contract\WritableFilesystemContract;

error_reporting(E_ALL);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) return false;
    throw new ErrorException($message, 0, $severity, $file, $line);
});
require getenv('COMPONENTA_TEST_AUTOLOAD') ?: dirname(__DIR__).'/vendor/autoload.php';
if ($fixture = getenv('COMPONENTA_TEST_FIXTURE')) require $fixture;
$factoryClass = getenv('COMPONENTA_TEST_STREAM_FACTORY') ?: GuzzleHttp\Psr7\HttpFactory::class;
$factory = new $factoryClass();
$core = (new ReflectionClass(StoragePath::class))->getFileName();
if ($core === false) throw new RuntimeException('Core source not found');
require dirname($core,2).'/tests/Contract/WritableFilesystemContract.php';
$checks = 0;
function same(mixed $expected,mixed $actual,string $description=''): void {
    ++$GLOBALS['checks']; if ($expected !== $actual) throw new RuntimeException($description.' '.var_export([$expected,$actual],true));
}
function fails(string $type,callable $call): Throwable {
    ++$GLOBALS['checks']; try { $call(); } catch(Throwable $e) { if ($e instanceof $type) return $e; throw $e; } throw new RuntimeException('Expected '.$type);
}
// Check precise boundaries before the unbounded iterator consumers in the
// portable contract and fuzz suite. An extra empty element must be an
// assertion failure, rather than a hang while collecting an infinite mutant.
$bounds=new MemoryFilesystem($factory);
same(null, $bounds->root->parent);
same('', $bounds->directory('docs')->parent->path->value);
same('docs', $bounds->directory('docs/notes')->parent->path->value);

// An open listing skips removed names and does not pick up later additions.
$snapshot = new MemoryFilesystem($factory);
$snapshot->file('left')->write('a');
$snapshot->file('right')->write('b');
$cursor = $snapshot->root->getIterator()->getIterator();
$cursor->rewind();
$first = $cursor->current()->name;
$snapshot->file($first === 'left' ? 'right' : 'left')->delete();
$snapshot->file('later')->write('c');
$cursor->next();
same(false, $cursor->valid());
same('c', $snapshot->file('later')->read());
same($first === 'left' ? 'a' : 'b', $snapshot->file($first)->read());

$boundaryFile=$bounds->file('boundary');
fails(InvalidOperationException::class, static fn() => $bounds->file(new StoragePath()));
fails(InvalidArgumentException::class, static fn() => iterator_to_array($boundaryFile->readChunks(0, null)));
fails(InvalidArgumentException::class, static fn() => iterator_to_array($boundaryFile->readLines(0, null)));
$boundaryFile->write("a\nbc\n");
$lines = $boundaryFile->readLines(2, null);
same("a\n", $lines->current());
fails(SizeLimitExceededException::class, static fn() => $lines->next());
foreach(['','x',"\n",'ab'] as $content){
    $boundaryFile->write($content);
    same($content,$boundaryFile->read(strlen($content)));
    fails(InvalidArgumentException::class,static fn()=>$boundaryFile->read(-1));
    fails(InvalidArgumentException::class,static fn()=>$boundaryFile->readRange(-1,1));
    fails(InvalidArgumentException::class,static fn()=>$boundaryFile->readRange(0,-1));
    same('', $boundaryFile->readRange(0,0));
    $chunks=$content===''?[]:str_split($content,1);
    $lines=$content===''?[]:[$content];
    foreach([
        [$boundaryFile->readChunks(1,null),$chunks],
        [$boundaryFile->readLines(max(1,strlen($content)),null),$lines],
    ] as [$iterator,$expected]){
        $iterator->rewind();
        foreach($expected as $element){
            same(true,$iterator->valid());
            same($element,$iterator->current());
            $iterator->next();
        }
        same(false,$iterator->valid(),'No extra or non-progressing iteration');
    }
}
$boundaryFile->write('');
same('', $boundaryFile->read(0));
$boundaryFile->write('x');
fails(SizeLimitExceededException::class,static fn()=>$boundaryFile->read(0));
foreach(['copyTo','moveTo'] as $operation){
    fails(InvalidOperationException::class,static fn()=>$boundaryFile->{$operation}(new StoragePath('boundary')));
    fails(InvalidOperationException::class,static fn()=>$bounds->root->{$operation}(new StoragePath('other')));
}
same('x',$boundaryFile->read());
WritableFilesystemContract::verify(static fn()=>new MemoryFilesystem($factory),same(...),fails(...));
$fs = new MemoryFilesystem($factory); $f = $fs->file('f');
$f->write('original'); $input = $factory->createStream("ab\0cd"); $input->seek(2); $f->writeStream($input,3); same("\0cd",$f->read()); same(true,$input->isReadable()); same(5,$input->tell()); $input->close();
$input = $factory->createStream('long'); fails(SizeLimitExceededException::class,static fn()=>$f->writeStream($input,3)); same("\0cd",$f->read()); same(true,$input->isReadable()); $input->close();
$first=$f->readStream(); $second=$f->readStream(); same("\0",$first->read(1)); same(0,$second->tell()); $first->close(); same("\0cd",$second->getContents()); $second->close();
$fs->directory('a/b')->create(true); $fs->file('a/b/x')->write('x'); fails(DirectoryNotEmptyException::class,static fn()=>$fs->directory('a')->delete()); fails(InvalidOperationException::class,static fn()=>$fs->root->deleteRecursively());
$a=$fs->directory('a'); $copy=$a->copyTo(new StoragePath('c')); same('x',$copy->directory('b')->file('x')->read()); $moved=$a->moveTo(new StoragePath('d')); same(false,$a->exists()); same('x',$moved->directory('b')->file('x')->read()); fails(InvalidOperationException::class,static fn()=>$moved->moveTo(new StoragePath('d/sub'))); fails(EntryAlreadyExistsException::class,static fn()=>$moved->moveTo(new StoragePath('c'))); $copy->deleteRecursively(); same(false,$copy->exists());
mt_srand(123456);
for($i=0;$i<500;++$i){
    $size=mt_rand(0,512); $bytes=''; for($j=0;$j<$size;++$j)$bytes.=chr(mt_rand(0,255));
    $f->write($bytes); $chunk=mt_rand(1,64); $offset=mt_rand(0,$size+10); $length=mt_rand(0,100);
    same($bytes,$f->read()); same($size,$f->metadata()->size); same($bytes===''?[]:str_split($bytes,$chunk),iterator_to_array($f->getIterator()->withMode(FileReadMode::Chunks)->withChunkSize($chunk),false));
    same($bytes===''?[]:preg_split('/(?<=\n)/',$bytes,-1,PREG_SPLIT_NO_EMPTY),iterator_to_array($f,false)); same(substr($bytes,$offset,$length),$f->readRange($offset,$length));
    if($size>0)fails(SizeLimitExceededException::class,static fn()=>iterator_to_array($f->getIterator()->withMaxBytes($size-1)));
}
$other=new MemoryFilesystem($factory); $other->file('f')->write('different'); same('different',$other->file('f')->read()); same($bytes,$f->read());
fails(Error::class,static fn()=>clone $fs);
fails(InvalidOperationException::class,static fn()=>serialize($fs));
fails(InvalidOperationException::class,static fn()=>serialize($f));
$class=MemoryFilesystem::class;
fails(InvalidOperationException::class,static fn()=>unserialize('O:'.strlen($class).':"'.$class.'":0:{}'));
if($checks<2500)throw new RuntimeException('Incomplete suite');
printf("PASS memory: %d checks (%s)\n",$checks,$factoryClass);
