<?php

namespace WPHeroes\Eidothea;

\defined('ABSPATH') || exit;

/** Reduce the main file and its existing modern copies without changing public paths. */
final class Existing_Resize extends Replacement
{
    public const MIN_EDGE = 320;
    public const MAX_EDGE = 4096;
    private const MAX_BYTES = 10485760;
    private const MAX_PIXELS = 10000000;
    private const MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    public static function permitted(int $id): bool
    {
        return $id > 0 && \current_user_can('manage_options') && \current_user_can('edit_post', $id)
            && 'attachment' === \get_post_type($id);
    }

    public static function marked(int $id): bool
    {
        return (bool) \get_post_meta($id, self::RESIZE_MARKER, true);
    }

    private static function error(string $code): \WP_Error
    {
        $messages = [
            'denied' => __('You cannot resize this image.', 'eidothea-image-optimizer'),
            'edge' => __('Choose a maximum long edge between 320 and 4096 pixels.', 'eidothea-image-optimizer'),
            'pending' => __('Finish the pending image recovery before resizing.', 'eidothea-image-optimizer'),
            'format_replaced' => __('Restore the previous PNG before resizing this image.', 'eidothea-image-optimizer'),
            'resized' => __('This image already has a resize restore point. Restore it before making another change.', 'eidothea-image-optimizer'),
            'type' => __('Use a local JPEG, PNG or WebP of up to 10 MB and 10 megapixels.', 'eidothea-image-optimizer'),
            'backup' => __('A verified, private Eidothea original is required before resizing this image.', 'eidothea-image-optimizer'),
            'commerce' => __('Kept at full size for a WooCommerce product or gallery.', 'eidothea-image-optimizer'),
            'zoom' => __('Kept at full size because a zoom, gallery, lightbox or original link was found.', 'eidothea-image-optimizer'),
            'usage' => __('Eidothea could not verify how this image is used. It was kept at full size.', 'eidothea-image-optimizer'),
            'width' => __('The current image already fits this limit.', 'eidothea-image-optimizer'),
            'sizes' => __('An existing image size could not be preserved at this limit. Try a larger long edge.', 'eidothea-image-optimizer'),
            'changed' => __('The files, settings or usage changed. Run a fresh preview before applying.', 'eidothea-image-optimizer'),
            'worker' => __('The smaller file could not be prepared within the safe processing limits.', 'eidothea-image-optimizer'),
            'gain' => __('The proposed file was not smaller. Eidothea kept the current image.', 'eidothea-image-optimizer'),
            'variant' => __('An existing WebP or AVIF URL could not be preserved safely.', 'eidothea-image-optimizer'),
            'restore' => __('Eidothea could not verify the resize restore point and the current files. No further changes were made.', 'eidothea-image-optimizer'),
        ];
        return new \WP_Error($code, $messages[$code]);
    }

