<?php

declare(strict_types=1);

use Componenta\Filesystem\{DirectoryTraversalMode, StoragePath, WriteMode};
use Componenta\Filesystem\Exception\{DirectoryNotEmptyException, EntryAlreadyExistsException, EntryNotFoundException, EntryTypeMismatchException, InvalidOperationException, SizeLimitExceededException};
use Componenta\Filesystem\Memory\MemoryFilesystem;

error_reporting(E_ALL);
set_error_handler(static function (int $severity,string $message,string $file,int $line): bool {
    if (!(error_reporting() & $severity)) return false;
    throw new ErrorException($message,0,$severity,$file,$line);
});
require getenv('COMPONENTA_TEST_AUTOLOAD') ?: dirname(__DIR__).'/vendor/autoload.php';
if ($fixture=getenv('COMPONENTA_TEST_FIXTURE')) require $fixture;
$factoryClass=getenv('COMPONENTA_TEST_STREAM_FACTORY') ?: GuzzleHttp\Psr7\HttpFactory::class;
$factory=new $factoryClass();
$checks=0;

// Observe success and failure as data. A public operation that throws an
// unexpected native error must fail the specific contract assertion.
function result(string $label,mixed $expected,callable $operation): mixed {
    ++$GLOBALS['checks'];
    try {
        $value=$operation();
        $actual=['success',$value];
    } catch (Throwable $e) {
        $value=null;
        $actual=['exception',$e::class,$e->getMessage()];
    }
    $comparable=$actual[0]==='exception'?array_slice($actual,0,2):$actual;
    if ($expected!==$comparable) {
        // A mutant may return a bound handle instead of throwing. Avoid
        // exporting its complete object graph in the failure diagnostic.
        $diagnostic=$actual;
        if ($actual[0]==='success'&&is_object($actual[1])) {
            $diagnostic=['success','object('.$actual[1]::class.')'];
        }
        throw new RuntimeException($label.': '.var_export(['expected'=>$expected,'actual'=>$diagnostic],true));
    }
    return $value;
}
function ok(string $label,mixed $expected,callable $operation): mixed {
    return result($label,['success',$expected],$operation);
}
function rejects(string $label,string $type,callable $operation): void {
    result($label,['exception',$type],$operation);
}
function makeStorage(\Psr\Http\Message\StreamFactoryInterface $factory,?\Psr\Clock\ClockInterface $clock=null): MemoryFilesystem {
    $created=null;
    ok('storage construction',true,static function()use($factory,$clock,&$created){
        $created=new MemoryFilesystem($factory,$clock);
        return true;
    });
    if (!$created instanceof MemoryFilesystem) throw new LogicException('Missing constructed storage.');
    return $created;
}
function snapshot(MemoryFilesystem $fs): array {
    $entries=[];
    foreach ($fs->root->getIterator()->withMode(DirectoryTraversalMode::Recursive) as $entry) {
        $entries['/'.$entry->path->value]=$entry instanceof \Componenta\Filesystem\FileInterface?$entry->read():null;
    }
    ksort($entries,SORT_STRING);
    return $entries;
}

