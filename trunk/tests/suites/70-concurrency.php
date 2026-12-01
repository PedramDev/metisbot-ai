<?php
require_once __DIR__.'/../harness/framework.php';

function cencoded($value) { return json_encode(array('value' => $value)); }
function cstate() {
    $f = tempnam(sys_get_temp_dir(), 'metisbot-concurrency-');
    file_put_contents($f, json_encode(array(
        'config' => array(
            'storage_schema_version' => cencoded('1.9.7'),
            'webhook_db_version' => cencoded('1.7.0'),
        ),
        'runtime' => array(),
        'locks' => array(),
        'counters' => array(),
        'queue' => array(),
        'sync' => array(),
        'next_id' => 1,
    )));
    return $f;
}
function spawn_many($mode,$state,$args){$procs=array();foreach($args as $arg){$cmd=array(PHP_BINARY,__DIR__.'/../concurrency/worker.php',$mode,$state,(string)$arg);$desc=array(0=>array('pipe','r'),1=>array('pipe','w'),2=>array('pipe','w'));$p=proc_open($cmd,$desc,$pipes);if(!is_resource($p))throw new RuntimeException('proc_open failed');fclose($pipes[0]);$procs[]=array($p,$pipes,$arg);} $out=array();foreach($procs as [$p,$pipes,$arg]){$stdout=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$rc=proc_close($p);if($rc!==0)throw new RuntimeException("worker $mode/$arg rc=$rc stderr=$stderr");$out[$arg]=trim($stdout);}return $out;}
function read_state($f){return json_decode(file_get_contents($f),true);}


test_case('24 independent processes contend for one actual MetisBot lease and exactly one wins',function(){
    $f=cstate();
    try{
        $out=spawn_many('lock',$f,range(1,24));
        $wins=count(array_filter($out,fn($x)=>$x==='ACQUIRED'));
        $blocked=count(array_filter($out,fn($x)=>$x==='BLOCKED'));
        assert_same(1,$wins);assert_same(23,$blocked);
        $s=read_state($f);assert_count(1,$s['locks']);assert_true(isset($s['locks']['concurrency']));
    }finally{@unlink($f);}
});

test_case('40 concurrent cursor allocations are globally unique gap-free and persisted',function(){
    $f=cstate();
    try{
        $out=spawn_many('cursor',$f,range(1,40));$vals=array_map('intval',array_values($out));sort($vals);
        assert_same(range(1,40),$vals);assert_same(40,count(array_unique($vals)));
        $s=read_state($f);assert_same(40,(int)$s['counters']['webhook_cursor']);
    }finally{@unlink($f);}
});

test_case('40 concurrent latest-wins upserts keep one stable queue row without duplicates',function(){
    $f=cstate();try{$out=spawn_many('upsert',$f,range(1,40));foreach($out as $line)assert_matches('/^ID=1;SEQ=\d+$/',$line);$s=read_state($f);assert_count(1,$s['queue']);$row=$s['queue']['product:42'];assert_same(1,$row['id']);assert_same('product:42',$row['dedupe_key']);assert_same('pending',$row['status']);$payload=json_decode($row['payload'],true);assert_same($row['event_cursor'],$payload['seq']);assert_true($row['event_cursor']>=1&&$row['event_cursor']<=40);}finally{@unlink($f);}
});

test_case('24 processes racing to take over one expired lease still produce exactly one owner',function(){
    $f=cstate();
    try{
        $s=read_state($f);
        $s['locks']['concurrency']=array('lock_key'=>'concurrency','token'=>'expired-owner','expires_at'=>time()-30,'heartbeat_at'=>time()-60,'updated_at_gmt'=>gmdate('Y-m-d H:i:s',time()-60));
        file_put_contents($f,json_encode($s));
        $out=spawn_many('lock',$f,range(1,24));
        $wins=count(array_filter($out,fn($x)=>$x==='ACQUIRED'));$blocked=count(array_filter($out,fn($x)=>$x==='BLOCKED'));
        assert_same(1,$wins);assert_same(23,$blocked);
        $after=read_state($f);$lease=$after['locks']['concurrency'];
        assert_true(is_array($lease));assert_true($lease['token']!=='expired-owner');assert_true((int)$lease['expires_at']>=time());
    }finally{@unlink($f);}
});

test_case('40 concurrent upserts for distinct dedupe keys preserve every object exactly once',function(){
    $f=cstate();
    try{
        $out=spawn_many('upsert-key',$f,range(1,40));assert_count(40,$out);$s=read_state($f);assert_count(40,$s['queue']);$ids=array();
        foreach(range(1,40) as $i){$key='product:'.$i;assert_true(isset($s['queue'][$key]),$key.' missing');$row=$s['queue'][$key];assert_same($i,$row['event_cursor']);assert_same($i,$row['object_id']);assert_same('pending',$row['status']);$ids[]=(int)$row['id'];}
        assert_same(40,count(array_unique($ids)));
    }finally{@unlink($f);}
});

