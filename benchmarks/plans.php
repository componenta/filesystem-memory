<?php

declare(strict_types=1);

use Componenta\Filesystem\{StoragePath,WriteMode};
use Componenta\Filesystem\Exception\SizeLimitExceededException;
use Componenta\Filesystem\Memory\{MemoryFilesystem,MemoryStore,PreviousPlanMemoryStore,PreviousPackedMemoryStore};

require dirname(__DIR__).'/vendor/autoload.php';
require __DIR__.'/Fixtures/PreviousPlanMemoryStore.php';
require __DIR__.'/Fixtures/PreviousPackedMemoryStore.php';

$count=20000;
$factory=new \GuzzleHttp\Psr7\HttpFactory();
$source=new MemoryFilesystem($factory);
$source->directory('tree/0/é')->create(true);
for($i=0;$i<$count;++$i)$source->file('tree/0/é/f-'.$i)->write('x');
$classes=['previous'=>PreviousPlanMemoryStore::class,'packed'=>PreviousPackedMemoryStore::class,'current'=>MemoryStore::class];
$report=[];
foreach(['move','copy','import'] as $operation){
    $samples=['previous'=>[],'packed'=>[],'current'=>[]];$peaks=$samples;
    $capacity=$operation==='copy'?2*$count:$count;
    for($round=-1;$round<7;++$round){
        // Rotate all three variants rather than always timing packed second.
        $offset=($round+1)%count($classes);
        $variants=array_slice($classes,$offset,null,true)+array_slice($classes,0,$offset,true);
        foreach($variants as $variant=>$class){
            $store=new $class(null,$capacity);
            if($operation!=='import'){
                $store->createDirectory(new StoragePath('tree/0/é'),true);
                for($i=0;$i<$count;++$i)$store->write(new StoragePath('tree/0/é/f-'.$i),'x',WriteMode::Create);
            }
            memory_reset_peak_usage();$baseline=memory_get_usage();$start=hrtime(true);
            if($operation==='import')$store->importTree($source->directory('tree'),new StoragePath('target'),null,$count);
            else $store->transfer(new StoragePath('tree'),new StoragePath('target'),true,$operation==='move');
            $elapsed=(hrtime(true)-$start)/1e9;
            $peak=max(0,memory_get_peak_usage()-$baseline);
            if($store->exists(new StoragePath('tree'),true)!==($operation==='copy'))throw new RuntimeException('Unexpected source state.');
            $seen=0;
            foreach($store->children(new StoragePath('target/0/é')) as [$path,$directory]){
                if($directory||$store->read($path)!=='x'||$path->basename!=='f-'.$seen)throw new RuntimeException('Invalid planned content/order.');
                ++$seen;
            }
            if($seen!==$count)throw new RuntimeException('Invalid planned count.');
            try{
                $store->write(new StoragePath('excess'),'x',WriteMode::Create);
                throw new RuntimeException('Quota was not charged.');
            }catch(SizeLimitExceededException){}
            $store->delete(new StoragePath('target'),true,true);
            if($operation==='copy')$store->delete(new StoragePath('tree'),true,true);
            if(iterator_to_array($store->children(new StoragePath()),false)!==[])throw new RuntimeException('Stale child index.');
            $store->write(new StoragePath('capacity'),str_repeat('x',$capacity),WriteMode::Create);
            unset($store);
            if($round>=0){$samples[$variant][]=$elapsed;$peaks[$variant][]=$peak;}
        }
    }
    $medians=[];foreach($samples as $variant=>$times){sort($times,SORT_NUMERIC);$medians[$variant]=$times[3];}
    $report[$operation]=['entries'=>$count,'medianSeconds'=>$medians,'samplesSeconds'=>$samples,'peakAdditionalPhpBytes'=>$peaks];
    printf("MEMORY PLAN BENCH %s: previous %.3f ms; packed %.3f ms; current %.3f ms; packed speedup %.3fx; peak bytes %d -> %d -> %d\n",$operation,1000*$medians['previous'],1000*$medians['packed'],1000*$medians['current'],$medians['packed']/$medians['current'],max($peaks['previous']),max($peaks['packed']),max($peaks['current']));
}
$output=dirname(__DIR__).'/.coverage';
if(!is_dir($output)&&!mkdir($output,0700))throw new RuntimeException('Cannot create report directory.');
$json=json_encode(['php'=>PHP_VERSION,'samplesPerCase'=>7,'cases'=>$report],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT)."\n";
if(file_put_contents($output.'/plan-benchmark.json',$json)!==strlen($json))throw new RuntimeException('Cannot save report.');