$fs=makeStorage($factory);
ok('root is an existing directory',true,static fn()=>$fs->root->exists());
ok('absent file',false,static fn()=>$fs->file('0')->exists());
ok('absent directory',false,static fn()=>$fs->directory('0')->exists());
rejects('read absent file',EntryNotFoundException::class,static fn()=>$fs->file('0')->read());
ok('mkdir',null,static fn()=>$fs->directory('0')->create());
ok('occupied directory is not a file',false,static fn()=>$fs->file('0')->exists());
ok('new directory empty',[],static fn()=>iterator_to_array($fs->directory('0'),false));
ok('new directory timestamps unavailable',[null,null,null],static function()use($fs){
    $m=$fs->directory('0')->metadata();return [$m->createdAt,$m->modifiedAt,$m->accessedAt];
});
rejects('directory read fails',EntryTypeMismatchException::class,static fn()=>$fs->file('0')->read());
rejects('missing parent',EntryNotFoundException::class,static fn()=>$fs->file('missing/f')->write('x'));
$empty=$fs->file('0/0');
ok('create empty file',null,static fn()=>$empty->writeWithMode('',WriteMode::Create));
ok('empty is not absence','',static fn()=>$empty->read());
ok('empty metadata',0,static fn()=>$empty->metadata()->size);
ok('empty file is not directory',false,static fn()=>$fs->directory('0/0')->exists());
rejects('wrong-kind parent',EntryTypeMismatchException::class,static fn()=>$fs->file('0/0/f')->write('x'));
rejects('wrong-kind recursive mkdir',EntryTypeMismatchException::class,static fn()=>$fs->directory('0/0/f')->create(true));
rejects('create file collision',EntryAlreadyExistsException::class,static fn()=>$empty->writeWithMode('overwritten',WriteMode::Create));
rejects('create directory collision',EntryAlreadyExistsException::class,static fn()=>$fs->file('0')->writeWithMode('overwritten',WriteMode::Create));
rejects('replace absent',EntryNotFoundException::class,static fn()=>$fs->file('absent')->writeWithMode('x',WriteMode::Replace));
ok('replace existing empty file',null,static fn()=>$empty->writeWithMode("a\0",WriteMode::Replace));
ok('append',null,static fn()=>$empty->append('b'));
ok('content and index', ['/0'=>null,'/0/0'=>"a\0b"], static fn()=>snapshot($fs));
rejects('cannot delete nonempty directory',DirectoryNotEmptyException::class,static fn()=>$fs->directory('0')->delete());
rejects('cannot delete file as directory',EntryTypeMismatchException::class,static fn()=>$fs->directory('0/0')->delete());
ok('no mutation after rejected operations',['/0'=>null,'/0/0'=>"a\0b"],static fn()=>snapshot($fs));
ok('recursive mkdir',null,static fn()=>$fs->directory('0/deep/leaf')->create(true));
ok('copy directory path','copy',static fn()=>$fs->directory('0')->copyTo(new StoragePath('copy'))->path->value);
ok('move directory path','moved',static fn()=>$fs->directory('0')->moveTo(new StoragePath('moved'))->path->value);
ok('subtree transfer preserves complete tree',[
    '/copy'=>null,'/copy/0'=>"a\0b",'/copy/deep'=>null,'/copy/deep/leaf'=>null,
    '/moved'=>null,'/moved/0'=>"a\0b",'/moved/deep'=>null,'/moved/deep/leaf'=>null,
],static fn()=>snapshot($fs));
rejects('same storage portable import',InvalidOperationException::class,static fn()=>$fs->directory('same')->importFrom($fs->directory('copy')));
$destination=makeStorage($factory);
rejects('aggregate limit prevents publication',SizeLimitExceededException::class,static fn()=>$destination->directory('tree')->importFrom($fs->directory('copy'),maxBytes:2));
ok('failed import leaves no partial tree',[],static fn()=>snapshot($destination));
ok('exact aggregate limit succeeds',null,static fn()=>$destination->directory('tree')->importFrom($fs->directory('copy'),maxBytes:3));
ok('import includes empty dirs and data',['/tree'=>null,'/tree/0'=>"a\0b",'/tree/deep'=>null,'/tree/deep/leaf'=>null],static fn()=>snapshot($destination));
ok('recursive deletion',null,static fn()=>$fs->directory('moved')->deleteRecursively());
ok('copy independent of deleted source',['/copy'=>null,'/copy/0'=>"a\0b",'/copy/deep'=>null,'/copy/deep/leaf'=>null],static fn()=>snapshot($fs));
ok('delete final tree',null,static fn()=>$fs->directory('copy')->deleteRecursively());
ok('tree empty again',[],static fn()=>snapshot($fs));

