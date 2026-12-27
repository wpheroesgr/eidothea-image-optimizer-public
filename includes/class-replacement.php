<?php
namespace WPHeroes\Eidothea;
\defined('ABSPATH') || exit;

/** Stage first, keep verified private before-images, then commit with a recoverable journal. */
class Replacement
{
    public const JOURNAL = '_helios_replace_journal';
    public const HISTORY = '_helios_replacement_history';
    public const RESIZE_MARKER = '_helios_existing_resize';
    public const FORMAT_MARKER = '_helios_format_replacement';
    private const LIMIT_BYTES = 10485760;
    private const LIMIT_PIXELS = 10000000;

    public function register_hooks(): void
    {
        \add_action('admin_post_helios_replace_image',[$this,'post']);
        \add_action('admin_post_helios_recover_replace',[$this,'recover_post']);
        \add_action('admin_post_helios_restore_format', [$this, 'restore_format_post']);
        \add_action('admin_notices',[$this,'notice']);
        \add_action('delete_attachment',[$this,'delete_archives'],6);
    }

    public static function url(int $id): string {return \admin_url('admin.php?page=helios-images&replace_attachment='.$id.'#helios-replace');}
    private static function allowed(int $id): bool {return $id>0 && 'attachment' === \get_post_type($id) && \current_user_can('manage_options') && \current_user_can('edit_post',$id) && \in_array(\get_post_mime_type($id),Converter::MIME_TYPES,true);}
    public static function format_changed(int $id): bool
    {
        return (bool) \get_post_meta($id, self::FORMAT_MARKER, true);
    }

    protected static function fail(string $message): void
    {
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception becomes WP_Error/transient data; render_panel() escapes at the HTML boundary, JSON APIs encode it.
        throw new \RuntimeException($message);
    }

    /** Strict local uploads only; never follow a symlink, including in parent folders. */
    protected static function safe(string $path): bool
    {
        $root=\realpath((string)\wp_get_upload_dir()['basedir']);$dir=\realpath(\dirname($path));
        return $root && $dir && $dir===\dirname($path) && 0===\strpos($dir.'/',\rtrim($root,'/').'/') && !\is_link($path) && (!\file_exists($path)||\is_file($path));
    }

    private static function meta_keys(): array
    {
        return ['_wp_attachment_metadata','_wp_attachment_backup_sizes',Converter::BACKUP_META_KEY,Converter::OPTIMIZED_AT_META_KEY,Converter::REPORT_META_KEY,Converter::VARIANTS_META_KEY,Converter::PROFILE_META_KEY,Converter::SOURCE_BYTES_META_KEY,Converter::SAVED_BYTES_META_KEY,Converter::ERROR_META_KEY,Converter::BACKUP_BYTES_META_KEY,Converter::ATTEMPTS_META_KEY,Converter::BUDGET_META_KEY,self::HISTORY,self::RESIZE_MARKER,self::FORMAT_MARKER];
    }

    private static function specs(int $id): array
    {
        $file=(string)\get_attached_file($id);$meta=\wp_get_attachment_metadata($id);$specs=[$file=>[0,0]];
        if (!self::safe($file)||!\is_file($file)||!\is_array($meta)) self::fail(__('This image must be a readable local upload with WordPress metadata.', 'eidothea-image-optimizer'));
        foreach ((array)($meta['sizes']??[]) as $size) {
            $name=$size['file']??'';
            if (!\is_string($name)||$name===''||\basename($name)!==$name||\strpos($name,'\\')!==false) self::fail(__('An image size has an unsafe filename.', 'eidothea-image-optimizer'));
            $path=\dirname($file).'/'.$name;
            if (!isset($specs[$path])) {
                $width=(int)($size['width']??0);$height=(int)($size['height']??0);
                if ($width<1||$height<1) { $info=Encoder::image_info($path);if(!$info)self::fail(__('An existing thumbnail has no valid dimensions.', 'eidothea-image-optimizer'));$width=$info[0];$height=$info[1]; }
                $specs[$path]=[$width,$height];
            }
        }
        if (!empty($meta['original_image'])) {
            $name=$meta['original_image'];
            if (!\is_string($name)||\basename($name)!==$name||\strpos($name,'\\')!==false) self::fail(__('The original image has an unsafe filename.', 'eidothea-image-optimizer'));
            $specs[\dirname($file).'/'.$name]=[0,0];
        }
        foreach ($specs as $path=>$dimensions) if (!self::safe($path)||$dimensions[0]<0||$dimensions[1]<0||$dimensions[0]*$dimensions[1]>50000000) self::fail(__('An existing image size cannot be replaced safely.', 'eidothea-image-optimizer'));
        return $specs;
    }

    protected static function locked(array $paths, callable $work)
    {
        $locks=[];$paths=\array_values(\array_unique($paths));\sort($paths,SORT_STRING);
        try {
            foreach ($paths as $path) {
                if (!self::safe($path)||\is_link($path.'.helios-lock')) self::fail(__('The image path is not safe for replacement.', 'eidothea-image-optimizer'));
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local, symlink-rejected, hash-verified transaction paths require native flock/atomic rename/private modes; remote or filtered filesystem operations would weaken recovery guarantees.
                $handle=@\fopen($path.'.helios-lock','c');
                if (!$handle) self::fail(__('The image could not be locked.', 'eidothea-image-optimizer'));
                $locks[]=$handle;
                if (!\flock($handle,LOCK_EX|LOCK_NB)) self::fail(__('Another process is using this image. Try again shortly.', 'eidothea-image-optimizer'));
            }
            return $work();
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local, symlink-rejected, hash-verified transaction paths require native flock/atomic rename/private modes; remote or filtered filesystem operations would weaken recovery guarantees.
        } finally {foreach($locks as $handle){\flock($handle,LOCK_UN);\fclose($handle);}}
    }

    protected static function temporary(string $target): string
    {
        if (!self::safe($target)) self::fail(__('The destination is outside local uploads.', 'eidothea-image-optimizer'));
        $free=\function_exists('disk_free_space')?@\disk_free_space(\dirname($target)):false;
        if (\is_numeric($free)&&$free<160*1048576) self::fail(__('Not enough free disk space for a safe replacement.', 'eidothea-image-optimizer'));
        $path=Converter::temporary_for($target);
        if (!$path) self::fail(__('A replacement could not be staged.', 'eidothea-image-optimizer'));
        return $path;
    }