test_case('24 concurrent half-open circuit contenders allow exactly one platform probe',function(){
    $f=cstate();
    try{
        $s=read_state($f);
        $state=array('state'=>'open','reason'=>'transient_failure_streak','failureStreak'=>3,'openCount'=>1,'openUntil'=>time()-1,'lastFailureAt'=>time()-60,'lastSuccessAt'=>0,'lastHttpStatus'=>503,'lastError'=>'temporary');
        $s['runtime']['platform_circuit']=array('state_value'=>cencoded($state),'expires_at_gmt'=>null,'updated_at_gmt'=>gmdate('Y-m-d H:i:s'));
        file_put_contents($f,json_encode($s));
        $out=spawn_many('circuit-probe',$f,range(1,24));
        $allowed=count(array_filter($out,fn($x)=>$x==='ALLOWED;STATE=half-open'));$blocked=count(array_filter($out,fn($x)=>$x==='BLOCKED;STATE=half-open'));
        assert_same(1,$allowed);assert_same(23,$blocked);
        $after=read_state($f);assert_true(isset($after['locks']['platform_circuit_probe']));
    }finally{@unlink($f);}
});

test_case('24 concurrent manual retries of one failed row produce exactly one CAS winner',function(){
    $f=cstate();
    try{
        $s=read_state($f);
        $s['queue']['product:900']=array('id'=>1,'event_cursor'=>900,'dedupe_key'=>'product:900','event_name'=>'product.updated','object_type'=>'product','object_id'=>900,'status'=>'failed','attempts'=>5,'available_at_gmt'=>'2026-08-26 00:00:00','locked_until_gmt'=>null,'last_error'=>'old','payload'=>'{}','created_at_gmt'=>'2026-08-26 00:00:00','updated_at_gmt'=>'2026-08-26 00:00:00','sent_at_gmt'=>null);
        $s['sync']['product:900']=array('object_key'=>'product:900','object_type'=>'product','object_id'=>900,'last_cursor'=>900,'status'=>'failed','updated_at_gmt'=>'2026-08-26 00:00:00','last_error'=>'old');
        file_put_contents($f,json_encode($s));$out=spawn_many('retry-one',$f,range(1,24));
        $wins=count(array_filter($out,fn($x)=>$x==='RETRIED'));$blocked=count(array_filter($out,fn($x)=>$x==='BLOCKED'));
        assert_same(1,$wins);assert_same(23,$blocked);$after=read_state($f);assert_same('pending',$after['queue']['product:900']['status']);assert_same(0,$after['queue']['product:900']['attempts']);assert_same(900,$after['queue']['product:900']['event_cursor']);
    }finally{@unlink($f);}
});

test_case('concurrent retry-all requests collectively transition each failed row once',function(){
    $f=cstate();
    try{
        $s=read_state($f);
        for($i=1;$i<=100;$i++){$key='product:'.$i;$s['queue'][$key]=array('id'=>$i,'event_cursor'=>$i,'dedupe_key'=>$key,'event_name'=>'product.updated','object_type'=>'product','object_id'=>$i,'status'=>'failed','attempts'=>5,'available_at_gmt'=>'2026-08-26 00:00:00','locked_until_gmt'=>null,'last_error'=>'old','payload'=>'{}','created_at_gmt'=>'2026-08-26 00:00:00','updated_at_gmt'=>'2026-08-26 00:00:00','sent_at_gmt'=>null);$s['sync'][$key]=array('object_key'=>$key,'object_type'=>'product','object_id'=>$i,'last_cursor'=>$i,'status'=>'failed','updated_at_gmt'=>'2026-08-26 00:00:00','last_error'=>'old');}
        $s['next_id']=101;file_put_contents($f,json_encode($s));$out=spawn_many('retry-all',$f,range(1,8));$sum=0;foreach($out as $line){assert_matches('/^COUNT=\d+$/',$line);$sum+=(int)substr($line,6);}assert_same(100,$sum);$after=read_state($f);assert_count(100,$after['queue']);foreach($after['queue'] as $row){assert_same('pending',$row['status']);assert_same(0,$row['attempts']);}
    }finally{@unlink($f);}
});

test_case('manual retry racing a newer same-object upsert can never roll back the newer cursor',function(){
    for($round=1;$round<=20;$round++){
        $f=cstate();
        try{
            $s=read_state($f);
            $s['queue']['product:900']=array('id'=>1,'event_cursor'=>900,'dedupe_key'=>'product:900','event_name'=>'product.updated','object_type'=>'product','object_id'=>900,'status'=>'failed','attempts'=>5,'available_at_gmt'=>'2026-08-26 00:00:00','locked_until_gmt'=>null,'last_error'=>'old','payload'=>'{}','created_at_gmt'=>'2026-08-26 00:00:00','updated_at_gmt'=>'2026-08-26 00:00:00','sent_at_gmt'=>null);
            $s['sync']['product:900']=array('object_key'=>'product:900','object_type'=>'product','object_id'=>900,'last_cursor'=>900,'status'=>'failed','updated_at_gmt'=>'2026-08-26 00:00:00','last_error'=>'old');
            $s['next_id']=2;file_put_contents($f,json_encode($s));
            $out=spawn_many('retry-upsert-race',$f,array(1,2));assert_true(in_array($out[1],array('RETRIED','BLOCKED'),true));assert_same('UPSERT=1',$out[2]);
            $after=read_state($f);assert_count(1,$after['queue']);$row=$after['queue']['product:900'];assert_same(1,(int)$row['id']);assert_same(901,(int)$row['event_cursor']);assert_same('pending',$row['status']);assert_same(0,(int)$row['attempts']);$payload=json_decode($row['payload'],true);assert_same(901,(int)$payload['seq']);
        }finally{@unlink($f);}
    }
});

exit(run_registered_tests());