$clock=new class implements \Psr\Clock\ClockInterface {
    public function now(): DateTimeImmutable { return new DateTimeImmutable('2026-01-01T00:00:00Z'); }
};
$timed=makeStorage($factory,$clock);
ok('clocked root timestamp','2026-01-01',static fn()=>$timed->root->metadata()->createdAt?->format('Y-m-d'));
ok('clocked creation',null,static fn()=>$timed->file('0')->write(''));
ok('clocked file metadata',[0,'2026-01-01','2026-01-01'],static function()use($timed){
    $m=$timed->file('0')->metadata();return [$m->size,$m->createdAt?->format('Y-m-d'),$m->modifiedAt?->format('Y-m-d')];
});
ok('clocked exclusive directory creation',null,static fn()=>$timed->directory('exclusive')->createExclusive());
ok('exclusive creation metadata','2026-01-01',static fn()=>$timed->directory('exclusive')->metadata()->createdAt?->format('Y-m-d'));
ok('clocked directory copy','copied',static fn()=>$timed->directory('exclusive')->copyTo(new StoragePath('copied'))->path->value);
ok('copied directory metadata','2026-01-01',static fn()=>$timed->directory('copied')->metadata()->createdAt?->format('Y-m-d'));
// Optional logical byte quota: replacements reuse capacity, copies charge
// logical bytes even when PHP strings share storage, moves do not, and deletion
// releases exactly the content removed. Rejected operations preserve state.
rejects('negative quota',InvalidArgumentException::class,static fn()=>new MemoryFilesystem($factory,maxStoredBytes:-1));
$q=new MemoryFilesystem($factory,maxStoredBytes:5);
ok('configured quota',5,static fn()=>$q->maxStoredBytes);
ok('quota first file',null,static fn()=>$q->file('a')->write('abc'));
ok('quota exact total',null,static fn()=>$q->file('b')->write('xy'));
rejects('quota append refusal',SizeLimitExceededException::class,static fn()=>$q->file('a')->append('!'));
rejects('quota replacement refusal',SizeLimitExceededException::class,static fn()=>$q->file('a')->write('abcd'));
rejects('quota creation refusal',SizeLimitExceededException::class,static fn()=>$q->file('c')->write('!'));
ok('quota rejection leaves data',['/a'=>'abc','/b'=>'xy'],static fn()=>snapshot($q));
ok('quota replacement releases bytes',null,static fn()=>$q->file('a')->write('a'));
ok('quota native copy','c',static fn()=>$q->file('a')->copyTo(new StoragePath('c'))->path->value);
rejects('quota copy charges logical bytes',SizeLimitExceededException::class,static fn()=>$q->file('b')->copyTo(new StoragePath('overflow'))->path->value);
ok('quota move is free','moved',static fn()=>$q->file('c')->moveTo(new StoragePath('moved'))->path->value);
ok('quota append exact',null,static fn()=>$q->file('b')->append('z'));
rejects('quota full after append',SizeLimitExceededException::class,static fn()=>$q->file('b')->append('!'));
ok('quota deletion releases bytes',null,static fn()=>$q->file('a')->delete());
ok('quota released byte reused',null,static fn()=>$q->file('d')->write('d'));
ok('quota final namespace',['/b'=>'xyz','/d'=>'d','/moved'=>'a'],static fn()=>snapshot($q));

$treeQuota=new MemoryFilesystem($factory,maxStoredBytes:8);
ok('quota tree create',null,static fn()=>$treeQuota->directory('tree/sub')->create(true));
ok('quota tree content a',null,static fn()=>$treeQuota->file('tree/a')->write('1234'));
ok('quota tree content b',null,static fn()=>$treeQuota->file('tree/sub/b')->write('567'));
rejects('quota rejects complete tree copy',SizeLimitExceededException::class,static fn()=>$treeQuota->directory('tree')->copyTo(new StoragePath('copy'))->path->value);
ok('quota no partial tree copy',false,static fn()=>$treeQuota->directory('copy')->exists());
ok('quota tree move','moved',static fn()=>$treeQuota->directory('tree')->moveTo(new StoragePath('moved'))->path->value);
ok('quota recursive deletion',null,static fn()=>$treeQuota->directory('moved')->deleteRecursively());
ok('quota all tree capacity released',null,static fn()=>$treeQuota->file('all')->write('12345678'));