    /** Public entry used by the protected upload handler and owner-dev tests. */
    public function replace(int $id, string $source)
    {
        if (!\class_exists(Library_History::class) || !self::allowed($id)) return $this->replace_image($id, $source);
        $started = \microtime(true);
        $file = (string) \get_attached_file($id);
        $before = self::safe($file) && \is_file($file) ? (int) \filesize($file) : 0;
        $result = $this->replace_image($id, $source);
        \clearstatcache(true, $file);
        Library_History::emit('replace', $id, [
            'outcome' => \is_wp_error($result) ? 'failed' : 'success',
            'reason' => \is_wp_error($result) ? $result->get_error_code() : '',
            'seconds' => \microtime(true) - $started, 'before' => $before,
            'after' => self::safe($file) && \is_file($file) ? (int) \filesize($file) : 0,
            'source' => Library_History::source(),
        ], \wp_generate_uuid4());
        return $result;
    }

    private function replace_image(int $id, string $source)
    {
        if (!self::allowed($id)) return new \WP_Error('denied',__('You cannot replace this image.', 'eidothea-image-optimizer'));
        if (\class_exists(Existing_Resize::class) && Existing_Resize::marked($id)) return new \WP_Error('resize_pending',__('Restore the image dimensions before replacing this file.', 'eidothea-image-optimizer'));
        if (\get_post_meta($id,self::JOURNAL,true)) return new \WP_Error('pending',__('Recover the interrupted replacement first.', 'eidothea-image-optimizer'));
        if (!\is_file($source)||\is_link($source)||\filesize($source)>self::LIMIT_BYTES) return new \WP_Error('replacement_file',__('Choose a regular image file no larger than 10 MB.', 'eidothea-image-optimizer'));
        $info = @\getimagesize($source);
        $mime = (string) \get_post_mime_type($id);
        $source_mime = (string) ($info['mime'] ?? '');
        $convert = 'image/png' === $mime && 'image/webp' === $source_mime;
        if (!$info || ($source_mime !== $mime && !$convert) || $info[0] * $info[1] > self::LIMIT_PIXELS) {
            return new \WP_Error('replacement_file', __('Choose the same format or a WebP for a PNG image. The limit is 10 MB and 10 megapixels.', 'eidothea-image-optimizer'));
        }
        try {
            if (self::format_changed($id)) {
                self::fail(__('Restore the previous PNG before replacing this image again.', 'eidothea-image-optimizer'));
            }
            $main = (string) \get_attached_file($id);
            $specs = self::specs($id);
            $meta = \wp_get_attachment_metadata($id, true);
            $modern = $convert ? self::format_targets($id, $main, $meta, $specs) : [];
            return self::locked(\array_merge(\array_keys($specs), \array_values($modern)), function () use ($id, $source, $source_mime, $mime, $main, $meta, $specs, $modern) {
                \wp_cache_delete($id, 'post_meta');
                \clean_post_cache($id);
                if (self::format_changed($id) || \get_post_meta($id, self::JOURNAL, true) ||
                    \get_post_mime_type($id) !== $mime || \get_attached_file($id) !== $main ||
                    \wp_get_attachment_metadata($id, true) !== $meta) {
                    self::fail(__('Image metadata changed during preparation. Retry with the current image.', 'eidothea-image-optimizer'));
                }
                return $this->replace_locked($id, $source, $source_mime, $specs, $modern);
            });
        } catch (\Throwable $error) {
            return new \WP_Error('replacement_failed',$error->getMessage());
        }
    }

    /** Give each new file a unique static URL. The existing PNG URLs stay on disk. */
    private static function format_targets(int $id, string $main, array $meta, array $specs): array
    {
        if (!Backup_Access::confirmed()) {
            self::fail(__('Verify that original backups are private in Server checks before converting PNG to WebP.', 'eidothea-image-optimizer'));
        }
        $relative = (string) \get_post_meta($id, '_wp_attached_file', true);
        $root = \rtrim((string) \wp_get_upload_dir()['basedir'], '/');
        if ('' === $relative || $main !== $root . '/' . $relative || $main !== \get_attached_file($id, true)
            || $relative !== ($meta['file'] ?? '') || 'image/png' !== (Encoder::image_info($main)['mime'] ?? '')
            || !\preg_match('/\.png$/iD', $main)) {
            self::fail(__('PNG to WebP requires a readable local PNG and its current WordPress metadata.', 'eidothea-image-optimizer'));
        }

        $token = \bin2hex(\random_bytes(6));
        $targets = [];
        foreach ($specs as $path => $size) {
            $name = \pathinfo($path, PATHINFO_FILENAME);
            $target = \dirname($path) . '/' . $name . '-helios-' . $token . '.webp';
            if (!self::safe($target) || \file_exists($target) || \in_array($target, $targets, true)) {
                self::fail(__('A new WebP filename is not available. The image was kept unchanged.', 'eidothea-image-optimizer'));
            }
            $targets[$path] = $target;
        }
        return $targets;
    }

    private static function stage_image(string $source, string $mime, string $target, string $output, int $width, int $height, float $started, array &$temps): string
    {
        $stage = self::temporary($target);
        $temps[] = $stage;
        $result = Worker::run(['op'=>'resize','source'=>$source,'target'=>$stage,'mime'=>$mime,'target_mime'=>$output,
            'width'=>$width,'height'=>$height,'imagick'=>!empty(Converter::get_capabilities()['imagick'])],
            Converter::time_limit() - (\microtime(true) - $started));
        if (!$result['ok']) {
            self::fail('time_limit' === $result['reason'] ? __('The replacement also exceeded the processing time limit. Choose a smaller file; the existing image is unchanged.', 'eidothea-image-optimizer')
                : __('The replacement could not be prepared safely. Check Server checks or choose another image.', 'eidothea-image-optimizer'));
        }
        $after = Encoder::image_info($stage);
        $expected = $width > 0 ? [$width, $height] : Encoder::display_info($source);
        if (!$after || !$expected || $after['mime'] !== $output || $after[0] !== $expected[0] || $after[1] !== $expected[1]) {
            self::fail(__('A replacement size failed validation.', 'eidothea-image-optimizer'));
        }
        return $stage;
    }