    /** Light checks for a single preview row. No public image bytes are changed. */
    public function inspect(int $id, int $edge)
    {
        if (!self::permitted($id)) return self::error('denied');
        if ($edge < self::MIN_EDGE || $edge > self::MAX_EDGE) return self::error('edge');
        if (\get_post_meta($id,self::JOURNAL,true)) return self::error('pending');
        if (self::marked($id)) return self::error('resized');
        if (self::format_changed($id)) return self::error('format_replaced');

        $file = (string) \get_attached_file($id, true);
        $mime = (string) \get_post_mime_type($id);
        $relative = (string) \get_post_meta($id, '_wp_attached_file', true);
        $root = \rtrim((string) \wp_get_upload_dir()['basedir'], '/');
        if (!\in_array($mime, self::MIMES, true) || '' === $relative || $file !== $root . '/' . $relative
            || !self::bounded_file($file)) {
            return self::error('type');
        }
        $info = Encoder::image_info($file);
        $meta = \wp_get_attachment_metadata($id, true);
        if (!is_array($meta) || !$info || $mime !== $info['mime'] || $info[0] * $info[1] > self::MAX_PIXELS
            || (int) ($meta['width'] ?? 0) !== $info[0] || (int) ($meta['height'] ?? 0) !== $info[1]
            || $relative !== ($meta['file'] ?? '')) {
            return self::error('type');
        }
        // Filtered local paths, even when they point to the same basename, are an unknown delivery path.
        if ($file !== (string) \get_attached_file($id) || Migration_Audit::skipped($id)) return self::error('usage');
        $usage = Library_References::resize_usage($id, $relative);
        if ($usage['risk']) return self::error($usage['risk']);

        $long = \max($info[0], $info[1]);
        if ($edge >= $long) return self::error('width');
        $width = \max(1, (int) \round($info[0] * $edge / $long));
        $height = \max(1, (int) \round($info[1] * $edge / $long));
        if (!$this->sizes_fit($file, $meta, $width, $height)) return self::error('sizes');

        $state_file = Converter::state_path($file);
        $state = self::bounded_file($state_file, 65535) ? \json_decode((string) \file_get_contents($state_file), true) : [];
        if (!empty($state['restore_pending']) || !empty($state['replacement_pending'])) return self::error('pending');
        $backup = Converter::backup_path($file);
        $hash = (string) \hash_file('sha256', $file);
        if (!Backup_Access::confirmed() || !self::bounded_file($backup) || !is_array($state) || 1 !== ($state['schema'] ?? null)
            || $hash !== ($state['current_sha256'] ?? '') || $backup !== (new Converter())->get_backup_file($id)) {
            return self::error('backup');
        }
        $original = Encoder::display_info($backup);
        if (!$original || $original[0] !== $info[0] || $original[1] !== $info[1] || $original['mime'] !== $mime) return self::error('backup');

        $variants = [];
        foreach (['webp', 'avif'] as $format) {
            $variant = $file . '.helios.' . $format;
            if (!\file_exists($variant) && !\is_link($variant)) continue;
            $recorded = $state['variants'][$format] ?? '';
            if (!self::bounded_file($variant) || '' === $recorded || $recorded !== \hash_file('sha256', $variant)) return self::error('variant');
            $old_size = Encoder::image_info($variant);
            if (!$old_size || $old_size[0] !== $info[0] || $old_size[1] !== $info[1] || $old_size['mime'] !== 'image/' . $format) return self::error('variant');
            $variants[$format] = $variant;
        }
        $bytes = \wp_filesize($file);
        $revision = \hash('sha256', (string) \wp_json_encode([$file,$meta,$state,$variants,$usage['pages'],Settings::encoding($id),Settings::get_option('optimization_seconds')]));
        return [
            'file' => $file, 'backup' => $backup, 'mime' => $mime, 'meta' => $meta, 'state_file' => $state_file, 'state' => $state,
            'variants' => $variants, 'pages' => $usage['pages'], 'revision' => $revision,
            'width' => $width, 'height' => $height, 'before_width' => $info[0], 'before_height' => $info[1], 'bytes' => $bytes,
            'estimate' => (int) \round($bytes * $width * $height / ($info[0] * $info[1])),
        ];
    }

    private static function bounded_file(string $file, int $max = self::MAX_BYTES): bool
    {
        return self::safe($file) && \is_file($file) && \is_readable($file) && \wp_filesize($file) > 0 && \wp_filesize($file) <= $max;
    }

    /** Keep every registered derivative byte-for-byte unchanged. No candidate can exceed the new main geometry. */
    private function sizes_fit(string $file, array $meta, int $width, int $height): bool
    {
        $sizes = (array) ($meta['sizes'] ?? []);
        if (\count($sizes) > 30) return false;
        foreach ($sizes as $size) {
            $name = $size['file'] ?? '';
            if (!is_string($name) || '' === $name || \basename($name) !== $name || false !== \strpos($name, '\\')) return false;
            $target = \dirname($file) . '/' . $name;
            $info = self::safe($target) && \is_file($target) ? Encoder::image_info($target) : false;
            if (!$info || $target === $file || $info[0] !== (int) ($size['width'] ?? 0)
                || $info[1] !== (int) ($size['height'] ?? 0) || $info[0] > $width || $info[1] > $height) return false;
        }
        return true;
    }