$zero=new MemoryFilesystem($factory,maxStoredBytes:0);
ok('zero quota empty file',null,static fn()=>$zero->file('empty')->write(''));
ok('zero quota empty file copy','copied',static fn()=>$zero->file('empty')->copyTo(new StoragePath('copied'))->path->value);
rejects('zero quota nonempty refusal',SizeLimitExceededException::class,static fn()=>$zero->file('empty')->append('a'));
$input=$factory->createStream('123456');
try {
    rejects('absolute stream quota',SizeLimitExceededException::class,static fn()=>$q->file('d')->writeStream($input));
    ok('quota failed stream remains caller-owned',true,static fn()=>$input->isReadable());
} finally { $input->close(); }
ok('quota failed stream preserves old data','d',static fn()=>$q->file('d')->read());

// Reentrant clock code can consume capacity between import preparation and
// publication. Only the competing operation may commit if quota is exhausted.
$source=new MemoryFilesystem($factory);
$source->directory('tree')->create();
$source->file('tree/a')->write('1234');
$reentrantClock=new class implements \Psr\Clock\ClockInterface {
    public ?Closure $before=null;
    public function now(): DateTimeImmutable {
        $callback=$this->before;$this->before=null;
        if ($callback!==null) $callback();
        return new DateTimeImmutable('2026-01-01T00:00:00Z');
    }
};
$importQuota=new MemoryFilesystem($factory,$reentrantClock,maxStoredBytes:5);
$reentrantClock->before=static fn()=>$importQuota->file('competing')->write('xx');
rejects('quota rechecked after import callbacks',SizeLimitExceededException::class,static fn()=>$importQuota->directory('import')->importFrom($source->directory('tree')));
ok('quota late failure preserves only competing data',['/competing'=>'xx'],static fn()=>snapshot($importQuota));
ok('quota remove competitor',null,static fn()=>$importQuota->file('competing')->delete());
rejects('import explicit budget tighter than quota',SizeLimitExceededException::class,static fn()=>$importQuota->directory('import')->importFrom($source->directory('tree'),maxBytes:3));
ok('quota import exact content',null,static fn()=>$importQuota->directory('import')->importFrom($source->directory('tree'),maxBytes:4));
rejects('quota import charges total',SizeLimitExceededException::class,static fn()=>$importQuota->file('extra')->write('xx'));
ok('quota import data',['/import'=>null,'/import/a'=>'1234'],static fn()=>snapshot($importQuota));
// Absolute and remaining capacity are distinct. Exact import must be valid
// even when the remaining capacity becomes zero, including empty trees.
$exactImport=new MemoryFilesystem($factory,maxStoredBytes:5);
ok('exact import existing byte',null,static fn()=>$exactImport->file('existing')->write('x'));
ok('exact remaining import',null,static fn()=>$exactImport->directory('import')->importFrom($source->directory('tree')));
rejects('exact import leaves no capacity',SizeLimitExceededException::class,static fn()=>$exactImport->file('extra')->write('x'));
$source->directory('empty')->create();$source->file('empty/a')->write('');
ok('zero remaining empty tree import',null,static fn()=>$exactImport->directory('empty')->importFrom($source->directory('empty')));
ok('zero quota empty tree import',null,static fn()=>$zero->directory('empty-tree')->importFrom($source->directory('empty')));
rejects('zero quota nonempty tree import',SizeLimitExceededException::class,static fn()=>$zero->directory('overflow')->importFrom($source->directory('tree')));
ok('exact import preserves content',['/empty'=>null,'/empty/a'=>'','/existing'=>'x','/import'=>null,'/import/a'=>'1234'],static fn()=>snapshot($exactImport));
// Compare the previous and current store on mixed trees under a byte quota.
// Public namespace reads below are independent of the child-index storage.
require __DIR__.'/Fixtures/PreviousMemoryStore.php';
$types=[\Componenta\Filesystem\Memory\PreviousMemoryStore::class,\Componenta\Filesystem\Memory\MemoryStore::class];
$stores=array_map(static fn(string $class)=>new $class($clock,64),$types);
function storeSnapshot(object $store):array{
    $queue=[new StoragePath()];$snapshot=[];
    for($i=0;$i<count($queue);++$i){
        foreach($store->children($queue[$i]) as [$path,$directory]){
            if(isset($snapshot[$path->value]))throw new RuntimeException('Duplicate child index.');
            $metadata=$directory?$store->directoryMetadata($path):$store->metadata($path);
            $snapshot[$path->value]=[$directory,$directory?null:$store->read($path),
                $directory?null:$metadata->size,$metadata->createdAt?->format('U.u'),
                $metadata->modifiedAt?->format('U.u'),$metadata->accessedAt?->format('U.u')];
            if($directory)$queue[]=$path;
        }
    }
    return $snapshot;
}
$importFixture=new MemoryFilesystem($factory);
$importFixture->directory('src/0/é')->create(true);
$importFixture->directory('src/empty')->create();
$importFixture->file('src/0/é/0')->write("binary\0");
$importFixture->file('src/empty-file')->write('');
$sequence=[
    static fn($s)=>$s->createDirectory(new StoragePath('0/é/深'),true),
    static fn($s)=>$s->createDirectory(new StoragePath('1'),false),
    static fn($s)=>$s->write(new StoragePath('0/é/深/0'),"a\0b",WriteMode::Create),
    static fn($s)=>$s->write(new StoragePath('0/é/1'),'',WriteMode::Create),
    static fn($s)=>$s->write(new StoragePath('1/0'),'keep',WriteMode::Create),
    static fn($s)=>$s->transfer(new StoragePath('0'),new StoragePath('copy'),true,false),
    static fn($s)=>$s->transfer(new StoragePath('0/é'),new StoragePath('1/移動'),true,true),
    static fn($s)=>$s->delete(new StoragePath('0'),true,true),
    static fn($s)=>$s->delete(new StoragePath('1/移動/深/0'),false),
    static fn($s)=>$s->delete(new StoragePath('1/移動'),true,true),
    static fn($s)=>$s->delete(new StoragePath('copy'),true,true),
    static fn($s)=>$s->write(new StoragePath('1/full'),str_repeat('x',60),WriteMode::Create),
    static fn($s)=>$s->append(new StoragePath('1/full'),'!'),
    static fn($s)=>$s->delete(new StoragePath('1'),true,true),
    static fn($s)=>$s->write(new StoragePath('0'),str_repeat('x',64),WriteMode::Create),
    static fn($s)=>$s->delete(new StoragePath('0'),false),
    // A late destination-path failure must leave the entire source intact.
    static fn($s)=>$s->createDirectory(new StoragePath('path/sub'),true),
    static fn($s)=>$s->write(new StoragePath('path/sub/f'),'x',WriteMode::Create),
    static fn($s)=>$s->transfer(new StoragePath('path'),new StoragePath(str_repeat('x',4096)),true,false),
    static fn($s)=>$s->transfer(new StoragePath('path'),new StoragePath(str_repeat('x',4096)),true,true),
    static fn($s)=>$s->delete(new StoragePath('path'),true,true),
    // Entry and byte budgets fail before any target becomes visible.
    static fn($s)=>$s->importTree($importFixture->directory('src'),new StoragePath('import'),3,null),
    static fn($s)=>$s->importTree($importFixture->directory('src'),new StoragePath('import'),null,6),
    static fn($s)=>$s->importTree($importFixture->directory('src'),new StoragePath('import'),6,7),
    static fn($s)=>$s->importTree($importFixture->directory('src'),new StoragePath('import'),null,null),
    static fn($s)=>$s->write(new StoragePath('full'),str_repeat('x',58),WriteMode::Create),
    static fn($s)=>$s->write(new StoragePath('full'),str_repeat('x',57),WriteMode::Create),
    static fn($s)=>$s->delete(new StoragePath('import'),true,true),
    static fn($s)=>$s->delete(new StoragePath('full'),false),
];
foreach($sequence as $step=>$operation){
    $observed=[];
    foreach($stores as $store){
        try{$operation($store);$outcome=['ok'];}
        catch(Throwable $e){$outcome=[$e::class,$e->getMessage()];}
        $observed[]=[$outcome,storeSnapshot($store)];
    }
    ok('store differential step '.$step,$observed[0],static fn()=>$observed[1]);
}
ok('store root remains empty',[],static fn()=>storeSnapshot($stores[1]));