    private function replace_locked(int $id,string $source,string $mime,array $specs,array $modern): bool
    {
        $started=\microtime(true);$temps=[];$files=[];$states=[];$newBackups=0;$main=(string)\get_attached_file($id);
        $cross = [] !== $modern;
        $meta = \wp_get_attachment_metadata($id, $cross);
        $public = [];
        // Process a stable private staging copy of the input when publishing it under a new URL.
        try {
            if ($cross) {
                $upload = self::temporary($main);
                $temps[] = $upload;
                if (!\copy($source, $upload) || \filesize($upload) > self::LIMIT_BYTES) {
                    self::fail(__('A replacement could not be staged.', 'eidothea-image-optimizer'));
                }
                $info = Encoder::image_info($upload);
                if (!$info || 'image/webp' !== $info['mime'] || $info[0] * $info[1] > self::LIMIT_PIXELS) {
                    self::fail(__('A replacement size failed validation.', 'eidothea-image-optimizer'));
                }
                $source = $upload;
            }
            foreach ($specs as $path=>[$width,$height]) {
                $before = \is_file($path) ? Encoder::image_info($path) : false;
                $targetMime = (string) ($before['mime'] ?? $mime);
                if ($cross) {
                    $targetMime = (string) (\wp_check_filetype(\basename($path))['type'] ?? '');
                    if (!\in_array($targetMime, ['image/png','image/jpeg','image/webp','image/avif','image/gif'], true)
                        || ($before && $before['mime'] !== $targetMime)) {
                        self::fail(__('A legacy image extension does not match its format. The image was kept unchanged.', 'eidothea-image-optimizer'));
                    }
                }
                $stage = self::stage_image($source, $mime, $path, $targetMime, $width, $height, $started, $temps);
                $files[$path] = ['stage' => $stage];
                $statePath = Converter::migrate_record($path, false);
                $backup = Converter::migrate_record($path, true);
                if ('' === $statePath || '' === $backup) self::fail(__('A replacement could not be staged.', 'eidothea-image-optimizer'));
                $oldState = self::replacement_state($statePath);
                if (\is_link($backup) || (\file_exists($backup) && (!self::safe($backup) || empty($oldState['backup_sha256'])
                    || \hash_file('sha256', $backup) !== $oldState['backup_sha256']))) {
                    self::fail(__('Choose the correct original backup before replacing this image.', 'eidothea-image-optimizer'));
                }
                $hash = \hash_file('sha256', $stage);
                $newState = ['schema'=>1,'current_sha256'=>$hash,'variants'=>[]];
                if ($cross) {
                    $new = $modern[$path];
                    $newStage = 0 === $width ? self::temporary($new) : self::stage_image($source, $mime, $new, 'image/webp', $width, $height, $started, $temps);
                    if (0 === $width) {
                        $temps[] = $newStage;
                        if (!\copy($source, $newStage) || \hash_file('sha256', $newStage) !== \hash_file('sha256', $source)) {
                            self::fail(__('A replacement could not be staged.', 'eidothea-image-optimizer'));
                        }
                    }
                    $files[$new] = ['stage' => $newStage];
                    $public[] = $new;
                    $public[] = $path;
                }
                foreach (['webp','avif'] as $format) {
                    $variant = $path . '.helios.' . $format;
                    if (!\file_exists($variant) && !\is_link($variant)) continue;
                    if (!self::safe($variant) || !\in_array(\hash_file('sha256', $variant), [$oldState['variants'][$format] ?? '', $oldState['variant_pending'][$format] ?? ''], true)) {
                        self::fail(__('A modern copy changed outside Eidothea. Resolve that copy before replacing the image.', 'eidothea-image-optimizer'));
                    }
                    if ($cross) {
                        $variantStage = self::stage_image($source, $mime, $variant, 'image/' . $format, $width, $height, $started, $temps);
                        $newState['variants'][$format] = \hash_file('sha256', $variantStage);
                        $public[] = $variant;
                    } else {
                        $variantStage = null;
                    }
                    $files[$variant] = ['stage' => $variantStage];
                }
                if (!$cross && Settings::is_enabled('keep_original')) {
                    $copy=self::temporary($backup);$temps[]=$copy;
                    if (!\copy($stage,$copy)||\hash_file('sha256',$copy)!==$hash) self::fail(__('The new original backup could not be verified.', 'eidothea-image-optimizer'));
                    $files[$backup]=['stage'=>$copy];$newState['backup_sha256']=$hash;$newBackups+=\filesize($copy);
                } elseif (\file_exists($backup)) {$files[$backup]=['stage'=>null];}
                $stateStage=self::temporary($statePath);$temps[]=$stateStage;
                if (false===\file_put_contents($stateStage,\json_encode($newState))) self::fail(__('The new ownership record could not be staged.', 'eidothea-image-optimizer'));
                $files[$statePath]=['stage'=>$stateStage];$states[$statePath]=$oldState+['schema'=>1];
            }
            $context = $cross ? [
                'format_change' => true,
                'attachment_mime' => 'image/png',
                'changed' => $public,
                'pages' => [],
                'new_paths' => \array_values($modern),
            ] : [];
            $locks = \array_merge(\array_keys($specs), \array_values($modern));
            $this->publish($id,$files,$states,$locks,$meta,$started,$temps,function(array $journal) use ($id,$main,$meta,$newBackups,$modern): void {
                $target = $modern[$main] ?? $main;
                $full = Encoder::image_info($target);
                $meta['width'] = $full[0];
                $meta['height'] = $full[1];
                $meta['filesize'] = \filesize($target);
                $meta['image_meta'] = [];
                if ($modern) {
                    $meta['file'] = _wp_relative_upload_path($target);
                    if (!empty($meta['original_image'])) {
                        $meta['original_image'] = \basename($modern[\dirname($main) . '/' . $meta['original_image']]);
                    }
                    \update_attached_file($id,$target);
                    $this->set_attachment_mime($id,'image/webp');
                    if (\get_attached_file($id,true) !== $target) {
                        self::fail(__('WordPress could not save the replacement metadata.', 'eidothea-image-optimizer'));
                    }
                }
                foreach (($meta['sizes'] ?? []) as $name => $size) {
                    $old = \dirname($main) . '/' . $size['file'];
                    $path = $modern[$old] ?? $old;
                    $info = Encoder::image_info($path);
                    $meta['sizes'][$name]['file'] = \basename($path);
                    $meta['sizes'][$name]['width'] = $info[0];
                    $meta['sizes'][$name]['height'] = $info[1];
                    $meta['sizes'][$name]['mime-type'] = $info['mime'];
                    $meta['sizes'][$name]['filesize'] = \filesize($path);
                }
                \wp_update_attachment_metadata($id,$meta);
                if (\wp_get_attachment_metadata($id,true) !== $meta) self::fail(__('WordPress could not save the replacement metadata.', 'eidothea-image-optimizer'));
                foreach(self::meta_keys() as $key)if(!\in_array($key,['_wp_attachment_metadata',self::HISTORY],true))\delete_post_meta($id,$key);
                \update_post_meta($id,Converter::BACKUP_BYTES_META_KEY,self::archive_bytes($id)+$newBackups+self::transaction_bytes($journal));
                if ($modern) {
                    $marker = ['id' => $journal['id'], 'file' => $meta['file'], 'metadata' => self::format_metadata_revision($meta)];
                    \update_post_meta($id,self::FORMAT_MARKER,$marker);
                    if (\get_post_meta($id,self::FORMAT_MARKER,true) !== $marker) {
                        self::fail(__('The replacement recovery journal could not be saved.', 'eidothea-image-optimizer'));
                    }
                    // This is already a WebP. Preserve the replacement and its legacy files until restored.
                    \update_post_meta($id,Converter::PROFILE_META_KEY,Settings::profile_marker($id));
                }
            },$context);
            if(!$cross && Settings::get_option('upload_mode')!=='manual'&&!\wp_next_scheduled(Converter::UPLOAD_HOOK,[$id,0]))\wp_schedule_single_event(\time()+5,Converter::UPLOAD_HOOK,[$id,0]);
            return true;
        } finally {
            self::remove_stages($temps);
        }
    }

