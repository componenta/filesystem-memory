<?php

declare(strict_types=1);

use Componenta\Filesystem\{DirectoryTraversalMode, FileInterface, StoragePath, WriteMode};
use Componenta\Filesystem\Exception\{DirectoryNotEmptyException, EntryAlreadyExistsException, EntryNotFoundException, EntryTypeMismatchException, SizeLimitExceededException, TraversalLimitExceededException};
use Componenta\Filesystem\Memory\MemoryFilesystem;

error_reporting(E_ALL);
set_error_handler(static function(int $severity,string $message,string $file,int $line):bool{
    if(!(error_reporting()&$severity))return false;
    throw new ErrorException($message,0,$severity,$file,$line);
});
require getenv('COMPONENTA_TEST_AUTOLOAD')?:dirname(__DIR__).'/vendor/autoload.php';
$factory=new GuzzleHttp\Psr7\HttpFactory();

function pick(array $values):mixed{return $values[mt_rand(0,count($values)-1)];}
function bytesUsed(array $model):int{
    $bytes=0;foreach($model as $value)if($value!==null)$bytes+=strlen($value);
    return $bytes;
}
function checked(bool $condition,string $label):void{
    ++$GLOBALS['checks'];
    if(!$condition)throw new RuntimeException($label);
}
function observe(callable $operation):array{
    try{return ['ok',$operation()];}
    catch(Throwable $e){return ['error',$e::class];}
}
function namespaceSnapshot(MemoryFilesystem $fs):array{
    $observed=[];
    foreach($fs->root->getIterator()->withMode(DirectoryTraversalMode::Recursive) as $entry){
        $key='/'.$entry->path->value;
        checked(!array_key_exists($key,$observed),'Duplicate indexed entry: '.$key);
        if($entry instanceof FileInterface){
            $value=$entry->read();
            checked($entry->metadata()->size===strlen($value),'Metadata size mismatch: '.$key);
            $observed[$key]=$value;
        }else $observed[$key]=null;
    }
    ksort($observed,SORT_STRING);
    return $observed;
}
function treeSubset(array $model,string $key):array{
    return array_filter($model,static fn(string $p):bool=>$p===$key||str_starts_with($p,$key.'/'),ARRAY_FILTER_USE_KEY);
}
function writeFailure(bool $exists,bool $directory,WriteMode $mode):?string{
    if($exists&&$mode===WriteMode::Create)return EntryAlreadyExistsException::class;
    if($directory)return EntryTypeMismatchException::class;
    if(!$exists&&$mode===WriteMode::Replace)return EntryNotFoundException::class;
    return null;
}

$checks=0;$operations=0;
$source=new MemoryFilesystem($factory);
$source->directory('source/empty')->create(true);
$source->directory('source/0')->create();
$source->file('source/0/é')->write("a\0b");
$source->file('source/f')->write('');
$importData=[''=>null,'/empty'=>null,'/0'=>null,'/0/é'=>"a\0b",'/f'=>''];