// Parent-key reuse is operation-local. Alternate sibling groups, numeric
// and Unicode parents, then verify every group independently after copy,
// move, import and quota release.
$groups=new MemoryFilesystem($factory);
$groups->directory('source')->create();
foreach(['0','00','é','😀'] as $name){
    $groups->directory('source/'.$name)->create();
    foreach(['0','1','é'] as $file)$groups->file('source/'.$name.'/'.$file)->write($name."\0".$file);
}
$parentSequence=[
    static fn($s)=>$s->importTree($groups->directory('source'),new StoragePath('tree'),null,null),
    static fn($s)=>$s->transfer(new StoragePath('tree'),new StoragePath('copy'),true,false),
    static fn($s)=>$s->transfer(new StoragePath('copy'),new StoragePath('moved'),true,true),
    static fn($s)=>$s->delete(new StoragePath('tree'),true,true),
    static fn($s)=>$s->delete(new StoragePath('moved'),true,true),
    static fn($s)=>$s->write(new StoragePath('all'),str_repeat('x',256),WriteMode::Create),
    static fn($s)=>$s->delete(new StoragePath('all'),false),
];
$groupStores=array_map(static fn(string $class)=>new $class($clock,256),$types);
foreach($parentSequence as $step=>$operation){
    $observed=[];
    foreach($groupStores as $store){
        try{$operation($store);$outcome=['ok'];}
        catch(Throwable $e){$outcome=[$e::class,$e->getMessage()];}
        $observed[]=[$outcome,storeSnapshot($store)];
    }
    ok('parent group differential step '.$step,$observed[0],static fn()=>$observed[1]);
}
ok('all groups removed',[],static fn()=>storeSnapshot($groupStores[1]));