    private static function replacement_state(string $path): array
    {
        if (!\file_exists($path) && !\is_link($path)) return [];
        if (!self::safe($path) || \filesize($path) > 65536) {
            self::fail(__('An image ownership record is unsafe.', 'eidothea-image-optimizer'));
        }
        $state = \json_decode((string) \file_get_contents($path),true);
        if (!\is_array($state) || ($state['schema'] ?? null) !== 1 || !empty($state['restore_pending']) || !empty($state['replacement_pending'])) {
            self::fail(__('Resolve the existing image recovery before replacing it.', 'eidothea-image-optimizer'));
        }
        return $state;
    }

    private function set_attachment_mime(int $id, string $mime): void
    {
        if (\get_post_mime_type($id) !== $mime &&
            (\is_wp_error(\wp_update_post(['ID' => $id, 'post_mime_type' => $mime], true)) || \get_post_mime_type($id) !== $mime)) {
            self::fail(__('WordPress could not save the replacement metadata.', 'eidothea-image-optimizer'));
        }
    }

    private static function format_metadata_revision(array $meta): string
    {
        return \hash('sha256', (string) \wp_json_encode($meta));
    }

    /** Publish staged files only after all before-images and recovery metadata are durable. */
    protected function publish(int $id,array $files,array $states,array $locks,array $meta,float $started,array &$temps,callable $save,array $context=[]): bool
    {
        $main=(string)\get_attached_file($id);$journal=[];
        try {
            // Prepare every before-image before touching a public image or ownership record.
            $token=\bin2hex(\random_bytes(8));$extension=\pathinfo($main,PATHINFO_EXTENSION);$required=0;
            foreach ($files as $path=>$entry) {if(!self::safe($path))self::fail(__('A replacement path is unsafe.', 'eidothea-image-optimizer'));$required+=\is_file($path)?\filesize($path):0;}
            $free=\function_exists('disk_free_space')?@\disk_free_space(\dirname($main)):false;
            if (\is_numeric($free)&&$free<$required+64*1048576) self::fail(__('Not enough disk space to retain the previous image safely.', 'eidothea-image-optimizer'));
            foreach ($files as $path=>&$entry) {
                $entry['existed']=\is_file($path);
                if ($entry['existed'] && \in_array($path, $context['new_paths'] ?? [], true)) {
                    self::fail(__('A new WebP filename is not available. The image was kept unchanged.', 'eidothea-image-optimizer'));
                }
                $entry['hash']=$entry['existed']?\hash_file('sha256',$path):'';$entry['new_hash']=$entry['stage']?\hash_file('sha256',$entry['stage']):'';
                $work = Converter::work_directory($path);
                if ('' === $work) self::fail(__('The previous image could not be retained privately.', 'eidothea-image-optimizer'));
                $entry['archive'] = $work . '/.' . \hash('sha256', $path) . '-' . $token . '-previous-helios-original.' . $extension;
                $entry['mode']=$entry['existed']?(\fileperms($path)&0777):0644;
                if (isset($states[$path])) {$barrier=$states[$path];$barrier['replacement_pending']=true;$entry['barrier_hash']=\hash('sha256',(string)\json_encode($barrier));}
            }unset($entry);
            if (\microtime(true)-$started>=Converter::time_limit()) self::fail(__('Replacement preparation exceeded the time limit. The current image is unchanged.', 'eidothea-image-optimizer'));
            $keys = self::meta_keys();
            if (!empty($context['format_change'])) $keys[] = '_wp_attached_file';
            $snapshot=[];foreach($keys as $key)$snapshot[$key]=['exists'=>\metadata_exists('post',$id,$key),'value'=>\get_post_meta($id,$key,true)];
            if (isset($context['changed'])) unset($snapshot[self::HISTORY]); // Keep repeated resize journals from recursively embedding earlier transactions.
            $journal=['files'=>$files,'meta'=>$snapshot,'locks'=>$locks,'created_at'=>\time(),'phase'=>'preparing','id'=>$token]+$context;
            \update_post_meta($id,self::JOURNAL,$journal);
            if (\get_post_meta($id,self::JOURNAL,true)!==$journal) self::fail(__('The replacement recovery journal could not be saved.', 'eidothea-image-optimizer'));
            foreach ($files as $path=>$entry) {
                if ($entry['existed']) {
                    $archiveStage=self::temporary($path);$temps[]=$archiveStage;
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod,WordPress.WP.AlternativeFunctions.rename_rename -- Local, symlink-rejected, hash-verified transaction paths require native flock/atomic rename/private modes; remote or filtered filesystem operations would weaken recovery guarantees.
                    if (!\copy($path,$archiveStage)||\hash_file('sha256',$archiveStage)!==$entry['hash']||!\chmod($archiveStage,0600)||\file_exists($entry['archive'])||!\rename($archiveStage,$entry['archive'])) self::fail(__('The previous image could not be retained privately.', 'eidothea-image-optimizer'));
                }
            }
            if (\microtime(true)-$started>=Converter::time_limit()) self::fail(__('Replacement preparation exceeded the time limit. The current image is unchanged.', 'eidothea-image-optimizer'));
            if (\wp_get_attachment_metadata($id, !empty($context['format_change']))!==$meta) self::fail(__('Image metadata changed during preparation. Retry with the current image.', 'eidothea-image-optimizer'));
            foreach ($files as $path => $entry) {
                if (!self::safe($path) || ($entry['existed'] ? !\is_file($path) || \hash_file('sha256',$path) !== $entry['hash'] : \file_exists($path))) {
                    self::fail(__('An image file changed during preparation. The replacement was not committed.', 'eidothea-image-optimizer'));
                }
            }
            $journal['phase']='prepared';\update_post_meta($id,self::JOURNAL,$journal);
            if(\get_post_meta($id,self::JOURNAL,true)!==$journal)self::fail(__('The prepared recovery journal could not be confirmed.', 'eidothea-image-optimizer'));
            \update_post_meta($id,Converter::ERROR_META_KEY,'replace_pending');\delete_post_meta($id,Converter::PROFILE_META_KEY);
            if(\get_post_meta($id,Converter::ERROR_META_KEY,true)!=='replace_pending'||\get_post_meta($id,Converter::PROFILE_META_KEY,true)!=='')self::fail(__('Replacement status could not be saved.', 'eidothea-image-optimizer'));
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Local, symlink-rejected, hash-verified transaction paths require native flock/atomic rename/private modes; remote or filtered filesystem operations would weaken recovery guarantees.
            foreach($states as $path=>$state){$state['replacement_pending']=true;$tmp=self::temporary($path);$temps[]=$tmp;if(false===\file_put_contents($tmp,\json_encode($state))||!\rename($tmp,$path))self::fail(__('The replacement could not be locked for recovery.', 'eidothea-image-optimizer'));}
            \delete_post_meta($id,Converter::VARIANTS_META_KEY);
            // Remove stale modern copies before publishing any new source bytes.
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Local, symlink-rejected, hash-verified transaction paths require native flock/atomic rename/private modes; remote or filtered filesystem operations would weaken recovery guarantees.
            foreach($files as $path=>$entry)if(null===$entry['stage']&&\is_file($path)&&!\unlink($path))self::fail(__('A stale image copy could not be retired.', 'eidothea-image-optimizer'));
            foreach($files as $path=>$entry)if(null!==$entry['stage']){
                $mode = \dirname($path) === \dirname($entry['stage']) ? 0600 : $entry['mode'];
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Only verified staging files get the target's mode before atomic publication.
                if (!\chmod($entry['stage'], $mode)) {
                    self::fail(__('A replacement file could not be committed. Recover the previous image.', 'eidothea-image-optimizer'));
                }
                // A new name must never replace a file another process created while staging.
                // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic, same-directory publication under the local file locks.
                $written = \in_array($path, $context['new_paths'] ?? [], true) ? @\link($entry['stage'], $path) : \rename($entry['stage'], $path);
                if (!$written) self::fail(__('A replacement file could not be committed. Recover the previous image.', 'eidothea-image-optimizer'));
            }
            $save($journal);
            $history=\get_post_meta($id,self::HISTORY,true);$history=\is_array($history)?$history:[];$history[]=$journal;
            \update_post_meta($id,self::HISTORY,$history);
            if(\get_post_meta($id,self::HISTORY,true)!==$history)self::fail(__('The previous-version record could not be saved.', 'eidothea-image-optimizer'));
            \delete_post_meta($id,self::JOURNAL);
            if(\get_post_meta($id,self::JOURNAL,true))self::fail(__('The replacement still needs recovery confirmation.', 'eidothea-image-optimizer'));
            self::invalidate_transaction($id,$journal);
            return true;
        } catch(\Throwable $error) {
            if(\get_post_meta($id,self::JOURNAL,true)) {
                if(!$this->rollback($id,$journal)) {\update_post_meta($id,Converter::ERROR_META_KEY,'replace_pending');self::fail(__('Replacement was interrupted. Use Recover previous image before continuing.', 'eidothea-image-optimizer'));}
            }
            throw $error;
        }
    }

