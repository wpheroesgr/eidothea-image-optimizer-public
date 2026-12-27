<?php
namespace WPHeroes\Eidothea;
\defined('ABSPATH') || exit;

class Encoding_Stopped extends \RuntimeException {}

/** A child owns native image calls; the parent owns files, journals and the deadline. */
class Worker
{
    private static ?array $environment = null;
    private static $active = null;
    private static bool $group = false;

    public static function environment(bool $refresh = false): array
    {
        if (!$refresh && null !== self::$environment) return self::$environment;
        $answer=['ready'=>false,'binary'=>'','watchdog'=>''];
        foreach (['proc_open','proc_get_status','proc_terminate','proc_close','stream_set_blocking'] as $function) {
            if (!\function_exists($function)) return self::$environment=$answer;
        }
        $watchdog='';
        foreach (['/usr/bin','/bin','/opt/homebrew/bin','/usr/local/bin'] as $directory) {
            foreach (['timeout','gtimeout'] as $name) {
                $path=\rtrim($directory,'/').'/'.$name;
                if (\is_file($path) && \is_executable($path)) {$watchdog=$path;break 2;}
            }
        }
        $candidates=[PHP_BINDIR.'/php',\dirname(PHP_BINARY).'/php'];
        if ('cli'===PHP_SAPI) \array_unshift($candidates,PHP_BINARY);
        foreach (\array_unique($candidates) as $binary) {
            if (!\is_file($binary)||!\is_executable($binary)) continue;
            $probe=self::process($binary,['op'=>'probe'],2.0,'');
            $data=$probe['data'];
            if (empty($data['ok']) || \intdiv((int)($data['version']??0),100)!==\intdiv(PHP_VERSION_ID,100)) continue;
            if (''===$watchdog && empty($data['alarm'])) continue;
            if (\class_exists('Imagick') && empty($data['imagick'])) continue;
            if (\extension_loaded('gd') && empty($data['gd'])) continue;
            return self::$environment=['ready'=>true,'binary'=>$binary,'watchdog'=>$watchdog];
        }
        return self::$environment=$answer;
    }

    /** Serializes encoders across bulk, uploads, replacements and manual actions on this site. */
    public static function run(array $job, float $seconds): array
    {
        if ($seconds<=0) return ['ok'=>false,'reason'=>'time_limit','elapsed'=>0.0];
        $started=\microtime(true);
        $environment=self::environment();
        if (!$environment['ready']) return ['ok'=>false,'reason'=>'worker_unavailable','elapsed'=>0.0];
        $base=\rtrim((string)\wp_get_upload_dir()['basedir'],'/');$lockPath=$base.'/.helios-worker.helios-lock';
        if (\is_link($lockPath)||!\is_dir($base)) return ['ok'=>false,'reason'=>'worker_unavailable','elapsed'=>0.0];
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Native lock/pipe handles are required for inherited encoder isolation; WP_Filesystem cannot represent OS handles.
        $lock=@\fopen($lockPath,'c+');
        if (!$lock) return ['ok'=>false,'reason'=>'worker_unavailable','elapsed'=>0.0];
        try {
            if (!\flock($lock,LOCK_EX|LOCK_NB)) return ['ok'=>false,'reason'=>'busy','elapsed'=>0.0];
            $remaining=$seconds-(\microtime(true)-$started);
            if ($remaining<=0) return ['ok'=>false,'reason'=>'time_limit','elapsed'=>\microtime(true)-$started];
            $result=self::process($environment['binary'],$job,$remaining,$environment['watchdog'],$lock);
            $reason = $result['timeout'] ? 'time_limit' : (!empty($result['data']['ok']) ? '' : 'encoder');
            $animation = $result['data']['animation'] ?? '';
            if ('encoder' === $reason && 'animate' === ($job['op'] ?? '') && \in_array($animation, ['codec', 'limits', 'unsupported', 'no_gain'], true)) {
                $reason = 'animation_' . $animation;
            }
            return ['ok'=>!empty($result['data']['ok']),'reason'=>$reason,'elapsed'=>\microtime(true)-$started, 'sample'=>$result['data']['sample']??[]];
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Native lock/pipe handles are required for inherited encoder isolation; WP_Filesystem cannot represent OS handles.
        } finally {\flock($lock,LOCK_UN);\fclose($lock);}
    }

