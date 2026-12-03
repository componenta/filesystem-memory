<?php

declare(strict_types=1);

use Componenta\Filesystem\{StoragePath,WriteMode};
use Componenta\Filesystem\Memory\{MemoryStore,PreviousMemoryStore};

require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/tests/Fixtures/PreviousMemoryStore.php';

$count=20000;$samplesPerCase=7;
$classes=['previous'=>PreviousMemoryStore::class,'current'=>MemoryStore::class];
$report=[];
foreach(['delete','move'] as $operation){
    $samples=['previous'=>[],'current'=>[]];$peaks=$samples;
    for($round=-1;$round<$samplesPerCase;++$round){
        $variants=$round%2===0?$classes:array_reverse($classes,true);
        foreach($variants as $variant=>$class){
            $store=new $class(null,$count);
            $store->createDirectory(new StoragePath('tree/0/é'),true);
            for($i=0;$i<$count;++$i)$store->write(new StoragePath('tree/0/é/f-'.$i),'x',WriteMode::Create);
            memory_reset_peak_usage();$baseline=memory_get_usage();$start=hrtime(true);
            if($operation==='delete')$store->delete(new StoragePath('tree'),true,true);
            else $store->transfer(new StoragePath('tree'),new StoragePath('moved'),true,true);
            $elapsed=(hrtime(true)-$start)/1e9;
            $peak=max(0,memory_get_peak_usage()-$baseline);
            if($store->exists(new StoragePath('tree'),true))throw new RuntimeException('Source remains.');
            if($operation==='move'){
                $n=0;
                foreach($store->children(new StoragePath('moved/0/é')) as [$path,$directory]){
                    if($directory||$store->read($path)!=='x')throw new RuntimeException('Invalid moved data.');
                    ++$n;
                }
                if($n!==$count)throw new RuntimeException('Invalid moved count.');
                $store->delete(new StoragePath('moved'),true,true);
            }
            if(iterator_to_array($store->children(new StoragePath()),false)!==[])throw new RuntimeException('Stale child index.');
            $store->write(new StoragePath('capacity'),str_repeat('x',$count),WriteMode::Create);
            unset($store);
            if($round>=0){$samples[$variant][]=$elapsed;$peaks[$variant][]=$peak;}
        }
    }
    $medians=[];foreach($samples as $variant=>$times){sort($times,SORT_NUMERIC);$medians[$variant]=$times[3];}
    $report[$operation]=['entries'=>$count,'medianSeconds'=>$medians,'samplesSeconds'=>$samples,'peakAdditionalPhpBytes'=>$peaks];
    printf("MEMORY TREE BENCH %s: previous %.3f ms; current %.3f ms; speedup %.3fx; peak bytes %d -> %d\n",$operation,1000*$medians['previous'],1000*$medians['current'],$medians['previous']/$medians['current'],max($peaks['previous']),max($peaks['current']));
}
$output=dirname(__DIR__).'/.coverage';
if(!is_dir($output)&&!mkdir($output,0700))throw new RuntimeException('Cannot create report directory.');
$json=json_encode(['php'=>PHP_VERSION,'samplesPerCase'=>$samplesPerCase,'cases'=>$report],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT)."\n";
if(file_put_contents($output.'/tree-benchmark.json',$json)!==strlen($json))throw new RuntimeException('Cannot save report.');