    protected static function remove_stages(array $temps): void
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Short-lived, owned native staging files.
        foreach($temps as $temp)if(\is_file($temp))@\unlink($temp);
    }

    protected static function transaction_bytes(array $journal): int
    {
        $bytes=0;
        foreach($journal['files'] as $entry)if(!empty($entry['existed'])&&self::safe($entry['archive'])&&\is_file($entry['archive']))$bytes+=\filesize($entry['archive']);
        return $bytes;
    }

    private static function invalidate_transaction(int $id,array $journal): void
    {
        if (isset($journal['changed'], $journal['pages'])) {
            Page_Cache::selected_files_changed($id,$journal['changed'],$journal['pages']);
            return;
        }
        Page_Cache::attachment_changed($id);
    }

    /**
     * Older transactions identify private records by their previous paths.
     * Resolve them under the same media locks before verifying or replaying.
     */
    protected static function private_journal_paths(array $journal): ?array
    {
        foreach ($journal['locks'] as $image) {
            foreach ([false, true] as $backup) {
                $paths = Converter::record_paths($image, $backup);
                $target = \array_shift($paths);
                foreach ($paths as $legacy) {
                    if (!isset($journal['files'][$legacy])) {
                        continue;
                    }
                    $entry = $journal['files'][$legacy];
                    if (isset($journal['files'][$target]) || !self::safe($legacy)
                        || (\is_file($legacy) && !\in_array(\hash_file('sha256', $legacy),
                            [$entry['hash'], $entry['new_hash'], $entry['barrier_hash'] ?? ''], true))
                        || $target !== Converter::migrate_record($image, $backup)) {
                        return null;
                    }
                    $journal['files'][$target] = $entry;
                    unset($journal['files'][$legacy]);
                }
            }
        }
        return $journal;
    }

    protected function rollback(int $id,array $journal): bool
    {
        try {
            if(empty($journal['files'])||empty($journal['meta']))return false;
            $journal = self::private_journal_paths($journal);
            if (!$journal) return false;
            $preparing=($journal['phase']??'')==='preparing';
            foreach($journal['files'] as $path=>$entry){
                if(!self::safe($path)||!self::safe($entry['archive']))return false;
                if($preparing) {if($entry['existed'] ? (!\is_file($path)||\hash_file('sha256',$path)!==$entry['hash']) : \file_exists($path))return false;continue;}
                if($entry['existed']&&(!\is_file($entry['archive'])||\hash_file('sha256',$entry['archive'])!==$entry['hash']))return false;
                if(\is_file($path)&&!\in_array(\hash_file('sha256',$path),[$entry['hash'],$entry['new_hash'],$entry['barrier_hash']??''],true))return false;
            }
            if (!$preparing && isset($journal['changed']) && !$this->protect_restore($journal)) return false;
            foreach($journal['files'] as $path=>$entry){
                if($preparing)continue;
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod,WordPress.WP.AlternativeFunctions.rename_rename,WordPress.WP.AlternativeFunctions.unlink_unlink -- Local, symlink-rejected, hash-verified transaction paths require native flock/atomic rename/private modes; remote or filtered filesystem operations would weaken recovery guarantees.
                if($entry['existed']){$tmp=self::temporary($path);if(!\copy($entry['archive'],$tmp)||\hash_file('sha256',$tmp)!==$entry['hash']||!\chmod($tmp,$entry['mode']??0644)||!\rename($tmp,$path)){@\unlink($tmp);return false;}}
                // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Local, symlink-rejected, hash-verified transaction paths require native flock/atomic rename/private modes; remote or filtered filesystem operations would weaken recovery guarantees.
                elseif(\is_file($path)&&!\unlink($path))return false;
            }
            $keys = self::meta_keys();
            if (!empty($journal['format_change'])) $keys[] = '_wp_attached_file';
            if(!$preparing) foreach($journal['meta'] as $key=>$record){if(!\in_array($key,$keys,true))return false;if($record['exists'])\update_post_meta($id,$key,$record['value']);else \delete_post_meta($id,$key);}
            if(!$preparing) foreach($journal['meta'] as $key=>$record) {
                if(\metadata_exists('post',$id,$key)!==$record['exists'] || ($record['exists'] && \get_post_meta($id,$key,true)!==$record['value']))return false;
            }
            if (!$preparing && !empty($journal['format_change'])) {
                if ('image/png' !== ($journal['attachment_mime'] ?? '')) return false;
                $this->set_attachment_mime($id, $journal['attachment_mime']);
            }
            $history=\get_post_meta($id,self::HISTORY,true);$history=\is_array($history)?$history:[];$known=false;
            foreach($history as $previous)if(($previous['id']??'')===($journal['id']??''))$known=true;
            if(!$known){$journal['recovered']=true;$history[]=$journal;\update_post_meta($id,self::HISTORY,$history);if(\get_post_meta($id,self::HISTORY,true)!==$history)return false;$extra=0;foreach($journal['files'] as $entry)if(!empty($entry['existed'])&&\is_file($entry['archive']))$extra+=\filesize($entry['archive']);\update_post_meta($id,Converter::BACKUP_BYTES_META_KEY,(int)\get_post_meta($id,Converter::BACKUP_BYTES_META_KEY,true)+$extra);}
            elseif (!$preparing && isset($journal['changed'])) {
                \update_post_meta($id,Converter::BACKUP_BYTES_META_KEY,(int)\get_post_meta($id,Converter::BACKUP_BYTES_META_KEY,true)+self::transaction_bytes($journal));
            }
            \delete_post_meta($id,self::JOURNAL);self::invalidate_transaction($id,$journal);return !\get_post_meta($id,self::JOURNAL,true);
        }catch(\Throwable $error){return false;}
    }

    private function protect_restore(array $journal): bool
    {
        foreach ($journal['files'] as $path => $entry) {
            if (empty($entry['barrier_hash'])) continue;
            $state = $entry['existed'] ? \json_decode((string) \file_get_contents($entry['archive']), true) : ['schema'=>1];
            if (!\is_array($state)) return false;
            $state['replacement_pending'] = true;
            $contents = (string) \json_encode($state);
            if (\hash('sha256',$contents) !== $entry['barrier_hash']) return false;
            $temp = self::temporary($path);
            try {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod,WordPress.WP.AlternativeFunctions.rename_rename -- Same-directory atomic state barrier for the verified resize journal.
                if (false === \file_put_contents($temp,$contents) || !\chmod($temp,0600) || !\rename($temp,$path)) return false;
            } finally {
                self::remove_stages([$temp]);
            }
        }
        return true;
    }

    public function recover(int $id)
    {
        if (!\class_exists(Library_History::class) || !self::allowed($id)) return $this->recover_image($id);
        $started = \microtime(true);
        $file = (string) \get_attached_file($id);
        $before = self::safe($file) && \is_file($file) ? (int) \filesize($file) : 0;
        $result = $this->recover_image($id);
        \clearstatcache(true, $file);
        Library_History::emit('recover', $id, [
            'outcome' => \is_wp_error($result) ? 'failed' : 'success',
            'reason' => \is_wp_error($result) ? $result->get_error_code() : '',
            'seconds' => \microtime(true) - $started, 'before' => $before,
            'after' => self::safe($file) && \is_file($file) ? (int) \filesize($file) : 0,
            'source' => Library_History::source(),
        ], \wp_generate_uuid4());
        return $result;
    }

    private function recover_image(int $id)
    {
        if(!self::allowed($id))return new \WP_Error('denied',__('You cannot recover this image.', 'eidothea-image-optimizer'));
        $journal=\get_post_meta($id,self::JOURNAL,true);if(!\is_array($journal)||empty($journal['locks']))return new \WP_Error('missing',__('No interrupted replacement was found.', 'eidothea-image-optimizer'));
        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Local, symlink-rejected, hash-verified transaction paths require native flock/atomic rename/private modes; remote or filtered filesystem operations would weaken recovery guarantees.
        try {return self::locked($journal['locks'],function()use($id,$journal){if(!$this->rollback($id,$journal))self::fail(__('Recovery did not complete. Free disk space if needed, and ask an administrator to check changed files or missing verified backups.', 'eidothea-image-optimizer'));foreach($journal['files'] as $entry){$stage=$entry['stage']??null;if($stage&&self::safe($stage)&&0===\strpos(\basename($stage),'.helios-tmp-')&&\is_file($stage)&&\hash_file('sha256',$stage)===($entry['new_hash']??''))@\unlink($stage);}return true;});}catch(\Throwable $error){return new \WP_Error('recovery',$error->getMessage());}
    }

    public function restore_format(int $id)
    {
        if (!self::allowed($id)) {
            return new \WP_Error('denied', __('You cannot recover this image.', 'eidothea-image-optimizer'));
        }
        $failure = new \WP_Error('format_restore', __('The PNG restore point or the current files could not be verified. No changes were made.', 'eidothea-image-optimizer'));
        $marker = \get_post_meta($id, self::FORMAT_MARKER, true);
        $journal = self::format_transaction($id, $marker);
        if (!$journal || empty($journal['locks']) || empty($journal['files'])) return $failure;
        try {
            return self::locked($journal['locks'], function () use ($id, $marker, $journal, $failure) {
                \wp_cache_delete($id, 'post_meta');
                \clean_post_cache($id);
                $meta = \wp_get_attachment_metadata($id, true);
                if (\get_post_meta($id, self::JOURNAL, true) || \get_post_meta($id, self::FORMAT_MARKER, true) !== $marker
                    || !\is_array($meta) || self::format_metadata_revision($meta) !== $marker['metadata']
                    || \get_post_meta($id, '_wp_attached_file', true) !== $marker['file']
                    || 'image/webp' !== \get_post_mime_type($id)) return $failure;
                $journal = self::private_journal_paths($journal);
                if (!$journal) return $failure;
                foreach ($journal['files'] as $path => $entry) {
                    if (!self::safe($path) || !self::safe($entry['archive'])
                        || ('' === $entry['new_hash'] ? \file_exists($path) : !\is_file($path) || \hash_file('sha256',$path) !== $entry['new_hash'])
                        || ($entry['existed'] && (!\is_file($entry['archive']) || \hash_file('sha256',$entry['archive']) !== $entry['hash']))) {
                        return $failure;
                    }
                }
                \update_post_meta($id,self::JOURNAL,$journal);
                if (\get_post_meta($id,self::JOURNAL,true) !== $journal || !$this->rollback($id,$journal)) {
                    return new \WP_Error('recovery', __('Recovery is pending. Use Recover previous image to finish safely.', 'eidothea-image-optimizer'));
                }
                return true;
            });
        } catch (\Throwable $error) {
            return new \WP_Error('format_restore',$error->getMessage());
        }
    }

    private static function format_transaction(int $id, $marker): array
    {
        if (!\is_array($marker) || empty($marker['id'])) return [];
        foreach (\array_reverse((array) \get_post_meta($id, self::HISTORY, true)) as $transaction) {
            if (!empty($transaction['format_change']) && $marker['id'] === ($transaction['id'] ?? '')) return $transaction;
        }
        return [];
    }

    /** Private retained paths recorded by replacement, with a bound for one inventory visit. */
    public static function library_archives(int $id, bool &$incomplete): array
    {
        $archives = [];
        $checked = 0;
        foreach ((array) \get_post_meta($id, self::HISTORY, true) as $transaction) {
            foreach (($transaction['files'] ?? []) as $entry) {
                if (++$checked > 40 || \count($archives) >= 24) {
                    $incomplete = true;
                    return $archives;
                }
                if (empty($entry['existed'])) continue;
                $path = (string) ($entry['archive'] ?? '');
                $hash = (string) ($entry['hash'] ?? '');
                if (!self::safe($path) || !\is_file($path) || 64 !== \strlen($hash)) {
                    $incomplete = true;
                    continue;
                }
                $archives[] = ['path' => $path, 'hash' => $hash];
            }
        }
        return $archives;
    }

    public static function archive_bytes(int $id): int
    {
        $bytes=0;foreach((array)\get_post_meta($id,self::HISTORY,true) as $transaction)foreach(($transaction['files']??[]) as $entry)if(!empty($entry['existed'])&&self::safe($entry['archive'])&&\is_file($entry['archive']))$bytes+=\filesize($entry['archive']);return $bytes;
    }

    public function delete_archives(int $id): void
    {
        $transactions=(array)\get_post_meta($id,self::HISTORY,true);$pending=\get_post_meta($id,self::JOURNAL,true);if(\is_array($pending))$transactions[]=$pending;
        $active = self::format_transaction($id, \get_post_meta($id, self::FORMAT_MARKER, true));
        if (!$active && !empty($pending['format_change'])) $active = $pending;
        // A translated or duplicated attachment can still own the legacy PNG path.
        $legacy = (string) ($active['meta']['_wp_attached_file']['value'] ?? '');
        $shared = [];
        if ('' !== $legacy) {
            $owners = \get_posts([
                'post_type' => 'attachment',
                'post_status' => ['inherit', 'private', 'publish', 'draft', 'pending', 'future', 'trash'],
                'fields' => 'ids',
                'posts_per_page' => 2,
                'no_found_rows' => true,
                'update_post_meta_cache' => false,
                'update_post_term_cache' => false,
                // phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Exact attachment path and bounded lookup before deleting aliases.
                'meta_key' => '_wp_attached_file',
                'meta_value' => $legacy,
                // phpcs:enable
            ]);
            $shared = \array_diff($owners, [$id]);
        }
        foreach (($active['files'] ?? []) as $path => $entry) {
            if ($shared && !\in_array($path, $active['new_paths'] ?? [], true)) continue;
            if (self::safe($path) && \is_file($path) && \in_array(\hash_file('sha256', $path),
                [$entry['hash'], $entry['new_hash'], $entry['barrier_hash'] ?? ''], true)) {
                \wp_delete_file($path);
                Page_Cache::file_changed($path);
            }
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Local, symlink-rejected, hash-verified transaction paths require native flock/atomic rename/private modes; remote or filtered filesystem operations would weaken recovery guarantees.
        foreach($transactions as $transaction)foreach(($transaction['files']??[]) as $entry){$path=$entry['archive']??'';if(self::safe($path)&&\is_file($path)&&\hash_file('sha256',$path)===($entry['hash']??''))@\unlink($path);}
    }

    private function redirect(int $id,$result, string $success = ''): void
    {
        if ('' === $success) {
            $success = self::format_changed($id)
                ? __('WebP replacement published. Existing PNG URLs still work. Check affected pages after the cache refresh.', 'eidothea-image-optimizer')
                : __('Image replaced successfully. Its attachment ID, image URL and existing thumbnail URLs are unchanged. Purge any external CDN cache if the old image remains visible.', 'eidothea-image-optimizer');
        }
        \set_transient('helios_replace_notice_'.\get_current_user_id(),\is_wp_error($result)?$result->get_error_message():$success,120);
        \wp_safe_redirect(self::url($id));exit;
    }

    public function restore_format_post(): void
    {
        $id = \absint(\wp_unslash($_POST['attachment_id'] ?? 0));
        if (!self::allowed($id)) \wp_die(\esc_html__('You cannot recover this image.', 'eidothea-image-optimizer'), '', ['response' => 403]);
        \check_admin_referer('helios_restore_format_' . $id);
        $this->redirect($id, $this->restore_format($id), __('The previous PNG and its thumbnails were restored.', 'eidothea-image-optimizer'));
    }

    public function post(): void
    {
        $id=\absint(\wp_unslash($_POST['attachment_id']??0));if(!self::allowed($id))\wp_die(\esc_html__('You cannot replace this image.', 'eidothea-image-optimizer'),'', ['response'=>403]);
        \check_admin_referer('helios_replace_'.$id);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Server-provided upload path is checked with is_uploaded_file() below, then strict MIME/dimension/size/local-path checks in replace(); text sanitization would corrupt OS paths.
        $file=$_FILES['helios_replacement']??[];$file=\is_array($file)?$file:[];
        if(($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||empty($file['tmp_name'])||!\is_string($file['tmp_name'])||!\is_uploaded_file($file['tmp_name']))$this->redirect($id,new \WP_Error('upload',__('Choose a valid uploaded image within your server upload limit.', 'eidothea-image-optimizer')));
        $this->redirect($id,$this->replace($id,$file['tmp_name']));
    }

    public function recover_post(): void
    {
        $id=\absint(\wp_unslash($_POST['attachment_id']??0));if(!self::allowed($id))\wp_die(\esc_html__('You cannot recover this image.', 'eidothea-image-optimizer'),'', ['response'=>403]);
        \check_admin_referer('helios_replace_'.$id);$result=$this->recover($id);
        if(!\is_wp_error($result))$result=new \WP_Error('recovered',__('The previous image was recovered. You can now choose another replacement.', 'eidothea-image-optimizer'));
        $this->redirect($id,$result);
    }

    public static function render_panel(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only attachment panel selection; capability checked before reading media or rendering a nonce-protected form.
        $id=\absint(\wp_unslash($_GET['replace_attachment']??0));if(!self::allowed($id))return;
        $converted = self::format_changed($id);
        $mime = (string) \get_post_mime_type($id);
        $png = 'image/png' === $mime;
        $input = $png ? 'image/png,image/webp' : $mime;
        $pending=\get_post_meta($id,self::JOURNAL,true);$budget=\get_post_meta($id,Converter::BUDGET_META_KEY,true);$message=\get_transient('helios_replace_notice_'.\get_current_user_id());\delete_transient('helios_replace_notice_'.\get_current_user_id());
        ?>
        <section id="helios-replace" class="helios-view helios-card helios-view--narrow helios-guided-panel" tabindex="-1">
            <h2><?php \esc_html_e('Replace image', 'eidothea-image-optimizer'); ?></h2>
            <?php if($message):?><div class="notice notice-info inline" role="status"><p><?php echo \esc_html($message);?></p></div><?php endif;?>
            <p><strong><?php echo \esc_html(\wp_basename((string)\get_attached_file($id)));?></strong></p>
            <?php echo \wp_get_attachment_image($id,'medium',false,['loading'=>'lazy']);?>
            <?php /* translators: %d: cumulative image processing limit in seconds. */ ?>
            <?php if(\is_array($budget)&&($budget['status']??'')==='time_limit'):?><p role="alert"><?php echo \esc_html(\sprintf(__('Processing stopped at the %d-second image limit. Choose a smaller file.', 'eidothea-image-optimizer'),(int)($budget['limit']??20)));?></p><?php endif;?>
            <?php if ($converted && !$pending) : ?>
                <p><?php \esc_html_e('WordPress uses the new WebP files. The older URLs still work.', 'eidothea-image-optimizer'); ?></p>
                <p><?php \esc_html_e('Restoring brings back the original PNG and thumbnails. Eidothea removes the WebP files created by this replacement and requests a cache refresh for affected URLs.', 'eidothea-image-optimizer'); ?></p>
                <form method="post" action="<?php echo \esc_url(\admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="helios_restore_format">
                    <input type="hidden" name="attachment_id" value="<?php echo (int) $id; ?>">
                    <?php \wp_nonce_field('helios_restore_format_' . $id); ?>
                    <p><button class="button button-secondary" type="submit"><?php \esc_html_e('Restore previous PNG', 'eidothea-image-optimizer'); ?></button></p>
                </form>
            <?php else : ?>
                <p><?php \esc_html_e('Replace this image without changing where it is used across your site.', 'eidothea-image-optimizer'); ?></p>
                <?php if (!$pending && $png) : ?>
                    <p><strong><?php \esc_html_e('PNG → WebP', 'eidothea-image-optimizer'); ?></strong> <?php \esc_html_e('Choose a WebP to change format or a PNG to keep the current format.', 'eidothea-image-optimizer'); ?></p>
                    <?php if (!Backup_Access::confirmed()) : ?>
                        <p><?php \esc_html_e('Verify that original backups are private in Server checks before converting PNG to WebP.', 'eidothea-image-optimizer'); ?>
                            <a href="<?php echo \esc_url(Server_Environment::instructions_url()); ?>"><?php \esc_html_e('Server checks', 'eidothea-image-optimizer'); ?></a></p>
                    <?php endif; ?>
                <?php endif; ?>
                <details class="helios-help"><summary><?php \esc_html_e('What stays the same and how recovery works', 'eidothea-image-optimizer'); ?></summary>
                    <?php if ($png) : ?>
                        <p><?php \esc_html_e('The attachment ID stays the same. WordPress gets new WebP URLs and the previous URLs keep working with their original file formats. Eidothea retains the original files privately for a restore.', 'eidothea-image-optimizer'); ?></p>
                        <p><?php \esc_html_e('Eidothea requests a refresh for known pages and changed image URLs. An external CDN or browser may still need a refresh.', 'eidothea-image-optimizer'); ?></p>
                    <?php else : ?>
                        <p><?php \esc_html_e('Keep this attachment ID and its existing image and thumbnail URLs. Existing posts, featured images and galleries continue to use this attachment. Previous files are retained privately for recovery.', 'eidothea-image-optimizer'); ?></p>
                    <?php endif; ?>
                </details>
                <form method="post" enctype="multipart/form-data" action="<?php echo \esc_url(\admin_url('admin-post.php'));?>">
                    <input type="hidden" name="action" value="<?php echo $pending?'helios_recover_replace':'helios_replace_image';?>" />
                    <input type="hidden" name="attachment_id" value="<?php echo (int)$id;?>" /><?php \wp_nonce_field('helios_replace_'.$id);?>
                    <?php if($pending):?><p role="alert"><?php \esc_html_e('A replacement was interrupted. Recover the previous image before another operation.', 'eidothea-image-optimizer');?></p>
                    <?php else:?><p><label for="helios-replacement-file"><?php \esc_html_e('Choose a replacement up to 10 MB and 10 megapixels.', 'eidothea-image-optimizer');?></label></p><input id="helios-replacement-file" type="file" name="helios_replacement" accept="<?php echo \esc_attr($input);?>" required /><?php endif;?>
                    <p><button class="button button-primary" type="submit"><?php echo \esc_html($pending?__('Recover previous image','eidothea-image-optimizer'):__('Replace this image','eidothea-image-optimizer'));?></button></p>
                </form>
            <?php endif; ?>
            <p><a href="#helios-snapshot"><?php \esc_html_e('Back to overview','eidothea-image-optimizer');?></a></p>
        </section>
        <?php
    }

    public static function pending_replacement_id(): int
    {
        // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Indexed fixed recovery key, one ID only, no count/meta/term hydration.
        $ids = \get_posts(['post_type'=>'attachment','post_status'=>'inherit','fields'=>'ids','posts_per_page'=>1,'no_found_rows'=>true,'orderby'=>'ID','order'=>'ASC','update_post_meta_cache'=>false,'update_post_term_cache'=>false,'meta_key'=>self::JOURNAL,'meta_compare'=>'EXISTS']);
        return (int) ($ids[0] ?? 0);
    }

    public static function render_notice(): void
    {
        if(!\current_user_can('manage_options'))return;
        $id=self::pending_replacement_id();
        $pending=0 !== $id;
        if(!$pending) {
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Indexed fixed recovery keys, one ID only, no count/meta/term hydration; required to locate a pending recovery safely.
            $ids=\get_posts(['post_type'=>'attachment','post_status'=>'inherit','fields'=>'ids','posts_per_page'=>1,'no_found_rows'=>true,'orderby'=>'ID','order'=>'ASC','update_post_meta_cache'=>false,'update_post_term_cache'=>false,'meta_key'=>Converter::ERROR_META_KEY,'meta_value'=>['time_limit','too_large','memory','crashed'],'meta_compare'=>'IN']);
            $id=(int) ($ids[0] ?? 0);
        }
        if($id)echo '<div class="notice notice-warning is-dismissible"><p>'.\esc_html($pending?__('An image replacement was interrupted. Recover the previous image before continuing.', 'eidothea-image-optimizer'):__('Eidothea stopped a heavy or interrupted image. Replace it with a smaller file while keeping its site links.', 'eidothea-image-optimizer')).' <a href="'.\esc_url(self::url($id)).'">'.\esc_html($pending?__('Recover image', 'eidothea-image-optimizer'):__('Replace image', 'eidothea-image-optimizer')).'</a></p></div>';
    }

    public function notice(): void
    {
        if(!\current_user_can('manage_options'))return;$screen=\get_current_screen();if(!$screen||'upload' !== $screen->base)return;
        self::render_notice();
    }
}