foreach([0,1,7,32,128] as $quota){
    foreach([1729,9157,62097] as $seed){
        mt_srand($seed);$fs=new MemoryFilesystem($factory,maxStoredBytes:$quota);
        // Flat, independent model. It has no indexes or incremental quota.
        $model=[];
        for($step=0;$step<250;++$step){
            ++$operations;
            $dirs=[''];$files=[];$nonRootDirs=[];
            foreach($model as $key=>$value){
                $path=substr($key,1);
                if($value===null){$dirs[]=$path;$nonRootDirs[]=$path;}else $files[]=$path;
            }
            $parent=pick($dirs);
            if(substr_count($parent,'/')>=4)$parent='';
            $name=pick(['0','00','1','a','b','é','😀','.hidden']);
            $path=$parent===''?$name:$parent.'/'.$name;$key='/'.$path;
            $exists=array_key_exists($key,$model);$directory=$exists&&$model[$key]===null;
            $candidate=$model;$expected=['ok',null];
            $action=mt_rand(0,10);
            if(count($model)>60)$action=$nonRootDirs!==[]?4:5;
            if($action===0||$action===1){
                $exclusive=$action===1;
                $operation=$exclusive?static fn()=>$fs->directory($path)->createExclusive():static fn()=>$fs->directory($path)->create();
                if($exists&&$exclusive)$expected=['error',EntryAlreadyExistsException::class];
                elseif($exists&&!$directory)$expected=['error',EntryTypeMismatchException::class];
                else $candidate[$key]=null;
            }elseif($action===2||$action===9){
                $mode=pick(WriteMode::cases());
                $bytes=substr(pack('N',mt_rand())."\0\n".pack('N',mt_rand()),0,mt_rand(0,10));
                $limit=pick([null,0,strlen($bytes),max(0,strlen($bytes)-1)]);
                if($action===9){
                    $operation=static function()use($fs,$factory,$path,$bytes,$mode,$limit):void{
                        $stream=$factory->createStream('prefix'.$bytes);$stream->seek(6);
                        try{$fs->file($path)->writeStreamWithMode($stream,$mode,$limit);}
                        finally{try{checked($stream->isReadable(),'Input stream closed by adapter.');}finally{$stream->close();}}
                    };
                    // Memory consumes input before namespace admission and
                    // independently caps it by the absolute quota.
                    $failure=strlen($bytes)>min($quota,$limit??$quota)?SizeLimitExceededException::class:writeFailure($exists,$directory,$mode);
                }else{
                    $operation=static fn()=>$fs->file($path)->writeWithMode($bytes,$mode);
                    $failure=writeFailure($exists,$directory,$mode);
                }
                if($failure!==null)$expected=['error',$failure];else $candidate[$key]=$bytes;
            }elseif($action===3){
                $bytes=substr(pack('N',mt_rand()),0,mt_rand(0,4));
                $operation=static fn()=>$fs->file($path)->append($bytes);
                if($directory)$expected=['error',EntryTypeMismatchException::class];
                else $candidate[$key]=($candidate[$key]??'').$bytes;
            }elseif($action===4&&$nonRootDirs!==[]){
                $path=pick($nonRootDirs);$key='/'.$path;$subset=treeSubset($model,$key);
                $recursive=mt_rand(0,1)===1||count($model)>60;
                $operation=$recursive?static fn()=>$fs->directory($path)->deleteRecursively():static fn()=>$fs->directory($path)->delete();
                if(!$recursive&&count($subset)>1)$expected=['error',DirectoryNotEmptyException::class];
                else foreach($subset as $child=>$_)unset($candidate[$child]);
            }elseif($action===6&&($files!==[]||$nonRootDirs!==[])){
                $isDirectory=$nonRootDirs!==[]&&($files===[]||mt_rand(0,1)===1);
                $from=pick($isDirectory?$nonRootDirs:$files);$fromKey='/'.$from;
                $target='transfer-'.$step;$targetKey='/'.$target;
                $move=mt_rand(0,1)===1;
                $operation=static function()use($fs,$isDirectory,$from,$target,$move):string{
                    $entry=$isDirectory?$fs->directory($from):$fs->file($from);
                    return ($move?$entry->moveTo(new StoragePath($target)):$entry->copyTo(new StoragePath($target)))->path->value;
                };
                $subset=treeSubset($model,$fromKey);
                foreach($subset as $child=>$value)$candidate[$targetKey.substr($child,strlen($fromKey))]=$value;
                if($move)foreach($subset as $child=>$_)unset($candidate[$child]);
                $expected=['ok',$target];
            }elseif($action===7){
                $target='import-'.$step;$targetKey='/'.$target;
                $maxEntries=pick([null,1,4,5,6]);$maxBytes=pick([null,0,2,3,4]);
                $operation=static fn()=>$fs->directory($target)->importFrom($source->directory('source'),$maxEntries,$maxBytes);
                if($maxEntries!==null&&$maxEntries<count($importData))$expected=['error',TraversalLimitExceededException::class];
                elseif($maxBytes!==null&&bytesUsed($importData)>$maxBytes)$expected=['error',SizeLimitExceededException::class];
                else foreach($importData as $suffix=>$value)$candidate[$targetKey.$suffix]=$value;
            }elseif($action===8&&$files!==[]){
                $from=pick($files);$value=$model['/'.$from];$offset=mt_rand(0,10);$length=mt_rand(0,8);
                $operation=static fn()=>$fs->file($from)->readRange($offset,$length);
                $expected=['ok',substr($value,$offset,$length)];
            }else{
                $operation=static fn()=>$fs->file($path)->delete();
                if($directory)$expected=['error',EntryTypeMismatchException::class];
                else unset($candidate[$key]);
            }

            // Recompute total bytes from the full model, not a mirrored
            // remaining-capacity algorithm. Publish candidate only on success.
            if($expected[0]==='ok'&&bytesUsed($candidate)>$quota)$expected=['error',SizeLimitExceededException::class];
            if($expected[0]==='ok')$model=$candidate;
            $label='quota '.$quota.' seed '.$seed.' step '.$step.' action '.$action;
            $actual=observe($operation);
            checked($actual===$expected,$label.' outcome '.var_export([$expected,$actual],true));
            ksort($model,SORT_STRING);
            checked(namespaceSnapshot($fs)===$model,$label.' namespace mismatch');

            // Probe exact remaining capacity without reading private state.
            $free=$quota-bytesUsed($model);
            $probe=$fs->file('__quota_probe__');
            $probe->writeWithMode(str_repeat('x',$free),WriteMode::Create);
            checked(observe(static fn()=>$probe->append('!'))===['error',SizeLimitExceededException::class],$label.' quota exceeded');
            checked($probe->read()===str_repeat('x',$free),$label.' failed append changed content');
            $probe->delete();
            checked(namespaceSnapshot($fs)===$model,$label.' quota probe changed namespace');
        }
    }
}
printf("PASS independent quota model: %d operations, %d assertions\n",$operations,$checks);
