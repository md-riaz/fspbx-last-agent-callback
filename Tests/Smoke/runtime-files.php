<?php
// Standalone filesystem regression using synthetic DB/catalog stubs, not a PostgreSQL acceptance test.
namespace Illuminate\Support\Facades {
    final class DB {
        static function connection() { return new self; }
        function selectOne($sql, $bindings, $useReadPdo) {
            if (str_contains($sql, 'try_advisory_lock')) {
                if ($GLOBALS['locked'] ?? false) return (object)['acquired'=>false];
                $GLOBALS['locked']=true;
                return (object)['acquired'=>true];
            }
            $GLOBALS['locked']=false;
            return (object)['released'=>true];
        }
        static function table($name) { return new self; }
        function where($args) { return $this; }
        function value($key) { return $GLOBALS['root']; }
    }
}
namespace Symfony\Component\Console\Output {
    interface OutputInterface { function writeln(string $s): void; }
    final class TestOutput implements OutputInterface { function writeln(string $s): void {} }
}
namespace Modules\LastAgentCallback\Services {
    // Inject a partial write only for the selected restore; normal paths use PHP.
    function stream_copy_to_stream($input, $output) {
        if (!empty($GLOBALS['failCopy'])) {
            $GLOBALS['failCopy'] = false;
            fwrite($output, 'partial');
            return false;
        }
        return \stream_copy_to_stream($input, $output);
    }
    final class LastAgentCallbackDialplan {
        public bool $rejectInstall=false;
        public bool $rejectUninstall=false;
        public bool $failAfterRemoval=false;
        public int $installs=0;
        function install($output):void { $this->installs++; if($this->rejectInstall) throw new \RuntimeException('synthetic DB install failure'); }
        function uninstall($output, ?callable $remove=null):void {
            if($this->rejectUninstall) throw new \RuntimeException('synthetic active route');
            $remove?->__invoke();
            if($this->failAfterRemoval) {
                if ($GLOBALS['failRestore'] ?? false) $GLOBALS['failCopy'] = true;
                throw new \RuntimeException('synthetic DB commit failure');
            }
        }
    }
}
namespace {
    use Modules\LastAgentCallback\Services\LastAgentCallbackRuntime as Runtime;
    use Modules\LastAgentCallback\Services\LastAgentCallbackDialplan as Catalog;
    use Symfony\Component\Console\Output\TestOutput;
    $repo=dirname(__DIR__,2);
    require $repo.'/LastAgentCallback/Services/LastAgentCallbackRuntime.php';
    $base=sys_get_temp_dir().'/callback-runtime-'.bin2hex(random_bytes(8));mkdir($base);
    $files=['app/last_agent_callback/index.lua','app/last_agent_callback/lib.lua','app/last_agent_callback_hangup/index.lua','app/last_agent_callback_consume/index.lua'];
    $source=$repo.'/LastAgentCallback/Resources/freeswitch_scripts/';
    function ck($ok,$why){if(!$ok) throw new \RuntimeException($why);echo "PASS $why\n";}
    function fails($fn,$why){try{$fn();}catch(\RuntimeException $e){ck(true,$why);return;}throw new \RuntimeException('Unexpected success: '.$why);}
    function root($name){global $base;$GLOBALS['root']=$base.'/'.$name;mkdir($GLOBALS['root']);return $GLOBALS['root'];}
    function deleteTree($p){if(is_link($p)||is_file($p)){unlink($p);return;}if(!is_dir($p))return;foreach(scandir($p) as $n)if($n!=='.'&&$n!=='..')deleteTree($p.'/'.$n);rmdir($p);}
    $out=new TestOutput;$cat=new Catalog;$rt=new Runtime($cat);
    try {
        $r=root('normal');$rt->install($out);$rt->install($out);foreach($files as $f)ck(hash_file('sha256',$r.'/'.$f)===hash_file('sha256',$source.$f),'matching '.$f);
        $cat->rejectUninstall=true;fails(fn()=>$rt->uninstall($out),'catalog guard prevents removal');foreach($files as $f)ck(is_file($r.'/'.$f),'preserved '.$f);$cat->rejectUninstall=false;
        $first=$files[0];unlink($r.'/'.$first);symlink(realpath($source.$first),$r.'/'.$first);$cat->failAfterRemoval=true;fails(fn()=>$rt->uninstall($out),'commit failure compensation');ck(is_link($r.'/'.$first)&&realpath($r.'/'.$first)===realpath($source.$first),'restored exact source symlink');foreach($files as $f)ck(hash_file('sha256',$r.'/'.$f)===hash_file('sha256',$source.$f),'restored '.$f);$cat->failAfterRemoval=false;
        file_put_contents($r.'/sentinel','keep');$rt->uninstall($out);$rt->uninstall($out);foreach($files as $f)ck(!file_exists($r.'/'.$f)&&!is_link($r.'/'.$f),'removed '.$f);ck(file_get_contents($r.'/sentinel')==='keep','unrelated file retained');
        $r=root('later-conflict');$last=$files[3];mkdir(dirname($r.'/'.$last),0755,true);file_put_contents($r.'/'.$last,'foreign');$count=$cat->installs;fails(fn()=>$rt->install($out),'later file preflight conflict');ck(!file_exists($r.'/'.$first)&&file_get_contents($r.'/'.$last)==='foreign'&&$cat->installs===$count,'no partial copy or DB mutation');
        $r=root('dangling');mkdir(dirname($r.'/'.$last),0755,true);$outside=$base.'/outside';symlink($outside,$r.'/'.$last);fails(fn()=>$rt->install($out),'dangling link refused');ck(!file_exists($outside)&&is_link($r.'/'.$last)&&!file_exists($r.'/'.$first),'foreign destination unchanged');
        $r=root('copy-rollback');$cat->rejectInstall=true;fails(fn()=>$rt->install($out),'catalog failure');foreach($files as $f)ck(!file_exists($r.'/'.$f)&&!is_link($r.'/'.$f),'rolled back new '.$f);ck(!is_dir($r.'/app'),'new empty runtime directories rolled back');$cat->rejectInstall=false;
        $r=root('preexisting-dir');mkdir($r.'/app');$cat->rejectInstall=true;fails(fn()=>$rt->install($out),'catalog failure with existing directory');ck(is_dir($r.'/app')&&count(scandir($r.'/app'))===2,'preexisting directory preserved');$cat->rejectInstall=false;
        $r=root('lock');$GLOBALS['locked']=true;$count=$cat->installs;fails(fn()=>$rt->install($out),'concurrent lifecycle refused before mutation');ck(!is_dir($r.'/app')&&$cat->installs===$count,'lock refusal leaves files and catalog untouched');$GLOBALS['locked']=false;
        $rt->install($out);$cat->failAfterRemoval=true;$GLOBALS['failRestore']=true;fails(fn()=>$rt->uninstall($out),'partial restoration failure reported');ck(!file_exists($r.'/'.$first),'partial restoration removed');ck(!$GLOBALS['locked'],'lock released after failure');$cat->failAfterRemoval=false;$GLOBALS['failRestore']=false;$rt->install($out);ck(hash_file('sha256',$r.'/'.$first)===hash_file('sha256',$source.$first),'install recovers missing restored asset');
        $r=root('directory-link');$outsideDir=root('outside-dir');$GLOBALS['root']=$r;symlink($outsideDir,$r.'/app');fails(fn()=>$rt->install($out),'symlink directory refused');ck(count(scandir($outsideDir))===2,'outside directory untouched');
    } finally {deleteTree($base);}
}