    private static function encode(array $plan, string $target, string $mime, float $seconds)
    {
        $result = Worker::run([
            'op' => 'resize', 'source' => $plan['backup'], 'target' => $target,
            'mime' => $plan['mime'], 'target_mime' => $mime, 'width' => $plan['width'], 'height' => $plan['height'],
            'imagick' => !empty(Converter::get_capabilities()['imagick']), 'fit' => true,
        ], $seconds);
        if (empty($result['ok'])) return self::error('worker');
        \clearstatcache(true, $target);
        $info = Encoder::image_info($target);
        if (!$info || $plan['width'] !== $info[0] || $plan['height'] !== $info[1] || $mime !== $info['mime']) return self::error('worker');
        return \wp_filesize($target);
    }

    /** One real encode in a private temporary path; caller already checked edit rights. */
    public function sample(int $id, int $edge)
    {
        $plan = $this->inspect($id, $edge);
        if (\is_wp_error($plan)) return $plan;
        try {
            return self::locked([$plan['file']], function () use ($id,$edge,$plan) {
                $fresh = $this->inspect($id, $edge);
                if (\is_wp_error($fresh) || $plan['revision'] !== $fresh['revision']) return self::error('changed');
                $temp = self::temporary($fresh['file']);
                try {
                    return self::encode($fresh,$temp,$fresh['mime'],\min(8,Converter::time_limit()));
                } finally {
                    self::remove_stages([$temp]);
                }
            });
        } catch (\Throwable $error) {
            return new \WP_Error('resize_sample', $error->getMessage());
        }
    }

    public function apply_resize(int $id, int $edge, string $revision)
    {
        $started = \microtime(true);
        $plan = $this->inspect($id, $edge);
        if (\is_wp_error($plan)) return $plan;
        try {
            return self::locked([$plan['file']], function () use ($id,$edge,$plan,$revision,$started) {
                $fresh = $this->inspect($id, $edge);
                if (\is_wp_error($fresh) || $revision !== $fresh['revision'] || $plan['file'] !== $fresh['file']) return self::error('changed');
                if ('' === Converter::migrate_record($fresh['file'], true)
                    || '' === Converter::migrate_record($fresh['file'], false)) return self::error('backup');
                $fresh = $this->inspect($id, $edge);
                if (\is_wp_error($fresh) || $fresh['revision'] !== $revision) return self::error('changed');
                return $this->apply_locked($id,$edge,$fresh,$started);
            });
        } catch (\Throwable $error) {
            return new \WP_Error('resize_failed',$error->getMessage());
        }
    }

