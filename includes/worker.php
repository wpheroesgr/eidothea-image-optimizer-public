<?php
/** Internal CLI worker. Never bootstrap WordPress or accept a web request. */
if ('cli'!==PHP_SAPI) {http_response_code(403);exit;}
\defined('ABSPATH') || exit; // Supplied only by the fixed parent CLI bootstrap.
require __DIR__.'/class-encoder.php';
require __DIR__.'/class-animation.php';
use WPHeroes\Eidothea\Encoder;
use WPHeroes\Eidothea\Animation;


(static function (): void {
    // WordPress is unavailable in this isolated worker. Stdout carries only the JSON reply.
    $reply = static function (array $result): void {
        $json = json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- The isolated worker writes its structured reply to the stdout pipe, not to the filesystem.
        fwrite(STDOUT, false === $json ? '{"ok":false}' : $json);
    };
    $job=json_decode((string)stream_get_contents(STDIN,65536),true);
    if (!is_array($job)) exit(2);
    if (($job['op']??'')==='probe') {
        $reply(['ok'=>true,'version'=>PHP_VERSION_ID,'imagick'=>class_exists('Imagick'),'gd'=>extension_loaded('gd'),'alarm'=>function_exists('pcntl_alarm')&&function_exists('pcntl_signal')]);
        return;
    }
    $workerLock=@fopen('php://fd/3','r+'); // Inherited lock survives a killed web request until this worker exits.
    if (function_exists('pcntl_alarm')&&function_exists('pcntl_signal')) {pcntl_signal(SIGALRM,SIG_DFL);pcntl_alarm(max(1,(int)ceil((float)($job['seconds']??20))));}
    if (function_exists('proc_nice')) @proc_nice(10);
    if (class_exists('Imagick')) {
        foreach (['MEMORY'=>67108864,'MAP'=>67108864,'DISK'=>67108864,'THREAD'=>1] as $resource=>$limit) {
            $constant='Imagick::RESOURCETYPE_'.$resource;
            if (defined($constant)) { $type=constant($constant);$current=Imagick::getResourceLimit($type);Imagick::setResourceLimit($type,min($current,$limit)); }
        }
    }
    try {
        $source=(string)($job['source']??'');$target=(string)($job['target']??'');$mime=(string)($job['mime']??'');$options=(array)($job['options']??[]);$imagick=!empty($job['imagick']);
        $op=$job['op']??'';$ok=false;
        if ('compress'===$op) $ok=Encoder::compress($source,$target,$mime,$options,$imagick);
        elseif ('convert'===$op) $ok=Encoder::convert($source,$target,$mime,(string)($job['format']??''),$options,$imagick);
        elseif ('resize'===$op) $ok=Encoder::resize($source,$target,$mime,(int)($job['width']??0),(int)($job['height']??0),$imagick,(string)($job['target_mime']??''), !empty($job['fit']));
        elseif ('animate' === $op) {
            $outcome = Animation::encode($source, $target, $mime, (int) ($job['limit'] ?? 0));
            $reply(['ok' => 'written' === $outcome, 'animation' => $outcome]);
            return;
        }
        elseif ('quality_sample' === $op) {
            $sample = Encoder::quality_sample($source, $target, $mime, $options, $imagick);
            $reply(['ok' => !empty($sample), 'sample' => $sample]);
            return;
        }
        $reply(['ok'=>$ok]);
    } catch (Throwable $exception) {$reply(['ok'=>false]);}
})();