    public static function stop(): void
    {
        if (!\is_resource(self::$active)) return;
        $status=\proc_get_status(self::$active);
        if (!empty($status['running'])) {
            // timeout creates its own process group. Kill that group as well as its supervisor.
            if (self::$group && \function_exists('posix_kill')) @\posix_kill(-(int)$status['pid'],9);
            @\proc_terminate(self::$active,self::$group?15:9);
        }
    }

    private static function process(string $binary,array $job,float $seconds,string $watchdog,$lock = null): array
    {
        // Fixed PHP bootstrap; arguments are passed as an array, never through a shell.
        $bootstrap='define("ABSPATH",$argv[1]);require $argv[2];';
        $command=[$binary,'-d','memory_limit=256M','-d','max_execution_time=0','-d','display_errors=0','-d','log_errors=0','-r',$bootstrap,__DIR__.'/',__DIR__.'/worker.php'];
        // A codec may create its own threads. On Linux, keep all of them on one allowed CPU.
        if ('Linux'===PHP_OS_FAMILY && \is_readable('/proc/self/status')) {
            $status=(string)\file_get_contents('/proc/self/status');
            if (\preg_match('/^Cpus_allowed_list:\s*(\d+)/m',$status,$match)) {
                foreach(['/usr/bin/taskset','/bin/taskset'] as $taskset)if(\is_executable($taskset)){$command=\array_merge([$taskset,'-c',$match[1]],$command);break;}
            }
        }
        if (''!==$watchdog) $command=\array_merge([$watchdog,'-s','KILL',\sprintf('%.3f',$seconds)],$command);
        $job['seconds']=$seconds;
        $input = \json_encode($job);
        if (false === $input || \strlen($input) > 65536) {
            return ['data'=>[], 'timeout'=>false, 'elapsed'=>0.0];
        }
        $descriptors=[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']];
        if (\is_resource($lock)) $descriptors[3]=$lock; // Keep the site lock alive even if the web parent is killed.
        // phpcs:ignore Generic.PHP.ForbiddenFunctions.Found -- Fixed matching PHP worker, shell-free argv and bounded stdin; required watchdog/resource isolation, no user commands.
        $started=\microtime(true);$process=@\proc_open($command,$descriptors,$pipes,null,null,['bypass_shell'=>true]);
        if (!\is_resource($process)) return ['data'=>[],'timeout'=>false,'elapsed'=>0.0];
        self::$active=$process;self::$group=''!==$watchdog;
        static $shutdown=false;if(!$shutdown){\register_shutdown_function([self::class,'stop']);$shutdown=true;}
        $output='';$timedOut=false;
        try {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Native lock/pipe handles are required for inherited encoder isolation; WP_Filesystem cannot represent OS handles.
            $written = @\fwrite($pipes[0], $input);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Signal EOF to the worker.
            \fclose($pipes[0]);
            if ($written !== \strlen($input)) {
                self::stop();
                return ['data'=>[], 'timeout'=>false, 'elapsed'=>\microtime(true)-$started];
            }
            \stream_set_blocking($pipes[1],false);\stream_set_blocking($pipes[2],false);
            do {
                $output.=\stream_get_contents($pipes[1]);\stream_get_contents($pipes[2]);
                $status=\proc_get_status($process);
                if (!$status['running']) break;
                if (\microtime(true)-$started>$seconds+0.25 || \strlen($output)>8192) {self::stop();$timedOut=true;break;}
                \usleep(10000);
            } while (true);
            $output.=\stream_get_contents($pipes[1]);
            $data=\json_decode($output,true);$elapsed=\microtime(true)-$started;
            // A watchdog kill has no PHP response; an ordinary encoder failure does.
            if (!\is_array($data) && $elapsed>=$seconds*0.95) $timedOut=true;
            return ['data'=>\is_array($data)?$data:[],'timeout'=>$timedOut,'elapsed'=>$elapsed];
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Native lock/pipe handles are required for inherited encoder isolation; WP_Filesystem cannot represent OS handles.
            foreach ($pipes as $pipe) if(\is_resource($pipe))\fclose($pipe);
            \proc_close($process);self::$active=null;self::$group=false;
        }
    }
}