// Paths may be constructed while PCRE is healthy and used after runtime
// configuration changes. A failed parent derivation must not delete content
// or release logical quota before it is reported to the caller.
$atomic=new MemoryFilesystem($factory,maxStoredBytes:4);
$atomic->directory('tree/sub')->create(true);
$atomic->file('tree/sub/f')->write('abc');
$atomic->file('single')->write('x');
$single=$atomic->file('single');
$tree=$atomic->directory('tree');
$emptyDir=$atomic->directory('empty');$emptyDir->create();
$before=snapshot($atomic);
$oldLimit=ini_get('pcre.backtrack_limit');
if($oldLimit!==false&&ini_set('pcre.backtrack_limit','0')!==false){
    $errors=[];
    try{
        if(preg_match('//u','')!==1){
            foreach([static fn()=>$single->delete(),static fn()=>$tree->deleteRecursively(),static fn()=>$emptyDir->delete()] as $operation){
                try{$operation();$errors[]='success';}
                catch(Throwable $e){$errors[]=$e::class;}
            }
        }
    }finally{ini_set('pcre.backtrack_limit',$oldLimit);}
    if($errors!==[]){
        ok('parent validation rejects before deletion',array_fill(0,3,\Componenta\Filesystem\Exception\InvalidPathException::class),static fn()=>$errors);
        ok('failed parent derivation preserves all data',$before,static fn()=>snapshot($atomic));
        rejects('failed parent derivation preserves quota',SizeLimitExceededException::class,static fn()=>$atomic->file('extra')->write('x'));
    }else{
        echo "NOTE: PCRE admission did not fail under the reduced limit on this runtime.\n";
    }
}