    private function apply_locked(int $id, int $edge, array $plan, float $started)
    {
        $temps = [];
        $public = [$plan['file'] => $plan['mime']];
        foreach ($plan['variants'] as $format => $path) $public[$path] = 'image/' . $format;
        $sizes = [];
        $files = [];
        $state = ['schema'=>1,'backup_sha256'=>$plan['state']['backup_sha256'],'variants'=>[]];
        try {
            foreach ($public as $path => $mime) {
                $temp = self::temporary($path);
                $temps[] = $temp;
                $bytes = self::encode($plan,$temp,$mime,Converter::time_limit() - (\microtime(true)-$started));
                if (\is_wp_error($bytes)) return $bytes;
                if ($path === $plan['file'] && $bytes >= $plan['bytes']) return self::error('gain');
                if ($path !== $plan['file'] && $bytes >= $sizes[$plan['file']]) return self::error('variant');
                $sizes[$path] = $bytes;
                $files[$path] = ['stage' => $temp];
                $hash = \hash_file('sha256',$temp);
                if ($path === $plan['file']) $state['current_sha256'] = $hash;
                else $state['variants'][\substr($mime,6)] = $hash;
            }
            $temp = self::temporary($plan['state_file']);
            $temps[] = $temp;
            if (false === \file_put_contents($temp,(string) \wp_json_encode($state))) return self::error('worker');
            $files[$plan['state_file']] = ['stage' => $temp];
            $new_meta = $plan['meta'];
            $new_meta['width'] = $plan['width'];
            $new_meta['height'] = $plan['height'];
            $new_meta['filesize'] = $sizes[$plan['file']];
            if (isset($new_meta['image_meta']['orientation'])) $new_meta['image_meta']['orientation'] = 1;
            $fresh = $this->inspect($id,$edge);
            if (\is_wp_error($fresh) || $fresh['revision'] !== $plan['revision']) return self::error('changed');
            return $this->publish($id,$files,[$plan['state_file']=>$plan['state']],[$plan['file']],$plan['meta'],$started,$temps,
                static function (array $journal) use ($id,$plan,$new_meta): void {
                    \clearstatcache();
                    \wp_update_attachment_metadata($id,$new_meta);
                    $marker = ['id'=>$journal['id'],'metadata'=>self::metadata_revision($new_meta)];
                    \update_post_meta($id,self::RESIZE_MARKER,$marker);
                    if (\wp_get_attachment_metadata($id,true) !== $new_meta || \get_post_meta($id,self::RESIZE_MARKER,true) !== $marker) {
                        self::fail(__('The new dimensions could not be saved. Eidothea stopped the resize.', 'eidothea-image-optimizer'));
                    }
                    (new Converter())->record_existing_resize($id,$plan['file'],$new_meta,self::transaction_bytes($journal));
                }, ['changed'=>\array_keys($public),'pages'=>$plan['pages']]);
        } finally {
            self::remove_stages($temps);
        }
    }

    private static function metadata_revision(array $meta): string
    {
        return \hash('sha256', (string) \wp_json_encode($meta));
    }

    public function restore_resize(int $id)
    {
        if (!self::permitted($id)) return self::error('denied');
        if (\get_post_meta($id,self::JOURNAL,true)) return self::error('pending');
        $marker = \get_post_meta($id,self::RESIZE_MARKER,true);
        if (!\is_array($marker)) return self::error('restore');
        $history = (array) \get_post_meta($id,self::HISTORY,true);
        // Opt-in resize is always the most recent image transaction.
        $journal = \end($history);
        if (!\is_array($journal) || ($marker['id'] ?? '') !== ($journal['id'] ?? '')
            || empty($journal['locks']) || empty($journal['files']) || !isset($journal['changed'])) return self::error('restore');
        try {
            return self::locked($journal['locks'], function () use ($id,$marker,$journal) {
                $meta = \wp_get_attachment_metadata($id,true);
                if (\get_post_meta($id,self::JOURNAL,true) || \get_post_meta($id,self::RESIZE_MARKER,true) !== $marker
                    || !\is_array($meta) || self::metadata_revision($meta) !== $marker['metadata']
                    || $journal['locks'] !== [(string) \get_attached_file($id)]) return self::error('restore');
                $journal = self::private_journal_paths($journal);
                if (!$journal) return self::error('restore');
                foreach ($journal['files'] as $path => $entry) {
                    if (!self::bounded_file($path) || $entry['new_hash'] !== \hash_file('sha256',$path)
                        || !self::bounded_file($entry['archive']) || $entry['hash'] !== \hash_file('sha256',$entry['archive'])) return self::error('restore');
                }
                // A failed or interrupted restore can finish through the existing recovery action.
                \update_post_meta($id,self::JOURNAL,$journal);
                if (\get_post_meta($id,self::JOURNAL,true) !== $journal || !$this->rollback($id,$journal)) return self::error('pending');
                return true;
            });
        } catch (\Throwable $error) {
            return new \WP_Error('resize_restore',$error->getMessage());
        }
    }
}