// A ClockInterface can return a DateTimeImmutable subclass that skipped
// the parent constructor. PHP's type system admits it, but copying its
// time value raises DateObjectError. The clock must fail before mutation.
$invalidClock=new class implements \Psr\Clock\ClockInterface {
    public bool $invalid=false;
    public int $calls=0;
    public function now():DateTimeImmutable{
        ++$this->calls;
        return $this->invalid
            ?new class extends DateTimeImmutable { public function __construct(){} }
            :new DateTimeImmutable('2026-12-04T00:00:00Z');
    }
};
$clockOperations=[
    'file deletion'=>static fn($s)=>$s->file('file')->delete(),
    'empty directory deletion'=>static fn($s)=>$s->directory('empty')->delete(),
    'tree deletion'=>static fn($s)=>$s->directory('tree')->deleteRecursively(),
    'file move'=>static fn($s)=>$s->file('file')->moveTo(new StoragePath('moved')),
    'tree move'=>static fn($s)=>$s->directory('tree')->moveTo(new StoragePath('moved')),
    'file replacement'=>static fn($s)=>$s->file('file')->write('xy'),
    'file creation'=>static fn($s)=>$s->file('new')->write(''),
    'append'=>static fn($s)=>$s->file('file')->append(''),
    'exclusive mkdir'=>static fn($s)=>$s->directory('new')->createExclusive(),
    'recursive mkdir'=>static fn($s)=>$s->directory('new/sub')->create(true),
    'copy empty directory'=>static fn($s)=>$s->directory('empty')->copyTo(new StoragePath('copied')),
    'import empty directory'=>static fn($s)=>$s->directory('imported')->importFrom($groups->directory('source/0'),maxBytes:0),
];
foreach($clockOperations as $name=>$operation){
    $invalidClock->invalid=false;
    $s=new MemoryFilesystem($factory,$invalidClock,maxStoredBytes:4);
    $s->file('file')->write('x');
    $s->directory('empty')->create();
    $s->directory('tree/sub')->create(true);
    $s->file('tree/sub/f')->write('abc');
    // Keep an independent empty source so import reaches clock sampling.
    $source=new MemoryFilesystem($factory);
    $source->directory('empty')->create();
    if($name==='import empty directory')$operation=static fn($s)=>$s->directory('imported')->importFrom($source->directory('empty'),maxBytes:0);
    $before=snapshot($s);
    $rootMetadata=$s->root->metadata();
    $calls=$invalidClock->calls;
    $invalidClock->invalid=true;
    try{
        rejects('invalid clock: '.$name,\DateObjectError::class,static function()use($operation,$s):void{$operation($s);});
    }finally{$invalidClock->invalid=false;}
    ok('clock sampled once: '.$name,$calls+1,static fn()=>$invalidClock->calls);
    ok('invalid clock leaves namespace: '.$name,$before,static fn()=>snapshot($s));
    ok('invalid clock leaves root timestamps: '.$name,$rootMetadata,static fn()=>$s->root->metadata());
    rejects('invalid clock leaves quota: '.$name,SizeLimitExceededException::class,static fn()=>$s->file('extra')->write('x'));
    $s->directory('tree')->deleteRecursively();
    $s->file('replacement')->write('abc');
    ok('quota reused after clock recovery: '.$name,'abc',static fn()=>$s->file('replacement')->read());
}

printf("PASS memory public store invariants: %d checks\n",$checks);
