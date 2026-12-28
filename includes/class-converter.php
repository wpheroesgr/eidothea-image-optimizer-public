<?php

namespace WPHeroes\Eidothea;

\defined('ABSPATH') || exit;
require_once __DIR__ . '/class-queue-policy.php';

class Encoding_Yield extends \RuntimeException {}

class Converter
{
    public const BACKUP_META_KEY       = '_helios_original_backup';
    public const OPTIMIZED_AT_META_KEY = '_helios_optimized_at';
    public const REPORT_META_KEY       = '_helios_optimization_report';

    public const VARIANTS_META_KEY     = '_helios_variants';
    public const PROFILE_META_KEY      = '_helios_profile';
    public const SOURCE_BYTES_META_KEY = '_helios_source_bytes';
    public const SAVED_BYTES_META_KEY  = '_helios_saved_bytes';
    public const ERROR_META_KEY        = '_helios_last_error';
    public const BACKUP_BYTES_META_KEY = '_helios_backup_bytes';
    public const BUDGET_META_KEY       = '_helios_work_budget';
    public const ATTEMPTS_META_KEY     = '_helios_attempts';
    public const UPLOAD_HOOK           = 'helios_images_process_upload';
    private const CAPABILITIES_OPTION  = 'helios_images_capabilities';
    public const MIME_TYPES            = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    /** Reasons that mean "deliberately left alone", as opposed to a failure worth retrying. */
    public const SKIP_REASONS = ['cmyk', 'animated', 'animation_codec', 'animation_limits', 'animation_unsupported', 'animation_no_gain', 'profile', 'profile_variant', 'changed', 'original_unavailable'];

    private int $activeAttachment = 0;
    private array $budget = [];
    private float $stepStarted = 0.0;
    private bool $bounded = false;
    private int $operations = 0;

    private int $encodingAttachment = 0;
    private string $reason = '';
    private string $processingSize = '';

    public function get_processing_size(): string
    {
        return $this->processingSize;
    }
    private string $outcome = '';

    /** Set while a trusted background or CLI process, not a web request, owns the work. */
    private static int $system = 0;

    /** @var array<int, bool> Attachments whose original is being restored. */
    private static array $restoringAttachments = [];

    /**
     * @var array<string, mixed>|null
     */
    private static ?array $capabilities = null;

    public function register_hooks(): void
    {
        \add_filter('wp_generate_attachment_metadata', [$this, 'handle_attachment_metadata'], 20, 2);
        \add_action(self::UPLOAD_HOOK, [$this, 'process_upload'], 10, 2);
        \add_action('delete_attachment', [$this, 'handle_delete_attachment'], 5);
        \add_filter('manage_upload_columns', [$this, 'register_media_column']);
        \add_action('manage_media_custom_column', [$this, 'render_media_column'], 10, 2);
    }

    /**
     * @return array<string, mixed>
     */
    public static function get_capabilities(bool $refresh = false): array
    {
        if (! $refresh && null !== self::$capabilities) {
            return self::$capabilities;
        }

        $imagickReady = false;
        $version = self::capability_runtime();
        if (\class_exists('\Imagick')) {
            try {
                new \Imagick();
                $imagickReady = true;
                $version .= (string) (\Imagick::getVersion()['versionString'] ?? '');
            } catch (\Throwable $exception) {
                $imagickReady = false;
            }
        }
        $gdReady = \extension_loaded('gd') && \function_exists('gd_info') && \function_exists('imagecreatetruecolor') && \function_exists('imagecreatefromstring');
        if ($gdReady) {
            $version .= '|' . \md5((string) \json_encode(\gd_info()));
        }
        // Listed formats are not proof: encode once per library version and remember the answer.
        $cached = \function_exists('get_option') ? \get_option(self::CAPABILITIES_OPTION, []) : [];
        if ($refresh || ! \is_array($cached) || ($cached['version'] ?? '') !== $version || (int) ($cached['checked_at'] ?? 0) < \time() - 21600) {
            $cached = ['version' => $version, 'checked_at' => \time(), 'webp' => Encoder::can_encode('webp'), 'avif' => Encoder::can_encode('avif'), 'imagick_webp' => $imagickReady && Encoder::can_encode('webp', true), 'imagick_avif' => $imagickReady && Encoder::can_encode('avif', true)];
            if (\function_exists('update_option')) {
                \update_option(self::CAPABILITIES_OPTION, $cached, true);
            }
        }

        self::$capabilities = [
            'engine'  => $imagickReady ? 'Imagick' : ($gdReady ? 'GD' : 'None'),
            'imagick' => $imagickReady,
            'gd'      => $gdReady,
            'imagick_webp' => ! empty($cached['imagick_webp']),
            'imagick_avif' => ! empty($cached['imagick_avif']),
            'webp'    => ! empty($cached['webp']),
            'avif'    => ! empty($cached['avif']),
        ];

        return self::$capabilities;
    }

    private static function capability_runtime(): string
    {
        return 'server-probe-v2|' . PHP_VERSION . '|' . PHP_SAPI . '|' . \md5((string) \ini_get('disable_functions')) . '|' . (string) \phpversion('imagick') . '|';
    }

    /** Last recorded encoding check, without loading or running an encoder. */
    public static function recorded_capabilities(): array
    {
        $cached = \get_option(self::CAPABILITIES_OPTION, []);
        $time = \is_array($cached) ? (int) ($cached['checked_at'] ?? 0) : 0;
        $snapshot = ['status'=>'no_data', 'checked_at'=>null, 'webp'=>null, 'avif'=>null, 'imagick_webp'=>null, 'imagick_avif'=>null];
        if ($time < 1 || $time > \time() || !\is_string($cached['version'] ?? null)) return $snapshot;
        $snapshot['checked_at'] = $time;
        $snapshot['status'] = 0 !== \strpos($cached['version'], self::capability_runtime()) ? 'different_runtime' :
            ($time < \time() - 21600 ? 'stale' : 'recorded');
        foreach (['webp', 'avif', 'imagick_webp', 'imagick_avif'] as $format) {
            $snapshot[$format] = \is_bool($cached[$format] ?? null) ? $cached[$format] : null;
        }
        return $snapshot;
    }

    /** Run trusted background or CLI work that has no logged-in user. */
    public function run_as_system(callable $work)
    {
        self::$system++;
        try {
            return $work();
        } finally {
            self::$system--;
        }
    }

    /** optimized, partial, skipped, failed or busy for the most recent optimize_attachment() call. */
    public function get_last_outcome(): string
    {
        return $this->outcome;
    }

    public function get_last_reason(): string
    {
        return $this->reason;
    }

    public function get_last_reason_label(): string
    {
        return self::reason_label($this->reason);
    }

    private function can_process(int $attachmentId): bool
    {
        return self::$system > 0 || \current_user_can('edit_post', $attachmentId);
    }

    /**
     * WordPress has just created or regenerated sub-sizes from an untouched
     * original, so this is the first safe moment to schedule optimization.
     *
     * @param mixed $metadata
     * @return mixed
     */
    public function handle_attachment_metadata($metadata, int $attachmentId)
    {
        if (! \is_array($metadata) || isset(self::$restoringAttachments[$attachmentId]) || ! $this->is_supported_mime((string) \get_post_mime_type($attachmentId))
            || (\class_exists(Migration_Audit::class) && Migration_Audit::skipped($attachmentId))
            || (\class_exists(Existing_Resize::class) && Existing_Resize::marked($attachmentId))) {
            return $metadata;
        }
        $this->discard_stale_variants($attachmentId, $metadata);
        $mode = (string) Settings::get_option('upload_mode');
        if ('immediate' === $mode && Queue_Policy::status()['allowed']) {
            $this->run_as_system(function () use ($attachmentId, $metadata): void {
                $this->optimize($attachmentId, $metadata, false);
            });
            if (!\in_array($this->outcome,['pending','busy'],true)) Queue_Policy::finished($attachmentId);
        } elseif ('manual' !== $mode) {
            $this->schedule_upload($attachmentId, 0);
        }

        return $metadata;
    }

    private function schedule_upload(int $attachmentId, int $attempt): void
    {
        if (! \wp_next_scheduled(self::UPLOAD_HOOK, [$attachmentId, $attempt])) {
            \wp_schedule_single_event(\max(\time() + ($attempt > 0 ? 60 * $attempt : 5), Queue_Policy::status()['next']), self::UPLOAD_HOOK, [$attachmentId, $attempt]);
        }
    }

    public function process_upload(int $attachmentId, int $attempt = 0): void
    {
        if (!Queue_Policy::status()['allowed']) { $this->schedule_upload($attachmentId,$attempt); return; }
        $this->run_as_system(function () use ($attachmentId): void {
            $this->optimize_step($attachmentId);
        });
        if ('pending' === $this->outcome || ('busy' === $this->outcome && $attempt < 3)) {
            $this->schedule_upload($attachmentId, 'pending' === $this->outcome ? 0 : $attempt + 1);
        } else { Queue_Policy::finished($attachmentId); }
    }

    /** One encoding operation per web/cron step; file journals make retries idempotent. */
    public function optimize_step(int $attachmentId): bool
    {
        $started=\microtime(true);
        $this->bounded = true;
        $this->operations = 0;
        try {
            return $this->optimize_attachment($attachmentId);
        } catch (Encoding_Yield $yield) {
            \delete_post_meta($attachmentId, self::ATTEMPTS_META_KEY);
            $this->reason = '';
            $this->outcome = 'pending';
            Queue_Policy::record($attachmentId,'pending','',\microtime(true)-$started);
            return true;
        } finally {
            $this->bounded = false;
        }
    }

    private function encoding_checkpoint(): void
    {
        if ($this->bounded && $this->operations++ > 0) {
            throw new Encoding_Yield();
        }
    }

    public function optimize_attachment(int $attachmentId): bool
    {
        return $this->optimize($attachmentId, null, false);
    }

    /** Explicit single-image action: also accepts a main file replaced outside Eidothea as the new original. */
    public function reoptimize_attachment(int $attachmentId): bool
    {
        $done = $this->optimize($attachmentId, null, true);
        if ($done && 'skipped' !== $this->outcome) {
            Page_Cache::request_purge(); // An explicit action should be visible right away.
        }

        return $done;
    }

    /** Serialize changes to attachment quality with the encoder and replacement. */
    public function save_image_quality(int $id, array $quality): bool
    {
        return $this->with_file_lock((string) \get_attached_file($id), function () use ($id, $quality): bool {
            if (! \current_user_can('edit_post', $id) || ! $this->is_supported_mime((string) \get_post_mime_type($id))
                || \get_post_meta($id, '_helios_replace_journal', true) || $this->restore_interrupted($id)) {
                return false;
            }
            $stored = \get_post_meta($id, Settings::QUALITY_META, true);
            if ($stored === ($quality ?: '')) return true;

            // Invalidate before changing the setting so a failed meta write cannot leave stale work marked current.
            \delete_post_meta($id, self::PROFILE_META_KEY);
            if ('' !== \get_post_meta($id, self::PROFILE_META_KEY, true)) return false;

            if ($quality) \update_post_meta($id, Settings::QUALITY_META, $quality);
            else \delete_post_meta($id, Settings::QUALITY_META);

            return \get_post_meta($id, Settings::QUALITY_META, true) === ($quality ?: '');
        }, false);
    }

    private function optimize(int $attachmentId, ?array $metadata, bool $adopt): bool
    {
        $this->processingSize = '';
        $attemptStarted = \microtime(true);
        $track = \class_exists(Library_History::class);
        $before = $track ? $this->safe_filesize((string) \get_attached_file($attachmentId)) : 0;
        $this->reason = '';
        $this->outcome = 'busy';
        $this->encodingAttachment = $attachmentId;
        if (\function_exists('wp_raise_memory_limit')) {
            \wp_raise_memory_limit('image');
        }
        $file = (string) \get_attached_file($attachmentId);
        try {
            $result = $this->with_file_lock($file, function () use ($attachmentId, $metadata, $adopt) {
                return $this->optimize_attachment_locked($attachmentId, $metadata, $adopt);
            }, false);
        } catch (Encoding_Stopped $stopped) {
            \delete_post_meta($attachmentId, self::ATTEMPTS_META_KEY);
            $this->reason = $stopped->getMessage();
            $this->outcome = 'busy' === $this->reason ? 'busy' : 'failed';
            $result = false;
        } finally {
            if ($this->activeAttachment && $this->stepStarted>0) {
                $this->budget['spent']=(float)($this->budget['spent']??0)+\microtime(true)-$this->stepStarted;
                \update_post_meta($this->activeAttachment,self::BUDGET_META_KEY,$this->budget);
            }
            $this->activeAttachment = 0;$this->stepStarted=0.0;
            $this->encodingAttachment = 0;
        }
        if ('busy' === $this->outcome) {
            $this->reason = $this->is_processable_file($file) ? 'busy' : 'missing';
            $this->outcome = 'missing' === $this->reason ? 'failed' : 'busy';
        }
        if ($attachmentId > 0 && \in_array($this->outcome, ['failed', 'skipped', 'partial'], true) && 'denied' !== $this->reason) {
            \update_post_meta($attachmentId, self::ERROR_META_KEY, $this->reason);
        }

        if ($track && 'denied' !== $this->reason && \in_array($this->outcome, ['optimized', 'partial', 'skipped', 'failed'], true)) {
            $work = (array) \get_post_meta($attachmentId, self::BUDGET_META_KEY, true);
            Library_History::emit('optimize', $attachmentId, [
                'outcome' => $this->outcome, 'reason' => $this->reason,
                'seconds' => $work['spent'] ?? (\microtime(true) - $attemptStarted),
                'before' => $work['initial_bytes'] ?? $before, 'after' => $this->safe_filesize($file),
                'source' => Library_History::source(self::$system > 0),
            ], self::$system > 0 && !$adopt && 'failed' !== $this->outcome ? ($work['history_attempt'] ?? \wp_generate_uuid4()) : \wp_generate_uuid4());
        }
        Queue_Policy::record($attachmentId,$this->outcome,$this->reason,\microtime(true)-$attemptStarted);
        return $result;
    }

    private function optimize_attachment_locked(int $attachmentId, ?array $metadata, bool $adopt): bool
    {
        $file = (string) \get_attached_file($attachmentId);
        $mime = (string) \get_post_mime_type($attachmentId);
        $this->outcome = 'failed';

        if (! $attachmentId || ! $this->can_process($attachmentId)) {
            $this->reason = 'denied';
            return false;
        }
        if (\class_exists(Migration_Audit::class) && Migration_Audit::skipped($attachmentId)) {
            $this->reason = 'excluded';
            $this->outcome = 'skipped';
            return true;
        }
        if (! $this->is_supported_mime($mime) || ! $this->is_processable_file($file)) {
            $this->reason = 'missing';
            return false;
        }
        if (\get_post_meta($attachmentId, '_helios_replace_journal', true)) {
            $this->reason='replace_pending';return false;
        }
        if (\class_exists(Replacement::class) && Replacement::format_changed($attachmentId)) {
            $this->outcome = 'skipped';
            \update_post_meta($attachmentId, self::PROFILE_META_KEY, Settings::profile_marker($attachmentId));
            return true;
        }
        if (\class_exists(Existing_Resize::class) && Existing_Resize::marked($attachmentId)) {
            $this->outcome = 'skipped';
            $this->reason = 'excluded';
            \update_post_meta($attachmentId,self::PROFILE_META_KEY,Settings::profile_marker($attachmentId));
            return true;
        }
        if ($this->safe_filesize($file)>67108864) {
            $this->reason='too_large';return false; // Reject before hashing a multi-gigabyte upload.
        }
        $this->begin_budget($attachmentId, $file);
        if (! empty($this->read_file_state($file)['restore_pending'])) {
            $this->reason = 'restore_pending';
            return false;
        }
        if (null === $metadata) {
            $metadata = \wp_get_attachment_metadata($attachmentId);
            $metadata = \is_array($metadata) ? $metadata : [];
        }

        if ($this->is_excluded($file)) {
            $this->reason = 'excluded';
            $this->outcome = 'skipped';
            \update_post_meta($attachmentId, self::PROFILE_META_KEY, Settings::profile_marker($attachmentId));
            return true;
        }
        // Survives only when PHP is killed: memory, timeout or a crashing image library.
        $attempts = (int) \get_post_meta($attachmentId, self::ATTEMPTS_META_KEY, true);
        if ($attempts >= 2 && ! $adopt) {
            $this->reason = 'crashed';
            $this->outcome = 'failed';
            return false;
        }
        \update_post_meta($attachmentId, self::ATTEMPTS_META_KEY, $attempts + 1);
        $this->remove_stale_temporaries(\dirname($file));
        $work = \rtrim((string) \wp_get_upload_dir()['basedir'], '/') . '/helios-work';
        if (\is_dir($work) && !\is_link($work)) $this->remove_stale_temporaries($work);

        $summary = ['done' => 0, 'skipped' => 0, 'failed' => 0, 'reason' => ''];
        $this->tally($summary, $this->process_file($file, $mime, $adopt));
        if (0 === $summary['failed']) {
            $this->optimize_generated_sizes($file, $metadata, $summary);
        }

        if ($this->verified_backup($file)) {
            \update_post_meta($attachmentId, self::BACKUP_META_KEY, \wp_basename($this->build_backup_path($file)));
        }
        \delete_post_meta($attachmentId, self::ATTEMPTS_META_KEY);
        $this->reason = $summary['reason'];
        if ($summary['done'] > 0) {
            $this->store_report($attachmentId, $file, $metadata, $summary);
        }
        if ($summary['failed'] > 0) {
            $this->outcome = 'failed';
            return false;
        }
        // Remember the settings used, so unchanged images never re-enter the bulk queue.
        \update_post_meta($attachmentId, self::PROFILE_META_KEY, Settings::profile_marker($attachmentId));
        $this->outcome = 0 === $summary['skipped'] ? 'optimized' : ($summary['done'] > 0 ? 'partial' : 'skipped');
        if ('optimized' === $this->outcome) {
            \delete_post_meta($attachmentId, self::ERROR_META_KEY);
        }

        return true;
    }

    private function begin_budget(int $attachmentId, string $file): void
    {
        if (!\class_exists(Worker::class)) return; // File-level standalone fixtures do not load the WP worker.
        $state = $this->read_file_state($file);
        $source = (string) ($state['backup_sha256'] ?? \hash_file('sha256', $file));
        $budget = \get_post_meta($attachmentId, self::BUDGET_META_KEY, true);
        $profile = Settings::signature($attachmentId);
        $limit = self::time_limit();
        if (\is_array($budget) && ($budget['source'] ?? '') === $source && \in_array($budget['status'] ?? '', ['inflight', 'interrupted'], true)) {
            $budget['status'] = 'interrupted';
            \update_post_meta($attachmentId, self::BUDGET_META_KEY, $budget);
            throw new Encoding_Stopped('crashed');
        }
        if (!\is_array($budget) || ($budget['source']??'')!==$source || ($budget['profile']??'')!==$profile) {
            $budget = ['source'=>$source,'profile'=>$profile,'spent'=>0.0,'status'=>'running','limit'=>$limit,'initial_bytes'=>$this->safe_filesize($file)];
            if (\class_exists(Library_History::class)) $budget['history_attempt'] = \wp_generate_uuid4();
        }
        if (($budget['status']??'')==='time_limit' && $limit <= (int)($budget['limit']??$limit)) throw new Encoding_Stopped('time_limit');
        $budget['status']='running';$budget['limit']=$limit;$this->budget=$budget;$this->activeAttachment=$attachmentId;$this->stepStarted=\microtime(true);
    }

    public static function time_limit(): int
    {
        return \max(5, \min(60, (int) Settings::get_option('optimization_seconds') ?: 20));
    }

    private function encode(array $job): bool
    {
        if (!\class_exists(Worker::class)) {
            return 'compress'===$job['op'] ? Encoder::compress($job['source'],$job['target'],$job['mime'],$job['options'],$job['imagick']) : Encoder::convert($job['source'],$job['target'],$job['mime'],$job['format'],$job['options'],$job['imagick']);
        }
        $pre=$this->stepStarted>0?\microtime(true)-$this->stepStarted:0.0;
        $remaining = self::time_limit() - (float)($this->budget['spent']??0) - $pre;
        if ($this->activeAttachment) {
            $reservation=$this->budget;$reservation['spent']=(float)self::time_limit();$reservation['status']='inflight';
            \update_post_meta($this->activeAttachment,self::BUDGET_META_KEY,$reservation);
            if (\get_post_meta($this->activeAttachment,self::BUDGET_META_KEY,true)!==$reservation) throw new Encoding_Stopped('budget');
        }
        $result = Worker::run($job, $remaining);
        if ('busy'===$result['reason']) throw new Encoding_Stopped('busy');
        $this->budget['spent'] = (float)($this->budget['spent']??0) + $result['elapsed'] + $pre;
        $this->stepStarted=\microtime(true);
        if ('time_limit'===$result['reason']) $this->budget['status']='time_limit';
        if ($this->activeAttachment) \update_post_meta($this->activeAttachment, self::BUDGET_META_KEY, $this->budget);
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Allowlisted internal stop code, never HTML; translated and escaped only at UI boundaries.
        if (\in_array($result['reason'], ['time_limit','worker_unavailable','busy','budget'], true)) throw new Encoding_Stopped($result['reason']);
        if ('animate' === $job['op'] && !$result['ok']) {
            $this->reason = \in_array($result['reason'], ['animation_codec', 'animation_limits', 'animation_unsupported', 'animation_no_gain'], true) ? $result['reason'] : 'encoder';
        }
        return $result['ok'];
    }

    /** Excluded entries are matched against the path inside uploads, for example 2024/05 or a file name. */
    private function is_excluded(string $file): bool
    {
        $base = \wp_normalize_path((string) \wp_get_upload_dir()['basedir']);
        $relative = \ltrim(\substr(\wp_normalize_path($file), \strlen($base)), '/');
        foreach ((array) Settings::get_option('excluded_paths') as $entry) {
            if (\is_string($entry) && '' !== $entry && (0 === \strpos($relative, \rtrim($entry, '/') . '/') || $relative === $entry || \wp_basename($relative) === $entry)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Permanently delete verified backups of one attachment. Only ever called on an explicit request.
     *
     * @return int Bytes freed, or that would be freed.
     */
    public function prune_backups(int $attachmentId, int $minimumAge, bool $dryRun): int
    {
        if (\class_exists(Existing_Resize::class) && Existing_Resize::marked($attachmentId)) return 0;
        $file = (string) \get_attached_file($attachmentId);
        if (! $attachmentId || ! $this->can_process($attachmentId) || ! $this->is_processable_file($file)) {
            return 0;
        }

        return (int) $this->with_file_lock($file, function () use ($attachmentId, $file, $minimumAge, $dryRun): int {
            if (\class_exists(Existing_Resize::class) && Existing_Resize::marked($attachmentId)) return 0;
            $metadata = \wp_get_attachment_metadata($attachmentId);
            $freed = 0;
            foreach ($this->attachment_files($file, \is_array($metadata) ? $metadata : []) as $target) {
                $work = function () use ($target, $minimumAge, $dryRun): int {
                    return $this->prune_backup($target, $minimumAge, $dryRun);
                };
                $freed += (int) ($target === $file ? $work() : $this->with_file_lock($target, $work, 0));
            }
            if (! $dryRun && $freed > 0) {
                \delete_post_meta($attachmentId, self::BACKUP_META_KEY);
                \update_post_meta($attachmentId, self::BACKUP_BYTES_META_KEY, 0);
            }

            return $freed;
        }, 0);
    }

    private function prune_backup(string $file, int $minimumAge, bool $dryRun): int
    {
        $backup = $this->build_backup_path($file);
        $state = $this->read_file_state($file);
        if (! empty($state['restore_pending']) || ! $this->is_processable_file($file) || ! $this->is_processable_file($backup)) {
            return 0;
        }
        // The live image must be exactly what Helios wrote; otherwise the backup may be the only good copy.
        $hash = (string) \hash_file('sha256', $backup);
        $expected = (string) ($state['backup_sha256'] ?? $state['pruned_sha256'] ?? '');
        if ('' === $expected || ! \hash_equals($expected, $hash) || ($state['current_sha256'] ?? '') !== \hash_file('sha256', $file)) {
            return 0;
        }
        if ($minimumAge > 0 && (int) \filemtime($backup) > \time() - $minimumAge) {
            return 0;
        }
        $bytes = $this->safe_filesize($backup);
        if ($dryRun) {
            return $bytes;
        }
        // Recorded first: an interrupted prune is recognised and can be repeated.
        $state['pruned_sha256'] = $hash;
        unset($state['backup_sha256']);
        if (! $this->write_file_state($file, $state)) {
            return 0;
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Hash-verified Helios backup, removed on explicit request.
        return \unlink($backup) ? $bytes : 0;
    }

    /** @param array<string, mixed> $summary */
    private function tally(array &$summary, string $result): void
    {
        if ('partial' === $result) {
            $summary['done']++;
            $summary['skipped']++;
        } else {
            $summary[$result]++;
        }
        // A real failure takes precedence over an earlier skip or optional format.
        if ('failed' === $result || ('done' !== $result && '' === $summary['reason'])) {
            $summary['reason'] = '' !== $this->reason ? $this->reason : 'encoder';
        }
    }

    /** @return string done, partial, skipped or failed */
    private function process_file(string $file, string $mime, bool $adopt): string
    {
        $this->reason = '';
        if ($this->is_processable_file($file) && $this->safe_filesize($file)>67108864) {
            $this->reason='too_large';return 'failed';
        }
        if (! empty($this->read_file_state($file)['restore_pending'])) {
            $this->reason = 'restore_pending';
            return 'failed';
        }
        if (! $this->has_free_space($file)) {
            $this->reason = 'disk';
            return 'failed';
        }
        if (! $this->reconcile_external_change($file, $adopt)) {
            if ('changed' === $this->reason) {
                $this->delete_owned_variants($file); // They show the previous picture.
            }
            return \in_array($this->reason, self::SKIP_REASONS, true) ? 'skipped' : 'failed';
        }
        $state = $this->read_file_state($file);
        if ((! empty($state['backup_sha256']) && ! $this->verified_backup($file)) || ! empty($state['pruned_sha256'])) {
            $knownOriginal = $state['backup_sha256'] ?? $state['pruned_sha256'];
            if (! \hash_equals((string) $knownOriginal, (string) \hash_file('sha256', $file))) {
                // Pruning already ended work under the inherited setting; preserve the published files.
                if (!empty($state['pruned_sha256']) && (!$this->encodingAttachment || !Settings::image_quality($this->encodingAttachment))) return 'done';
                $this->reason = 'original_unavailable';
                return 'skipped';
            }
        }
        $keep = Settings::is_enabled('keep_original');
        if ($keep) {
            $ok = $this->optimize_raster_file($file, $mime);
        } else {
            // Without a verified backup the original is never rewritten; modern copies are still safe.
            $this->reason = Encoder::unsupported_reason($file, $mime, $this->can_use_imagick());
            $ok = '' === $this->reason && ([] !== $this->read_file_state($file) || $this->write_file_state($file, ['current_sha256' => \hash_file('sha256', $file), 'variants' => []]));
        }
        if (!$ok && 'animated' === $this->reason) {
            return $this->process_animated_file($file, $mime, $keep);
        }
        if ($ok && $this->generate_modern_variants($file, $mime)) {
            return 'done';
        }

        if ('profile_variant' === $this->reason) {
            return 'partial'; // The original and any supported formats have completed.
        }
        return \in_array($this->reason, self::SKIP_REASONS, true) ? 'skipped' : 'failed';
    }

    /**
     * Animations never enter the static encoder. GIF uses a WebP sidecar and
     * remains the fallback. An existing WebP can only be replaced with a verified backup.
     */
    private function process_animated_file(string $file, string $mime, bool $keep): string
    {
        if (!Settings::is_enabled('enable_webp')) {
            return 'skipped';
        }
        if (!\class_exists(Worker::class) || !$this->can_use_imagick()) {
            $this->reason = 'animation_codec';
            return 'skipped';
        }
        if (!\in_array($mime, ['image/gif', 'image/webp'], true) || (!$keep && 'image/webp' === $mime)) {
            $this->reason = 'animation_unsupported';
            return 'skipped';
        }
        $this->reason = '';
        if ($keep && !$this->ensure_original_backup($file)) {
            $this->reason = 'backup';
            return 'failed';
        }
        $state = $this->read_file_state($file);
        $hash = (string) \hash_file('sha256', $file);
        if (!$state) {
            $state = ['current_sha256' => $hash, 'variants' => []];
            if (!$this->write_file_state($file, $state)) {
                $this->reason = 'backup';
                return 'failed';
            }
        }
        if ($hash !== ($state['current_sha256'] ?? '')) {
            $this->reason = 'changed';
            return 'skipped';
        }

        if ('image/gif' === $mime) {
            $written = $this->write_variant($file, $mime, 'webp', true);
        } else {
            $written = $this->optimize_animated_webp($file, $state);
        }
        if ($written && 'animation_no_gain' !== $this->reason) {
            return 'done';
        }
        if ('' === $this->reason) {
            $this->reason = 'variant';
        }
        return \in_array($this->reason, self::SKIP_REASONS, true) ? 'skipped' : 'failed';
    }

    private function optimize_animated_webp(string $file, array $state): bool
    {
        if ('animation-v1' === ($state['optimized_profile'] ?? '')) {
            if (!empty($state['kept_original'])) {
                $this->reason = 'animation_no_gain';
            }
            return true;
        }
        $backup = $this->build_backup_path($file);
        $limit = $this->safe_filesize($file);
        $this->encoding_checkpoint();
        $written = $this->atomic_image_write($file, 'image/webp', function (string $temporary) use ($backup, $limit): bool {
            return $this->encode(['op' => 'animate', 'source' => $backup, 'target' => $temporary, 'mime' => 'image/webp', 'limit' => $limit]);
        }, $file, function (string $temporary) use ($file, &$state): bool {
            $state['pending_sha256'] = \hash_file('sha256', $temporary);
            return $this->write_file_state($file, $state);
        });
        if (!$written && 'animation_no_gain' !== $this->reason) {
            return false;
        }
        $state['current_sha256'] = \hash_file('sha256', $file);
        $state['optimized_profile'] = 'animation-v1';
        $state['kept_original'] = !$written;
        unset($state['pending_sha256'], $state['optimized_quality']);
        return $this->write_file_state($file, $state);
    }

    /**
     * Bring state in line with a file that changed since Helios last wrote it.
     * Thumbnails are derived data and are simply adopted; a changed main file is
     * only adopted on an explicit request.
     */
    private function reconcile_external_change(string $file, bool $adopt): bool
    {
        $state = $this->read_file_state($file);
        if ([] === $state || ! empty($state['restore_pending'])) {
            return true; // Nothing recorded, or rejected later with its own reason.
        }
        $hash = \hash_file('sha256', $file);
        if (($state['current_sha256'] ?? '') === $hash) {
            return true;
        }
        if (($state['pending_sha256'] ?? '') === $hash) {
            // Interrupted between rename and commit: these are our own bytes.
            $state['current_sha256'] = $hash;
            unset($state['pending_sha256'], $state['optimized_profile']);
            return $this->write_file_state($file, $state);
        }
        if (! $adopt) {
            $this->reason = 'changed';
            return false;
        }
        $backup = $this->build_backup_path($file);
        if (\file_exists($backup) && ! $this->verified_backup($file)) {
            $this->reason = 'backup';
            return false;
        }
        $this->delete_owned_variants($file);
        foreach ([$backup, self::state_path($file)] as $owned) {
            if ($this->is_processable_file($owned)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Hash-verified Helios backup or state superseded by a newer image.
                \unlink($owned);
            }
        }

        return true;
    }

    /** Sidecars of regenerated files must never outlive the pixels they were made from. */
    private function discard_stale_variants(int $attachmentId, array $metadata): void
    {
        $file = (string) \get_attached_file($attachmentId);
        $stale = false;
        foreach ($this->attachment_files($file, $metadata) as $target) {
            $state = $this->read_file_state($target);
            if ([] !== $state && $this->is_processable_file($target) && ($state['current_sha256'] ?? '') !== \hash_file('sha256', $target) && ($state['pending_sha256'] ?? '') !== \hash_file('sha256', $target)) {
                $this->delete_owned_variants($target);
                $stale = true;
            }
        }
        if ($stale || [] === (array) ($metadata['sizes'] ?? [])) {
            \delete_post_meta($attachmentId, self::PROFILE_META_KEY);
        }
        if ($stale) {
            \delete_post_meta($attachmentId, self::VARIANTS_META_KEY);
        }
    }

    private function delete_owned_variants(string $file): void
    {
        foreach (['webp', 'avif'] as $format) {
            $this->delete_owned_variants_of($file, $format);
        }
    }

    private function delete_owned_variants_of(string $file, string $format): void
    {
        if ($this->owned_variant($file, $format, true)) {
            Page_Cache::file_changed($this->replace_extension($file, $format));
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Hash-verified Helios sidecar.
            @\unlink($this->replace_extension($file, $format));
            Page_Cache::request_purge();
        }
    }

    /**
     * Every physical file WordPress records for an attachment, deduplicated.
     *
     * @return array<int, string>
     */
    private function attachment_files(string $file, array $metadata): array
    {
        $names = [\wp_basename($file)];
        foreach ((array) ($metadata['sizes'] ?? []) as $size) {
            $name = \is_array($size) ? ($size['file'] ?? '') : '';
            if (\is_string($name) && '' !== $name && \basename($name) === $name && false === \strpos($name, '\\')) {
                $names[] = $name;
            }
        }

        return \array_map(static function (string $name) use ($file): string {
            return \dirname($file) . '/' . $name;
        }, \array_values(\array_unique($names)));
    }

    /** Remove everything Eidothea created, so deleting media never leaves private originals online. */
    public function handle_delete_attachment(int $attachmentId): void
    {
        $file = (string) \get_attached_file($attachmentId);
        $metadata = \wp_get_attachment_metadata($attachmentId);
        if ('' === $file) {
            return;
        }
        $files = $this->attachment_files($file, \is_array($metadata) ? $metadata : []);
        if (\is_array($metadata) && ! empty($metadata['original_image']) && \is_string($metadata['original_image'])) {
            $files[] = \dirname($file) . '/' . \wp_basename($metadata['original_image']); // Processed by 0.2 betas.
        }
        $edits = \get_post_meta($attachmentId, '_wp_attachment_backup_sizes', true);
        foreach (\is_array($edits) ? $edits : [] as $edit) {
            if (! empty($edit['file']) && \is_string($edit['file'])) {
                $files[] = \dirname($file) . '/' . \wp_basename($edit['file']);
            }
        }
        foreach (\array_unique($files) as $target) {
            $owned = [];
            foreach (['webp', 'avif'] as $format) {
                if ($this->owned_variant($target, $format, true)) {
                    $owned[] = $this->replace_extension($target, $format);
                }
            }
            $backup = $this->build_backup_path($target);
            $pruned = (string) ($this->read_file_state($target)['pruned_sha256'] ?? '');
            if ($this->verified_backup($target) || ('' !== $pruned && \is_file($backup) && \hash_equals($pruned, (string) \hash_file('sha256', $backup)))) {
                $owned[] = $backup;
            }
            $owned = \array_merge($owned, $this->aside_files($target));
            // State and lock names are exclusive to Helios. State goes last: it proves ownership.
            $owned[] = self::state_path($target);
            $owned[] = $target . '.helios-lock';
            foreach ($owned as $path) {
                if ($this->is_processable_file($path)) {
                    \wp_delete_file($path);
                }
            }
        }
    }

    /**
     * @param array<string, string> $columns
     * @return array<string, string>
     */
    public function register_media_column(array $columns): array
    {
        $columns['helios_optimization'] = __('Eidothea', 'eidothea-image-optimizer');

        return $columns;
    }

    public function render_media_column(string $columnName, int $attachmentId): void
    {
        if ('helios_optimization' !== $columnName) {
            return;
        }

        echo $this->get_media_metric_markup($attachmentId); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    }

    /**
     * @return array<string, mixed>
     */
    public function get_attachment_report(int $attachmentId): array
    {
        return $this->load_attachment_report($attachmentId);
    }

    public function has_backup(int $attachmentId): bool
    {
        $file = \get_attached_file($attachmentId);

        if (! $this->is_processable_file($file)) {
            return false;
        }

        return $this->verified_backup($file);
    }

    /**
     * Full-size image and older backup that the owner has to choose between.
     * Empty when nothing is undecided; "older" is missing when only thumbnails are.
     *
     * @return array<string, mixed>
     */
    public function get_choice(int $attachmentId): array
    {
        $file = (string) \get_attached_file($attachmentId);
        if (! Settings::is_enabled('keep_original') || ! $this->is_processable_file($file)) {
            return [];
        }
        $metadata = \wp_get_attachment_metadata($attachmentId);
        $undecided = \array_filter($this->attachment_files($file, \is_array($metadata) ? $metadata : []), function (string $target): bool {
            return $this->is_undecided($target);
        });
        if ([] === $undecided) {
            return [];
        }
        $choice = ['current' => $this->describe_choice($file)];
        if (\in_array($file, $undecided, true)) {
            $choice['older'] = $this->describe_choice($this->build_backup_path($file));
            $choice['interchangeable'] = $this->same_shape($file, $this->build_backup_path($file));
        }

        return $choice;
    }

    /** @return array<string, int|string> */
    private function describe_choice(string $file): array
    {
        $info = Encoder::image_info($file);

        return [
            'hash'   => (string) \hash_file('sha256', $file),
            'width'  => (int) ($info[0] ?? 0),
            'height' => (int) ($info[1] ?? 0),
            'bytes'  => $this->safe_filesize($file),
            'time'   => (int) \filemtime($file),
        ];
    }

    private function same_shape(string $first, string $second): bool
    {
        $a = Encoder::image_info($first);
        $b = Encoder::image_info($second);

        return $a && $b && $a[0] === $b[0] && $a[1] === $b[1] && $a['mime'] === $b['mime'];
    }

    /** A different backup exists and nothing records whose it is. */
    private function is_undecided(string $file): bool
    {
        $backup = $this->build_backup_path($file);

        return $this->is_processable_file($file) && [] === $this->read_file_state($file) && $this->is_processable_file($backup)
            && ! \file_exists(self::state_path($file)) && \hash_file('sha256', $backup) !== \hash_file('sha256', $file);
    }

    /** The unrecorded backup, only while the owner still has to decide about it. */
    public function get_undecided_backup_file(int $attachmentId): string
    {
        $file = (string) \get_attached_file($attachmentId);

        return $this->is_undecided($file) ? $this->build_backup_path($file) : '';
    }

    /**
     * Settle which file is the original. Nothing is deleted: the other one is kept under a private name.
     *
     * @param string $keep current or older
     * @param array<string, string> $seen Hashes of the files the owner compared.
     */
    public function choose_original(int $attachmentId, string $keep, array $seen): bool
    {
        if (\class_exists(Existing_Resize::class) && Existing_Resize::marked($attachmentId)) return false;
        $this->reason = 'denied';
        $this->outcome = 'failed';
        $file = (string) \get_attached_file($attachmentId);
        if (! $attachmentId || ! $this->can_process($attachmentId) || ! \in_array($keep, ['current', 'older'], true)) {
            return false;
        }
        $this->reason = 'busy';

        return (bool) $this->with_file_lock($file, function () use ($attachmentId, $file, $keep, $seen): bool {
            $choice = $this->get_choice($attachmentId);
            if ([] === $choice) {
                $this->reason = 'choice_changed';
                return false;
            }
            foreach (['current', 'older'] as $side) {
                if ((string) ($choice[$side]['hash'] ?? '') !== (string) ($seen[$side] ?? '')) {
                    $this->reason = 'choice_changed'; // Decide only about the files that were shown.
                    return false;
                }
            }
            if ('older' === $keep && empty($choice['interchangeable'])) {
                $this->reason = 'choice_shape';
                return false;
            }
            $metadata = \wp_get_attachment_metadata($attachmentId);
            foreach ($this->attachment_files($file, \is_array($metadata) ? $metadata : []) as $target) {
                $work = function () use ($target, $file, $keep): bool {
                    // Thumbnails are derived data: the ones in use are kept.
                    return $this->settle_original($target, $target === $file ? $keep : 'current');
                };
                if ($target !== $file && ! $this->is_undecided($target)) {
                    continue;
                }
                if (! ($target === $file ? $work() : $this->with_file_lock($target, $work, false))) {
                    $this->reason = 'disk' === $this->reason ? 'disk' : 'backup';
                    return false;
                }
            }
            foreach ([self::OPTIMIZED_AT_META_KEY, self::REPORT_META_KEY, self::PROFILE_META_KEY, self::VARIANTS_META_KEY, self::SOURCE_BYTES_META_KEY, self::SAVED_BYTES_META_KEY, self::ERROR_META_KEY] as $key) {
                \delete_post_meta($attachmentId, $key);
            }
            $this->reason = '';
            $this->outcome = 'optimized';

            return true;
        }, false);
    }

    /** Caller must hold the file lock. Every step can be interrupted and repeated. */
    private function settle_original(string $file, string $keep): bool
    {
        if (! $this->is_undecided($file)) {
            // Already settled, or interrupted once both files were identical.
            return null !== $this->ensure_original_backup($file);
        }
        if (! $this->has_free_space($file)) {
            $this->reason = 'disk';
            return false;
        }
        $backup = self::migrate_record($file, true);
        if ('' === $backup) {
            return false;
        }
        // First secure the file that loses its place, then replace it in one step.
        if (! $this->set_aside('older' === $keep ? $file : $backup, $file)) {
            return false;
        }
        if ('older' === $keep) {
            $done = $this->atomic_image_write($file, $this->detect_mime($file), static function (string $temporary) use ($backup): bool {
                return \copy($backup, $temporary);
            }, null, static function (string $temporary) use ($backup): bool {
                return \hash_file('sha256', $temporary) === \hash_file('sha256', $backup);
            });
        } else {
            $done = $this->copy_backup($file, $backup, true);
        }

        return $done && null !== $this->ensure_original_backup($file);
    }

    /** The hash in the name makes the copy repeatable and proves that Eidothea made it. */
    private function aside_path(string $file, string $hash): string
    {
        $info = \pathinfo($file);
        $suffix = '-' . \substr($hash, 0, 16) . '-previous-helios-original.' . $info['extension'];
        return self::existing_record(\array_map(static function (string $stem) use ($suffix): string {
            return $stem . $suffix;
        }, self::record_stems($file)));
    }

    private function set_aside(string $source, string $file): bool
    {
        $hash = (string) \hash_file('sha256', $source);
        $target = $this->aside_path($file, $hash);
        if (\file_exists($target)) {
            return $this->is_processable_file($target) && \hash_file('sha256', $target) === $hash;
        }

        return $this->copy_backup($source, $target);
    }

    /** @return array<int, string> */
    private function aside_files(string $file): array
    {
        $info = \pathinfo($file);
        $found = [];
        foreach (self::record_stems($file) as $pathStem) {
            $directory = \dirname($pathStem);
            if (!\is_dir($directory)) {
                continue;
            }
            $pattern = '/^' . \preg_quote(\basename($pathStem), '/') . '-([0-9a-f]{16})-previous-helios-original\.' . \preg_quote($info['extension'] ?? '', '/') . '$/';
            foreach (\scandir($directory) ?: [] as $name) {
                $path = $directory . '/' . $name;
                if (1 === \preg_match($pattern, $name, $match) && $this->is_processable_file($path)
                    && 0 === \strpos((string) \hash_file('sha256', $path), $match[1])) {
                    $found[] = $path;
                }
            }
        }

        return $found;
    }

    /** Read-only snapshot for an ordinary attachment restore. Never initialize keys or migrate records. */
    public function recovery_snapshot(int $id): array
    {
        $result = ['status' => 'unavailable', 'verified' => 0, 'required' => null, 'free' => null];
        if (!Existing_Resize::permitted($id)) return $result;
        if (\get_post_meta($id, '_helios_replace_journal', true)) {
            return ['status' => 'pending'] + $result;
        }
        if (Existing_Resize::marked($id) || Replacement::format_changed($id)) return ['status' => 'resize'] + $result;
        $file = (string) \get_attached_file($id);
        if (!$this->is_supported_mime((string) \get_post_mime_type($id)) || !$this->is_processable_file($file)) return $result;
        $dir = dirname($file);
        $free = function_exists('disk_free_space') ? @disk_free_space($dir) : false;
        $result['free'] = false === $free ? null : $free;
        $work = self::work_directory($file, false);
        if ('' === $work || realpath($dir) !== $dir) return $result;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Atomic local restore requires writable directories.
        if (!is_writable($dir) || !is_writable($work)) return $result;
        if (!\get_option('helios_images_record_key', '')) return ['status' => 'records'] + $result;
        $meta = \wp_get_attachment_metadata($id);
        $sizes = $meta['sizes'] ?? [];
        if (!is_array($sizes) || count($sizes) > 64) return ['status' => 'limit'] + $result;
        $targets = [$file => true];
        foreach ($sizes as $size) {
            $name = $size['file'] ?? '';
            if (!is_string($name) || '' === $name || basename($name) !== $name || false !== strpos($name, '\\')) return $result;
            $targets[$dir . '/' . $name] = true;
        }
        $bytes = 0;
        foreach ($targets as $target => $_) {
            if (!$this->is_processable_file($target) || is_link($target . '.helios-lock')) return $result;
            $paths = self::record_paths($target, true, false);
            $states = self::record_paths($target, false, false);
            if (!$paths || !$states) return ['status' => 'records'] + $result;
            foreach ([$paths, $states] as $set) {
                if (is_link($set[1]) || (file_exists($set[0]) && file_exists($set[1]))) return ['status' => 'records'] + $result;
                if (is_link($set[2]) || file_exists($set[2])) return ['status' => 'legacy'] + $result;
            }
            $backup = self::existing_record($paths);
            $record = self::existing_record($states);
            $state = $this->read_file_state($target, false);
            if (!$state && (is_link($record) || file_exists($record))) return ['status' => 'records'] + $result;
            if (!empty($state['restore_pending']) || !empty($state['replacement_pending'])) return ['status' => 'pending'] + $result;
            if (!file_exists($backup) && !is_link($backup)) {
                if ($target !== $file && empty($state['backup_sha256'])) continue;
                return ['status' => 'missing'] + $result;
            }
            if (!$this->is_processable_file($backup)) return $result;
            $bytes += filesize($target) + filesize($backup);
            if ($bytes > 64 * 1048576) return ['status' => 'limit'] + $result;
            $hash = $state['backup_sha256'] ?? '';
            if (!is_string($hash) || '' === $hash || $hash !== hash_file('sha256', $backup)) return ['status' => 'invalid'] + $result;
            $current = Encoder::image_info($target);
            $original = Encoder::image_info($backup);
            if (!$current || !$original || $current[0] !== $original[0] || $current[1] !== $original[1] || $current['mime'] !== $original['mime']) {
                return ['status' => 'invalid'] + $result;
            }
            ++$result['verified'];
        }
        // Allow for rollback copies, staging and a 64 MiB reserve. No disk space is allocated.
        $result['required'] = 64 * 1048576 + $bytes;
        $result['status'] = false === $free ? 'unknown' : ($free < $result['required'] ? 'low' : 'verified');
        return $result;
    }

    public function restore_interrupted(int $attachmentId): bool
    {
        return ! empty($this->read_file_state((string) \get_attached_file($attachmentId))['restore_pending']);
    }

    /** Path of the verified original, or an empty string. */
    public function get_backup_file(int $attachmentId): string
    {
        return $this->has_backup($attachmentId) ? $this->build_backup_path((string) \get_attached_file($attachmentId)) : '';
    }

    /** One temporary preview in the existing worker slot, without touching published files. */
    public function quality_sample(int $id, array $presets): array
    {
        return $this->with_file_lock((string) \get_attached_file($id), function () use ($id, $presets): array {
            $source = $this->comparison_file($id, 'original');
            $mime = (string) \get_post_mime_type($id);
            if ('' === $source || ! \in_array($mime, self::MIME_TYPES, true) || ! $this->has_free_space($source)) return [];
            $temporary = \tempnam(\sys_get_temp_dir(), 'helios-preview-');
            if (false === $temporary) return [];
            try {
                $result = Worker::run(['op' => 'quality_sample', 'source' => $source, 'target' => $temporary,
                    'mime' => $mime, 'options' => $presets, 'imagick' => $this->can_use_imagick()], \min(8, self::time_limit()));
                \clearstatcache(true, $temporary);
                $size = \filesize($temporary);
                if (empty($result['ok']) || empty($result['sample']['preset']) || empty($result['sample']['trait'])
                    || $size < 1 || $size > 1048576 || (Encoder::image_info($temporary)['mime'] ?? '') !== $mime) return [];
                $bytes = \file_get_contents($temporary);
                if (false === $bytes) return [];
                return [
                    'preset' => $result['sample']['preset'],
                    'trait' => $result['sample']['trait'],
                    'mime' => $mime,
                    'preview' => \base64_encode($bytes),
                    'original' => Backup_Access::comparison_url($id, 'original'),
                ];
            } finally {
                \wp_delete_file($temporary);
            }
        }, []);
    }

    /** Returns one locally verified preview file. The caller must enforce edit permissions. */
    public function comparison_file(int $id, string $format): string
    {
        $file = (string) \get_attached_file($id);
        if (! $this->is_processable_file($file) || \get_post_meta($id, '_helios_replace_journal', true)) return '';
        $state = $this->read_file_state($file);
        if (! empty($state['restore_pending']) || ! empty($state['replacement_pending'])) return '';
        if ('original' === $format) {
            if ($this->verified_backup($file)) $file = $this->build_backup_path($file);
            elseif (! empty($state['backup_sha256']) || ! empty($state['pruned_sha256'])
                || ($state['kept_original'] ?? true) === false
                || \file_exists($this->build_backup_path($file))) return '';
        } elseif ('current' !== $format) {
            if (! \in_array($format, ['webp', 'avif'], true) || ! $this->owned_variant($file, $format)
                || ($state['current_sha256'] ?? '') !== \hash_file('sha256', $file)) return '';
            $file = $this->replace_extension($file, $format);
        }
        $bytes = $this->safe_filesize($file);
        return $bytes > 0 && $bytes <= 16777216 ? $file : '';
    }

    /** @return array<string, array{url: string, bytes: int, width: int, height: int}> */
    public function get_comparison(int $id): array
    {
        if (! \current_user_can('edit_post', $id)) return [];
        $formats = [];
        foreach (['original', 'current', 'webp', 'avif'] as $format) {
            $file = $this->comparison_file($id, $format);
            $info = '' !== $file ? Encoder::display_info($file) : false;
            if ($info) $formats[$format] = [
                'url' => Backup_Access::comparison_url($id, $format),
                'bytes' => $this->safe_filesize($file),
                'width' => (int) $info[0],
                'height' => (int) $info[1],
            ];
        }
        return $formats;
    }

    public function restore_attachment(int $attachmentId): bool
    {
        if (\class_exists(Replacement::class) && Replacement::format_changed($attachmentId)) {
            return false; // The replacement panel verifies both sets of public files before restoring.
        }

        $file = (string) \get_attached_file($attachmentId);
        $track = \class_exists(Library_History::class) && $this->can_process($attachmentId);
        $started = \microtime(true);
        $before = $track ? $this->safe_filesize($file) : 0;
        $restored = $this->with_file_lock($file, function () use ($attachmentId) {
            return $this->restore_attachment_locked($attachmentId);
        }, false);
        if ($restored) \delete_post_meta($attachmentId, self::BUDGET_META_KEY);
        if ($track) {
            Library_History::emit('restore', $attachmentId, [
                'outcome' => $restored ? 'success' : 'failed', 'reason' => $restored ? '' : $this->reason,
                'seconds' => \microtime(true) - $started, 'before' => $before, 'after' => $this->safe_filesize($file),
                'source' => Library_History::source(self::$system > 0),
            ], \wp_generate_uuid4());
        }
        return $restored;
    }

    private function restore_attachment_locked(int $attachmentId): bool
    {
        if (\class_exists(Existing_Resize::class) && Existing_Resize::marked($attachmentId)) return false;
        if (\get_post_meta($attachmentId, '_helios_replace_journal', true)) {
            $this->reason='replace_pending';return false;
        }
        $file = \get_attached_file($attachmentId);
        $mime = (string) \get_post_mime_type($attachmentId);

        if (! $attachmentId || ! $this->can_process($attachmentId) || ! $this->is_supported_mime($mime) || ! $this->is_processable_file($file)) {
            return false;
        }

        $metadata = \wp_get_attachment_metadata($attachmentId);
        $metadata = is_array($metadata) ? $metadata : [];
        $files = [$file];
        $seen = [realpath($file) => true];
        foreach ((array) ($metadata['sizes'] ?? []) as $size) {
            $name = $size['file'] ?? '';
            if (! is_string($name) || basename($name) !== $name || false !== strpos($name, '\\')) {
                return false;
            }
            $target = dirname($file) . '/' . $name;
            if (! $this->is_processable_file($target)) {
                return false;
            }
            $canonical = realpath($target);
            if (isset($seen[$canonical])) {
                continue; // Multiple WP size names may identify one physical image.
            }
            $seen[$canonical] = true;
            if (file_exists($this->build_backup_path($target))) {
                $files[] = $target;
            }
        }
        return $this->with_additional_locks(array_slice($files, 1), function () use ($attachmentId, $file, $metadata, $files): bool {
            return $this->restore_files($attachmentId, $file, $metadata, $files);
        });
    }

    private function with_additional_locks(array $files, callable $work): bool
    {
        if ([] === $files) {
            return $work();
        }
        $file = array_shift($files);
        return $this->with_file_lock($file, function () use ($files, $work): bool {
            return $this->with_additional_locks($files, $work);
        }, false);
    }

    private function restore_files(int $attachmentId, string $file, array $metadata, array $files): bool
    {
        // Validate the entire restore set before replacing any file. Restore the
        // exact owned originals of thumbnails rather than regenerating and orphaning state.
        foreach ($files as $target) {
            if (! $this->is_processable_file($target) || ! $this->verified_backup($target)) {
                return false;
            }
            $backup = $this->build_backup_path($target);
            $before = Encoder::image_info($target);
            $after = Encoder::image_info($backup);
            if (! $before || ! $after || $before[0] !== $after[0] || $before[1] !== $after[1] || $before['mime'] !== $after['mime']
                || '' === self::migrate_record($target, true)) {
                return false;
            }
        }
        // Stop front-end delivery of copies that are about to disappear.
        \delete_post_meta($attachmentId, self::VARIANTS_META_KEY);
        // Persist recovery intent before replacing any image; only explicit
        // restore retry may complete interrupted recovery.
        foreach ($files as $target) {
            $state = $this->read_file_state($target);
            $state['restore_pending'] = true;
            if (! $this->write_file_state($target, $state)) {
                return false;
            }
        }
        $rollback = [];
        try {
            foreach ($files as $target) {
                $temporary = self::temporary_for($target);
                if (false === $temporary || ! copy($target, $temporary)) {
                    throw new \RuntimeException('Unable to stage restore rollback.');
                }
                $rollback[$target] = $temporary;
            }
            $journal = $this->read_file_state($file);
            foreach ($rollback as $temporary) {
                $journal['restore_rollback'][basename($temporary)] = hash_file('sha256', $temporary);
            }
            if (! $this->write_file_state($file, $journal)) {
                throw new \RuntimeException('Unable to persist restore recovery journal.');
            }
            foreach ($files as $target) {
                $backup = $this->build_backup_path($target);
                if (! $this->atomic_image_write($target, $this->detect_mime($target), static function (string $temporary) use ($backup): bool { return copy($backup, $temporary); })) {
                    throw new \RuntimeException('Unable to restore an image.');
                }
            }
        } catch (\Throwable $error) {
            foreach ($rollback as $target => $temporary) {
                if (is_file($temporary)) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Local-filesystem-only safety operation; requires native atomic rename, exclusive creation or flock-compatible resource, not remote WP_Filesystem transports.
                    chmod($temporary, fileperms($target) & 0777);
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Local-filesystem-only safety operation; requires native atomic rename, exclusive creation or flock-compatible resource, not remote WP_Filesystem transports.
                    rename($temporary, $target);
                }
            }
            return false;
        } finally {
            foreach ($rollback as $temporary) {
                if (is_file($temporary)) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Local-filesystem-only safety operation; requires native atomic rename, exclusive creation or flock-compatible resource, not remote WP_Filesystem transports.
                    unlink($temporary);
                }
            }
        }
        $journal = $this->read_file_state($file);
        foreach ((array) ($journal['restore_rollback'] ?? []) as $name => $hash) {
            if (! is_string($name) || basename($name) !== $name || 0 !== strpos($name, '.helios-rollback-')) {
                continue;
            }
            $temporary = dirname($file) . '/' . $name;
            if ($this->is_processable_file($temporary) && is_string($hash) && hash_equals($hash, hash_file('sha256', $temporary))) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only hash-verified local rollback artifacts recorded by this restore.
                unlink($temporary);
            }
        }
        $this->delete_attachment_variants($file, $metadata);
        foreach (array_reverse($files) as $target) {
            $state = $this->read_file_state($target);
            $state['current_sha256'] = hash_file('sha256', $target);
            $state['variants'] = [];
            unset($state['optimized_quality'], $state['optimized_profile'], $state['pending_sha256'], $state['variant_profile'], $state['variant_skipped'], $state['variant_unsupported'], $state['variant_pending'], $state['restore_pending'], $state['restore_rollback']);
            if (! $this->write_file_state($target, $state)) {
                return false;
            }
        }
        foreach ([self::OPTIMIZED_AT_META_KEY, self::REPORT_META_KEY, self::PROFILE_META_KEY, self::SOURCE_BYTES_META_KEY, self::SAVED_BYTES_META_KEY, self::BACKUP_BYTES_META_KEY, self::ERROR_META_KEY] as $key) {
            \delete_post_meta($attachmentId, $key);
        }

        Page_Cache::attachment_changed($attachmentId);
        return true;
    }

    /** @param array<string, mixed> $summary */
    private function optimize_generated_sizes(string $fullSizeFile, array $metadata, array &$summary): void
    {
        $excluded = (array) Settings::get_option('excluded_sizes');
        $seen = [\realpath($fullSizeFile) => true];
        foreach ((array) ($metadata['sizes'] ?? []) as $sizeName => $sizeData) {
            if ($summary['failed'] > 0) {
                break; // A later encoding yield must never hide an earlier failure.
            }
            if (\in_array((string) $sizeName, $excluded, true)) {
                continue;
            }
            $this->processingSize = (string) $sizeName;
            $name = \is_array($sizeData) ? ($sizeData['file'] ?? '') : '';
            $sizeFile = \is_string($name) ? \dirname($fullSizeFile) . '/' . $name : '';
            if (! \is_string($name) || '' === $name || \basename($name) !== $name || false !== \strpos($name, '\\') || ! $this->is_processable_file($sizeFile)) {
                $this->reason = 'missing_size';
                $this->tally($summary, 'failed');
                continue;
            }
            $canonical = \realpath($sizeFile);
            if (isset($seen[$canonical])) {
                continue; // Multiple WP size names may identify one physical image.
            }
            $seen[$canonical] = true;
            $mime = $this->detect_mime($sizeFile);
            if (! $this->is_supported_mime($mime)) {
                continue; // WordPress may be configured to output AVIF or other sub-sizes directly.
            }
            $this->reason = 'busy';
            $this->tally($summary, (string) $this->with_file_lock($sizeFile, function () use ($sizeFile, $mime): string {
                return $this->process_file($sizeFile, $mime, true);
            }, 'failed'));
        }
    }

    private function optimize_raster_file(string $file, string $mime): bool
    {
        if (! $this->is_processable_file($file) || $this->detect_mime($file) !== $mime) {
            $this->reason = 'invalid';
            return false;
        }
        $this->reason = Encoder::unsupported_reason($file, $mime, $this->can_use_imagick());
        if ('' !== $this->reason) {
            return false;
        }
        $state = $this->read_file_state($file);
        if (! empty($state['pruned_sha256']) && empty($state['restore_pending']) && ($state['current_sha256'] ?? '') === \hash_file('sha256', $file)) {
            return true; // Its original was deleted on request: compressing again would only lose quality.
        }
        if (! $this->ensure_original_backup($file)) {
            // A backup nobody recorded may or may not be the original of this file. Retrying cannot settle that.
            $this->reason = [] === $this->read_file_state($file) && \file_exists($this->build_backup_path($file)) ? 'backup_unknown' : 'backup';
            return false;
        }
        $state = $this->read_file_state($file);
        if (! empty($state['restore_pending'])) {
            $this->reason = 'restore_pending';
            return false;
        }
        if (($state['current_sha256'] ?? '') !== \hash_file('sha256', $file)) {
            $this->reason = 'changed'; // External modification or interrupted state commit: never guess.
            return false;
        }
        $options = Settings::encoding($this->encodingAttachment);
        $profile = 'image/png' === $mime ? $options['preset'] : $options['preset'] . ':' . $options['image/webp' === $mime ? 'webp' : 'jpeg'];
        if (($state['optimized_profile'] ?? null) === $profile) {
            return true; // Retry after interruption does not recompress an already completed original.
        }
        $backup = $this->build_backup_path($file);
        $this->encoding_checkpoint();
        $smaller = true;
        $success = $this->atomic_image_write($file, $mime, function (string $temporary) use ($backup, $mime, $options): bool {
            return $this->encode(['op'=>'compress','source'=>$backup,'target'=>$temporary,'mime'=>$mime,'options'=>$options,'imagick'=>$this->can_use_imagick()]);
        }, null, function (string $temporary) use ($file, $backup, &$state, &$smaller): bool {
            // Never ship a bigger file than the one the user uploaded.
            $smaller = $this->safe_filesize($temporary) < $this->safe_filesize($backup) * 0.98;
            if (! $smaller && ! \copy($backup, $temporary)) {
                return false;
            }
            $state['pending_sha256'] = \hash_file('sha256', $temporary);
            return $this->write_file_state($file, $state);
        });
        if (! $success) {
            $this->reason = 'encoder';
            return false;
        }
        $state['current_sha256'] = \hash_file('sha256', $file);
        $state['optimized_profile'] = $profile;
        $state['kept_original'] = ! $smaller;
        unset($state['pending_sha256'], $state['optimized_quality']);

        return $this->write_file_state($file, $state);
    }

    /** Return the private work directory on the same filesystem as a local destination. */
    public static function work_directory(string $target, bool $create = true): string
    {
        $uploads = \wp_get_upload_dir();
        $base = \realpath((string) ($uploads['basedir'] ?? ''));
        if (!$base) {
            return '';
        }
        $work = $base . '/helios-work';
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- The work directory must be private and use the local filesystem.
        if (\is_link($work) || (!\is_dir($work) && (!$create || (!@\mkdir($work, 0700) && !\is_dir($work))))) {
            return '';
        }
        $directory = @\lstat($work);
        $destination = @\stat(\dirname($target));
        if (!$directory || !$destination || ($directory['mode'] & 0170077) !== 0040000 || $directory['dev'] !== $destination['dev']) {
            return '';
        }

        return $work;
    }

    /** @return string|false */
    public static function temporary_for(string $target)
    {
        $work = self::work_directory($target);
        if ('' === $work) return false;

        try {
            $temporary = $work . '/.helios-tmp-' . \bin2hex(\random_bytes(32));
        } catch (\Exception $error) {
            return false;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- WP_Filesystem does not support exclusive creation of a local staging file.
        $handle = @\fopen($temporary, 'xb');
        if (false === $handle) {
            return false;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the exclusively created native stream.
        \fclose($handle);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Enforce owner-only mode before any private data is written.
        if (!\chmod($temporary, 0600)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the empty file reserved by this call.
            \unlink($temporary);
            return false;
        }
        return $temporary;
    }

    /** Write only validated complete output; failures leave the prior file untouched. */
    private function atomic_image_write(string $target, string $mime, callable $writer, ?string $source = null, ?callable $beforeCommit = null): bool
    {
        $source = $source ?? $target;
        if (! $this->is_processable_file($source) || dirname($source) !== dirname($target) || is_link($target) || (file_exists($target) && ! $this->is_processable_file($target))) {
            return false;
        }
        $temporary = self::temporary_for($target);
        if (false === $temporary) {
            return false;
        }
        try {
            if (! $writer($temporary) || $this->detect_mime($temporary) !== $mime || $this->safe_filesize($temporary) < 1) {
                return false;
            }
            $before = Encoder::display_info($source);
            $after = Encoder::display_info($temporary);
            if (! $before || ! $after || $before[0] !== $after[0] || $before[1] !== $after[1]) {
                return false;
            }
            if ($beforeCommit && ! $beforeCommit($temporary)) {
                return false;
            }
            // Retain the web server's access mode; the staging file starts at 0600.
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Local-filesystem-only safety operation; requires native atomic rename, exclusive creation or flock-compatible resource, not remote WP_Filesystem transports.
            if (! chmod($temporary, fileperms($source) & 0777)) {
                return false;
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Local-filesystem-only safety operation; requires native atomic rename, exclusive creation or flock-compatible resource, not remote WP_Filesystem transports.
            $published=rename($temporary, $target);
            if ($published) Page_Cache::file_changed($target);
            return $published;
        } finally {
            if (is_file($temporary)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Local-filesystem-only safety operation; requires native atomic rename, exclusive creation or flock-compatible resource, not remote WP_Filesystem transports.
                unlink($temporary);
            }
        }
    }

    private function generate_modern_variants(string $file, string $mime): bool
    {
        if (! $this->is_processable_file($file)) {
            return false;
        }
        $capabilities = self::get_capabilities();
        $skippedReason = '';
        foreach (['webp', 'avif'] as $format) {
            if (! Settings::is_enabled('enable_' . $format) || 'image/' . $format === $mime || empty($capabilities[$format])) {
                continue;
            }
            $this->reason = '';
            if (! $this->write_variant($file, $mime, $format)) {
                if ('profile_variant' === $this->reason) {
                    $skippedReason = $this->reason;
                    continue; // Other formats may preserve the profile safely.
                }
                $this->reason = '' !== $this->reason ? $this->reason : 'variant';
                return false; // Do not yield later and mask a failure in an earlier format.
            }
        }
        $this->reason = $skippedReason;
        return '' === $skippedReason;
    }

    /** True when the best available outcome is on disk, including "no smaller copy exists". */
    private function write_variant(string $file, string $mime, string $format, bool $animated = false): bool
    {
        $target = $this->replace_extension($file, $format);
        if (! $this->is_processable_file($file) || ! \in_array($format, ['webp', 'avif'], true)) {
            return false;
        }
        $state = $this->read_file_state($file);
        $owned = $this->owned_variant($file, $format);
        if (\file_exists($target) && ! $owned) {
            return false; // Never overwrite a pre-existing or externally modified file.
        }
        // Encode from the untouched original so quality loss never stacks.
        $source = $this->verified_backup($file) ? $this->build_backup_path($file) : $file;
        $options = Settings::encoding($this->encodingAttachment);
        $profile = \implode(':', [$options['preset'], $options[$format], \substr((string) \hash_file('sha256', $source), 0, 16), $this->safe_filesize($file)]);
        if ($animated) {
            $profile = 'animation-v1:' . $profile;
        } elseif ('avif' === $format) {
            $profile = 'v2:' . $profile; // Revisit decisions made by the old AVIF-vs-WebP gate.
        }
        $webpFile = $this->replace_extension($file, 'webp');
        $efficient = 'avif' === $format && Settings::is_enabled('efficient_formats') && Settings::is_enabled('enable_webp');
        $webpBytes = $efficient && $this->owned_variant($file, 'webp') ? $this->safe_filesize($webpFile) : 0;
        if ($efficient) $profile .= ':efficient:' . self::time_limit() . ':' . $webpBytes;
        if (($owned && ($state['variant_profile'][$format] ?? '') === $profile) || (! $owned && ($state['variant_skipped'][$format] ?? '') === $profile)) {
            if ($animated && !$owned) {
                $this->reason = 'animation_no_gain';
            }
            return true;
        }
        if (!$animated && '' !== Encoder::variant_unsupported_reason($source, $mime, $format, $this->can_use_imagick())) {
            $state['variant_unsupported'][$format] = 'profile_variant';
            if (! $this->write_file_state($file, $state)) {
                return false;
            }
            $this->reason = 'profile_variant';
            return false; // An unsupported profile/codec is a safe skip, never a repeated encode.
        }
        unset($state['variant_unsupported'][$format]);
        $limit = $this->safe_filesize($file);
        $remaining = self::time_limit() - (float) ($this->budget['spent'] ?? 0)
            - ($this->stepStarted > 0 ? \microtime(true) - $this->stepStarted : 0);
        if ($webpBytes > 0 && $webpBytes <= $limit * 0.6 && $remaining < 3) {
            return $this->skip_variant($file, $format, $profile, 'variant_budget', $state, $owned);
        }

        $this->encoding_checkpoint();
        $stopped = '';
        $started = \microtime(true);
        $written = $this->atomic_image_write($target, 'image/' . $format, function (string $temporary) use ($source, $mime, $format, $options, $animated, $limit): bool {
            if ($animated) {
                return $this->encode(['op' => 'animate', 'source' => $source, 'target' => $temporary, 'mime' => $mime, 'limit' => $limit]);
            }
            return $this->encode(['op'=>'convert','source'=>$source,'target'=>$temporary,'mime'=>$mime,'format'=>$format,'options'=>$options,'imagick'=>$this->can_use_imagick()]);
        }, $file, function (string $temporary) use ($file, $format, $limit, $webpBytes, $started, &$state, &$stopped): bool {
            $bytes = $this->safe_filesize($temporary);
            if ($bytes >= $limit) {
                $stopped = 'variant_size';
                return false;
            }
            if ($webpBytes > 0 && $bytes >= $webpBytes) {
                $stopped = 'variant_webp_smaller';
                return false;
            }
            if ($webpBytes > 0 && \microtime(true) - $started > 1 && $bytes >= $webpBytes * 0.95) {
                $stopped = 'variant_small_gain';
                return false;
            }
            // Record ownership before the rename so a crash cannot orphan the sidecar.
            $state['variant_pending'][$format] = \hash_file('sha256', $temporary);
            return $this->write_file_state($file, $state);
        });
        if ($animated && 'animation_no_gain' === $this->reason) {
            if ($this->skip_variant($file, $format, $profile, 'variant_size', $state, $owned)) {
                return true;
            }
            $this->reason = 'variant';
        }
        if ('' !== $stopped) return $this->skip_variant($file, $format, $profile, $stopped, $state, $owned);
        if (! $written) {
            return false;
        }
        $state['variants'][$format] = \hash_file('sha256', $target);
        unset($state['variant_pending'][$format]);
        $state['variant_profile'][$format] = $profile;
        unset($state['variant_skipped'][$format], $state['variant_policy_note'][$format]);

        return $this->write_file_state($file, $state);
    }

    private function skip_variant(string $file, string $format, string $profile, string $reason, array $state, bool $owned): bool
    {
        if ($owned) {
            $this->delete_owned_variants_of($file, $format);
            if (\file_exists($this->replace_extension($file, $format))) return false;
        }
        unset($state['variants'][$format], $state['variant_profile'][$format], $state['variant_pending'][$format]);
        $state['variant_skipped'][$format] = $profile;
        $state['variant_policy_note'][$format] = $reason;
        return $this->write_file_state($file, $state);
    }

    /** Local filesystems only: a crashed process automatically releases its flock. */
    /** Add one explicitly requested, uncropped WordPress size through the isolated worker. */
    public function create_responsive_size(int $id, int $width): bool
    {
        if (\class_exists(Replacement::class) && Replacement::format_changed($id)) return false;
        if (\class_exists(Existing_Resize::class) && Existing_Resize::marked($id)) return false;
        $file = (string) \get_attached_file($id);
        if (!\current_user_can('edit_post', $id) || !Responsive_Cleanup::is_width($width) ||
            !$this->is_processable_file($file) || $this->is_excluded($file) || !$this->has_free_space($file)) return false;

        return $this->with_file_lock($file, function () use ($id, $file, $width): bool {
            if ($this->restore_interrupted($id) || \get_post_meta($id, Replacement::JOURNAL, true) ||
                !empty($this->read_file_state($file)['replacement_pending'])) return false;
            $mime = $this->detect_mime($file);
            if (!\in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) return false;
            $metadata = \wp_get_attachment_metadata($id, true);
            if (!\is_array($metadata) || empty($metadata['width']) || empty($metadata['height']) || $width >= $metadata['width'] * 0.8) return false;
            $sizes = (array) ($metadata['sizes'] ?? []);
            $key = 'helios-responsive-' . $width;
            if (isset($sizes[$key]) || \get_post_meta($id, Responsive_Cleanup::key($width), true)) return false;
            $count = 0;
            foreach ($sizes as $name => $existing) {
                if (0 === \strpos((string) $name, 'helios-responsive-')) ++$count;
                if ($width === (int) ($existing['width'] ?? 0)) return false;
            }
            if ($count >= 2 || \in_array($key, (array) Settings::get_option('excluded_sizes'), true)) return false;
            // Use the verified original when Helios has modified the full size. Do not resize a lossy derivative.
            $state = $this->read_file_state($file);
            if ($this->safe_filesize($file) > 16 * 1048576 || (!empty($state['current_sha256']) &&
                $state['current_sha256'] !== \hash_file('sha256', $file))) return false;
            $source = $this->verified_backup($file) ? $this->build_backup_path($file) : $file;
            if ($source === $file && (!empty($state['backup_sha256']) || !empty($state['pruned_sha256']))) return false;
            $dimensions = \wp_getimagesize($source);
            if (!$dimensions || $dimensions[0] * $dimensions[1] > 12000000 || $this->safe_filesize($source) > 16 * 1048576) return false;
            $height = \max(1, (int) \round($width * $metadata['height'] / $metadata['width']));
            if ($width * $height > 4000000) return false;
            $parts = \pathinfo($file);
            $name = $parts['filename'] . '-' . $key . '.' . $parts['extension'];
            $target = \dirname($file) . '/' . $name;
            if (\file_exists($target) || \is_link($target)) return false;
            $temporary = self::temporary_for($file);
            if (false === $temporary) {
                return false;
            }
            try {
                $result = Worker::run(['op' => 'resize', 'source' => $source, 'target' => $temporary, 'mime' => $mime,
                    'width' => $width, 'height' => $height, 'fit' => true, 'imagick' => $this->can_use_imagick()], \min(5, self::time_limit()));
                $image = $result['ok'] ? \wp_getimagesize($temporary) : false;
                $bytes = $this->safe_filesize($temporary);
                if (!$image || (int) $image[0] !== $width || (int) $image[1] !== $height || ($image['mime'] ?? '') !== $mime || !$bytes || $bytes >= $this->safe_filesize($file)) return false;
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Only the verified staging image is made public; the source and backups remain untouched.
                if (!\chmod($temporary, \fileperms($file) & 0666) || !@\link($temporary, $target)) return false; // Atomic publication without replacing a foreign file.
                $sizes[$key] = ['file' => $name, 'width' => $width, 'height' => $height, 'mime-type' => $mime, 'filesize' => $bytes];
                $next = $metadata;
                $next['sizes'] = $sizes;
                if (!\update_post_meta($id, '_wp_attachment_metadata', $next, $metadata)) {
                    \wp_delete_file($target);
                    return false;
                }
                \update_post_meta($id, Responsive_Cleanup::key($width), [
                    'size' => $sizes[$key], 'hash' => \hash_file('sha256', $target), 'phase' => 'active',
                ]);
                \delete_post_meta($id, self::PROFILE_META_KEY);
                if ('manual' !== Settings::get_option('upload_mode')) $this->schedule_upload($id, 0);
                Page_Cache::attachment_changed($id);
                return true;
            } finally {
                \wp_delete_file($temporary);
            }
        }, false);
    }

    /** Change one recorded derivative while holding the same locks as optimization. */
    private function responsive_target(string $source, int $width): string
    {
        return \dirname($source) . '/' . \pathinfo($source, PATHINFO_FILENAME)
            . '-helios-responsive-' . $width . '.' . \pathinfo($source, PATHINFO_EXTENSION);
    }

    /** A signed preview of the same ownership-checked plan used by the deletion transaction. */
    public function responsive_cleanup_preview(int $id, int $width): array
    {
        if (!\current_user_can('manage_options') || !\current_user_can('edit_post', $id) || !Responsive_Cleanup::is_width($width)) return [];
        $source = (string) \get_attached_file($id);
        $target = $this->responsive_target($source, $width);
        $record = \get_post_meta($id, Responsive_Cleanup::key($width), true);
        $phase = $record['phase'] ?? '';
        if (! $this->is_processable_file($source) || $this->restore_interrupted($id) ||
            \get_post_meta($id, Replacement::JOURNAL, true) ||
            ! \in_array($phase, ['retired', 'deleting'], true) || ($record['size']['file'] ?? '') !== \wp_basename($target)) return [];
        $meta = (array) \wp_get_attachment_metadata($id, true);
        foreach (($meta['sizes'] ?? []) as $size) if (($size['file'] ?? '') === \wp_basename($target)) return [];
        $plan = 'deleting' === $phase ? (array) ($record['files'] ?? []) : $this->responsive_delete_plan($target, $record);
        if (empty($plan[''])) return [];
        $paths = $this->responsive_delete_paths($target);
        $root = \rtrim((string) \wp_get_upload_dir()['basedir'], DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $rows = [];
        foreach ($plan as $key => $hash) {
            $path = $paths[$key] ?? '';
            if (!$path || 0 !== \strpos($path, $root)) return [];
            if ('deleting' === $phase && !\file_exists($path) && !\is_link($path)) continue;
            if (!$this->is_processable_file($path) || $this->safe_filesize($path) > 67108864 || $hash !== \hash_file('sha256', $path)) return [];
            $rows[] = ['path' => \substr($path, \strlen($root)), 'bytes' => $this->safe_filesize($path)];
        }
        return ['files' => $rows, 'bytes' => \array_sum(\array_column($rows, 'bytes')),
            'nonce' => \wp_create_nonce(self::responsive_plan_action($id, $width, $plan))];
    }

    private function responsive_delete_paths(string $target): array
    {
        return ['' => $target, '.helios.webp' => $target . '.helios.webp', '.helios.avif' => $target . '.helios.avif',
            'backup' => $this->build_backup_path($target), 'state' => self::state_path($target)];
    }

    private static function responsive_plan_action(int $id, int $width, array $plan): string
    {
        return 'helios-size-plan-' . $id . '-' . $width . '-' . \hash('sha256', (string) \wp_json_encode($plan));
    }

    private function responsive_delete_plan(string $target, array $record): array
    {
        if (!$this->is_processable_file($target) || $this->safe_filesize($target) > 67108864) return [];
        $current = \hash_file('sha256', $target);
        $state = $this->read_file_state($target);
        if (!$current || !empty($state['restore_pending']) || !empty($state['replacement_pending'])) return [];
        if ($current !== ($record['hash'] ?? '') && ($current !== ($state['current_sha256'] ?? '') ||
            ($record['hash'] ?? '') !== ($state['backup_sha256'] ?? '') || !$this->verified_backup($target))) return [];
        $plan = ['' => $current];
        foreach ($this->responsive_delete_paths($target) as $key => $path) {
            if ('' === $key || (!\file_exists($path) && !\is_link($path))) continue;
            if ($this->safe_filesize($path) > 67108864) return [];
            if ('backup' === $key) {
                if (($state['backup_sha256'] ?? '') !== $record['hash'] || !$this->verified_backup($target)) return [];
            } elseif ('state' === $key) {
                if (!$state || ($state['current_sha256'] ?? '') !== $current || !$this->is_processable_file($path)) return [];
            } elseif (!$this->owned_variant($target, \substr($key, 8))) return [];
            $hash = \hash_file('sha256', $path);
            if (!$hash) return [];
            $plan[$key] = $hash;
        }
        return $plan;
    }

    public function manage_responsive_size(int $id, int $width, string $action, bool $confirmed, ?string $review = null): string
    {
        if (\class_exists(Replacement::class) && Replacement::format_changed($id)) return 'blocked';
        if (\class_exists(Existing_Resize::class) && Existing_Resize::marked($id)) return 'blocked';
        if (!\current_user_can('manage_options') || !\current_user_can('edit_post', $id) || !Responsive_Cleanup::is_width($width)) return 'blocked';
        $source = (string) \get_attached_file($id);
        $target = $this->responsive_target($source, $width);
        $name = \wp_basename($target);
        return $this->with_file_lock($source, function () use ($id, $width, $action, $confirmed, $target, $name, $review): string {
            if ($this->restore_interrupted($id) || \get_post_meta($id, Replacement::JOURNAL, true) ||
                !empty($this->read_file_state((string) \get_attached_file($id))['replacement_pending'])) return 'blocked';
            $key = Responsive_Cleanup::key($width);
            $record = \get_post_meta($id, $key, true);
            $metadata = \wp_get_attachment_metadata($id, true);
            if (!\is_array($record) || !\is_array($metadata) || ($record['size']['file'] ?? '') !== $name || ($record['size']['width'] ?? 0) !== $width) return 'blocked';
            $sizeKey = 'helios-responsive-' . $width;
            $phase = $record['phase'] ?? '';
            $linked = $metadata['sizes'][$sizeKey] ?? null;
            foreach ((array) ($metadata['sizes'] ?? []) as $otherKey => $size) {
                if ($otherKey !== $sizeKey && ($size['file'] ?? '') === $name) return 'referenced';
            }
            if ($action === 'delete' && $phase === 'deleting' && !$linked && $confirmed) {
                if (null !== $review && !\wp_verify_nonce($review, self::responsive_plan_action($id, $width, (array) ($record['files'] ?? [])))) return 'stale_plan';
                return $this->finish_responsive_delete($id, $key, $target, $record);
            }
            return $this->with_file_lock($target, function () use ($id, $key, $width, $action, $confirmed, $target, $name, $record, $phase, $linked, $metadata, $sizeKey, $review): string {
                $current = \hash_file('sha256', $target);
                $state = $this->read_file_state($target);
                $verified = $current && ($current === ($record['hash'] ?? '') ||
                    ($current === ($state['current_sha256'] ?? '') && ($record['hash'] ?? '') === ($state['backup_sha256'] ?? '') && $this->verified_backup($target)));
                if (!$verified || !empty($state['restore_pending']) || !empty($state['replacement_pending'])) return 'blocked';

                if ($action === 'retire' && \in_array($phase, ['active', 'retiring'], true)) {
                    if ($linked && ($linked['file'] ?? '') !== $name) return 'blocked';
                    $record['phase'] = 'retiring';
                    $record['size'] = $linked ?: $record['size'];
                    if (!Responsive_Cleanup::save($id, $key, $record)) return 'blocked';
                    if ($linked) {
                        $next = $metadata;
                        unset($next['sizes'][$sizeKey]);
                        if (!\update_post_meta($id, '_wp_attachment_metadata', $next, $metadata)) return 'blocked';
                    }
                    $record['phase'] = 'retired';
                    $record['retired_at'] = \time();
                    $record['pages'] = Responsive_Cleanup::pages($id);
                    if (!Responsive_Cleanup::save($id, $key, $record)) return 'blocked';
                    $this->responsive_metadata_changed($id, $target);
                    return 'retired';
                }
                if ($action === 'restore' && $phase === 'retired' && (!$linked || ($linked['file'] ?? '') === $name)) {
                    if (!$linked) {
                        $next = $metadata;
                        $next['sizes'][$sizeKey] = $record['size'];
                        if (!\update_post_meta($id, '_wp_attachment_metadata', $next, $metadata)) return 'blocked';
                    }
                    $record['phase'] = 'active';
                    unset($record['retired_at']);
                    $this->responsive_metadata_changed($id, $target);
                    return Responsive_Cleanup::save($id, $key, $record) ? 'restored' : 'blocked';
                }
                if ($action !== 'delete' || $phase !== 'retired' || $linked || !$confirmed) return 'blocked';
                if (!Responsive_Cleanup::confirmed_unused($name, $id, (int) $record['retired_at'], $record['pages'] ?? [])) return 'referenced';
                $plan = $this->responsive_delete_plan($target, $record);
                if (!$plan) return 'blocked';
                if (null !== $review && !\wp_verify_nonce($review, self::responsive_plan_action($id, $width, $plan))) return 'stale_plan';
                $record['phase'] = 'deleting';
                $record['files'] = $plan;
                if (!Responsive_Cleanup::save($id, $key, $record)) return 'blocked';
                return $this->finish_responsive_delete($id, $key, $target, $record, false);
            }, 'blocked');
        }, 'blocked');
    }

    private function finish_responsive_delete(int $id, string $key, string $target, array $record, bool $recheck = true): string
    {
        $plan = $record['files'] ?? [];
        if (empty($plan[''])) return 'blocked';
        $name = \wp_basename($target);
        if ($recheck && !Responsive_Cleanup::confirmed_unused($name, $id, (int) $record['retired_at'], $record['pages'] ?? [])) return 'referenced';
        $paths = $this->responsive_delete_paths($target);
        // Preflight every file before removing even one. Retries accept files already removed by the saved plan.
        foreach ($plan as $suffix => $hash) {
            if (!isset($paths[$suffix]) || !\is_string($hash) || \strlen($hash) !== 64) return 'blocked';
            $path = $paths[$suffix];
            if (!\file_exists($path) && !\is_link($path)) continue;
            if (!$this->is_processable_file($path) || $hash !== \hash_file('sha256', $path)) return 'blocked';
        }
        foreach (\array_reverse($plan, true) as $suffix => $hash) {
            $path = $paths[$suffix];
            if (!\file_exists($path) && !\is_link($path)) continue;
            if (!$this->is_processable_file($path) || $hash !== \hash_file('sha256', $path) || !\wp_delete_file_from_directory($path, \dirname($target))) return 'blocked';
        }
        \delete_post_meta($id, $key);
        $this->responsive_metadata_changed($id, $target);
        return 'deleted';
    }

    private function responsive_metadata_changed(int $id, string $target): void
    {
        \delete_post_meta($id, self::PROFILE_META_KEY);
        foreach (['', '.helios.webp', '.helios.avif'] as $suffix) Page_Cache::file_changed($target . $suffix);
        Page_Cache::attachment_changed($id);
    }

    private function with_file_lock(string $file, callable $work, $fallback)
    {
        if (! $this->is_processable_file($file) || is_link($file . '.helios-lock')) {
            return $fallback;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local-filesystem-only safety operation; requires native atomic rename, exclusive creation or flock-compatible resource, not remote WP_Filesystem transports.
        $handle = @fopen($file . '.helios-lock', 'c');
        if (false === $handle) {
            return $fallback;
        }
        try {
            if (! flock($handle, LOCK_EX | LOCK_NB)) {
                return $fallback;
            }
            return $work();
        } finally {
            flock($handle, LOCK_UN);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local-filesystem-only safety operation; requires native atomic rename, exclusive creation or flock-compatible resource, not remote WP_Filesystem transports.
            fclose($handle);
        }
    }

    private function read_file_state(string $file, bool $initialize = true): array
    {
        $path = self::existing_record(self::record_paths($file, false, $initialize));
        if (! $this->is_processable_file($path) || filesize($path) > 16384) {
            return [];
        }
        $state = json_decode((string) file_get_contents($path), true);
        return is_array($state) && 1 === ($state['schema'] ?? null) ? $state : [];
    }

    private function write_file_state(string $file, array $state): bool
    {
        $path = $this->is_processable_file($file) ? self::migrate_record($file, false) : '';
        if ('' === $path || is_link($path) || (file_exists($path) && [] === $this->read_file_state($file))) {
            return false;
        }
        $state['schema'] = 1;
        $temporary = self::temporary_for($path);
        if (false === $temporary) {
            return false;
        }
        try {
            $json = json_encode($state);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Local-filesystem-only safety operation; requires native atomic rename, exclusive creation or flock-compatible resource, not remote WP_Filesystem transports.
            return false !== $json && strlen($json) === file_put_contents($temporary, $json) && rename($temporary, $path);
        } finally {
            if (is_file($temporary)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Local-filesystem-only safety operation; requires native atomic rename, exclusive creation or flock-compatible resource, not remote WP_Filesystem transports.
                unlink($temporary);
            }
        }
    }

    private function verified_backup(string $file): bool
    {
        $backup = $this->build_backup_path($file);
        $state = $this->read_file_state($file);
        return $this->is_processable_file($backup) && ! empty($state['backup_sha256']) && hash_equals((string) $state['backup_sha256'], hash_file('sha256', $backup));
    }

    private function owned_variant(string $file, string $format, bool $includePending = false): bool
    {
        $target = $this->replace_extension($file, $format);
        $state = $this->read_file_state($file);
        if (! empty($state['replacement_pending']) || (! $includePending && ! empty($state['restore_pending'])) || ! $this->is_processable_file($target)) {
            return false;
        }
        $hash = (string) \hash_file('sha256', $target);
        foreach (['variants', 'variant_pending'] as $record) {
            if (! empty($state[$record][$format]) && \hash_equals((string) $state[$record][$format], $hash)) {
                return true;
            }
        }

        return false;
    }

    private function ensure_original_backup(string $file): ?string
    {
        if (! Settings::is_enabled('keep_original') || ! $this->is_processable_file($file)) {
            return null;
        }

        $backup = $this->build_backup_path($file);
        if (\file_exists($backup) && ! $this->verified_backup($file)) {
            // Interrupted before ownership was recorded: an identical copy is provably the original.
            if ([] !== $this->read_file_state($file) || ! $this->is_processable_file($backup) || \hash_file('sha256', $backup) !== \hash_file('sha256', $file)) {
                return null; // Unowned or different: requires explicit recovery, never automatic adoption.
            }
        }
        $backup = self::migrate_record($file, true);
        if ('' === $backup || (!\file_exists($backup) && !$this->copy_backup($file, $backup))) {
            return null;
        }
        if (! $this->verified_backup($file)) {
            $hash = \hash_file('sha256', $file);
            if (! $this->write_file_state($file, \array_merge($this->read_file_state($file), ['backup_sha256' => $hash, 'current_sha256' => $hash]) + ['variants' => []])) {
                return null;
            }
        }
        if (! $this->is_processable_file($backup) || $this->detect_mime($backup) !== $this->detect_mime($file)) {
            return null;
        }

        return \file_exists($backup) ? $backup : null;
    }

    /** Complete and verified under a temporary name first, so a crash never leaves a partial backup. */
    private function copy_backup(string $file, string $backup, bool $replace = false): bool
    {
        if ('' === $backup) return false;
        $temporary = self::temporary_for($backup);
        if (false === $temporary) {
            return false;
        }
        try {
            if (! \copy($file, $temporary) || \hash_file('sha256', $temporary) !== \hash_file('sha256', $file)) {
                return false;
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Keep the verified original private when publishing it.
            if (!\chmod($temporary, 0600)) {
                return false;
            }
            \clearstatcache(true, $backup);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic local rename; the per-file lock excludes other writers.
            return ($replace || ! \file_exists($backup)) && ! \is_link($backup) && \rename($temporary, $backup);
        } finally {
            if (\is_file($temporary)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Helios temporary file.
                \unlink($temporary);
            }
        }
    }

    /** Leave room for the site itself; a full disk must never be caused by an optimizer. */
    private function has_free_space(string $file): bool
    {
        $free = \function_exists('disk_free_space') ? @\disk_free_space(\dirname($file)) : false;

        return ! \is_numeric($free) || $free > 64 * 1048576 + $this->safe_filesize($file) * 4;
    }

    /** Temporary files left by a killed process. Recent ones may belong to a running worker. */
    private function remove_stale_temporaries(string $directory): void
    {
        foreach (\glob($directory . '/.helios-tmp-*') ?: [] as $path) {
            if ($this->is_processable_file($path) && (int) @\filemtime($path) < \time() - 3600) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Helios temporary file older than any request.
                @\unlink($path);
            }
        }
    }

    public static function state_path(string $file): string
    {
        return self::existing_record(self::record_paths($file, false));
    }

    public static function backup_path(string $file): string
    {
        return self::existing_record(self::record_paths($file, true));
    }

    /**
     * The first path is writable. Remaining paths are recognized only for reading
     * pre-upgrade records and moving them into private storage under the image lock.
     *
     * @return string[]
     */
    public static function record_paths(string $file, bool $backup, bool $initialize = true): array
    {
        $stems = self::record_stems($file, !$backup, $initialize);
        if (!$stems) {
            return [];
        }
        [$private, $oldPrivate, $adjacent] = $stems;
        if (!$backup) {
            return [$private . '.helios-state.json', $oldPrivate . '.helios-state.json', $file . '.helios-state.json'];
        }
        $suffix = '-helios-original.' . \pathinfo($file, PATHINFO_EXTENSION);
        return [$private . $suffix, $oldPrivate . $suffix, $adjacent . $suffix];
    }

    /** @return string[] */
    private static function record_stems(string $file, bool $state = false, bool $initialize = true): array
    {
        $uploads = \wp_get_upload_dir();
        $root = \rtrim((string) ($uploads['basedir'] ?? ''), '/');
        if ('' === $root || 0 !== \strpos($file, $root . '/') || \is_link($root . '/helios-work')) {
            return [];
        }
        // Persist independently of WordPress salts, which may be rotated.
        $option = 'helios_images_record_key';
        $key = \get_option($option, '');
        if ($initialize && '' === $key) {
            global $wpdb;
            // WordPress add_option() uses an upsert. Only the first request may set this key.
            $candidate = \bin2hex(\random_bytes(32));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomically initialize the non-autoloaded option without overwriting a concurrent winner.
            $wpdb->query($wpdb->prepare('INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, $option, $candidate, 'no'));
            \wp_cache_delete('notoptions', 'options');
            \wp_cache_delete($option, 'options');
            $key = \get_option($option, '');
        }
        if (!\is_string($key) || 1 !== \preg_match('/\A[0-9a-f]{64}\z/', $key)) {
            return [];
        }
        $relative = \substr($file, \strlen($root) + 1);
        $work = $root . '/helios-work/';
        return [
            // Separate state and backup names even when both describe the same image.
            $work . \hash_hmac('sha256', $state ? "state\0" . $relative : $relative, $key),
            $work . \hash('sha256', $relative),
            \dirname($file) . '/' . \pathinfo($file, PATHINFO_FILENAME),
        ];
    }

    private static function existing_record(array $paths): string
    {
        foreach ($paths as $path) {
            if (\is_link($path) || \file_exists($path)) {
                return $path;
            }
        }
        return $paths[0] ?? '';
    }

    /**
     * Relocate legacy bytes without replacing a different record. If PHP stops
     * after linking, the next locked operation verifies and retires the duplicate.
     */
    public static function migrate_record(string $file, bool $backup): string
    {
        $paths = self::record_paths($file, $backup);
        $target = \array_shift($paths);
        $imageDirectory = \dirname($file);
        if (!$target || \realpath($imageDirectory) !== $imageDirectory || \is_link($file)
            || \dirname($target) !== self::work_directory($file) || \is_link($target)
            || (\file_exists($target) && !\is_file($target))) {
            return '';
        }
        foreach ($paths as $legacy) {
            if (\is_link($legacy)) {
                return '';
            }
            if (!\file_exists($legacy)) {
                continue;
            }
            if (!\is_file($legacy) || !\is_readable($legacy)) {
                return '';
            }
            if (\file_exists($target)) {
                $hash = \hash_file('sha256', $legacy);
                if (false === $hash || $hash !== \hash_file('sha256', $target)) {
                    return '';
                }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_link -- A same-filesystem, no-clobber move keeps both copies recoverable until the old name is retired.
            } elseif (!@\link($legacy, $target)) {
                return '';
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Retire only the legacy path whose bytes were confirmed at the new private path.
            if (!@\unlink($legacy)) {
                return '';
            }
            \clearstatcache(true, $legacy);
        }
        return $target;
    }

    private function build_backup_path(string $file): string
    {
        return self::backup_path($file);
    }

    private function replace_extension(string $file, string $extension): string
    {
        return $file . '.helios.' . $extension;
    }

    /**
     * @param array<string, mixed> $metadata
     * @param array<string, mixed> $summary
     */
    private function store_report(int $attachmentId, string $file, array $metadata, array $summary, bool $notify = true): void
    {
        $totals = ['source' => 0, 'optimized' => 0, 'delivered' => 0];
        $variants = [];
        $hasVariant = ['webp' => 0, 'avif' => 0];
        $files = 0;
        $backupBytes = 0;
        foreach ($this->attachment_files($file, $metadata) as $target) {
            $bytes = $this->safe_filesize($target);
            if (0 === $bytes) {
                continue;
            }
            $files++;
            $entry = ['b' => $bytes];
            $best = $bytes;
            foreach (['webp', 'avif'] as $format) {
                if ($this->owned_variant($target, $format)) {
                    $entry[$format] = $this->safe_filesize($this->replace_extension($target, $format));
                    $best = \min($best, $entry[$format]);
                    $hasVariant[$format]++;
                }
            }
            if (\count($entry) > 1) {
                $variants[\wp_basename($target)] = $entry;
            }
            $backed = $this->verified_backup($target);
            $source = $backed ? $this->safe_filesize($this->build_backup_path($target)) : $bytes;
            $backupBytes += $backed ? $source : 0;
            $totals['source'] += $source;
            $totals['optimized'] += $bytes;
            $totals['delivered'] += $best;
        }
        if (\class_exists(Replacement::class)) $backupBytes += Replacement::archive_bytes($attachmentId);
        $saved = \max(0, $totals['source'] - $totals['optimized']);
        $percent = static function (int $now) use ($totals): float {
            return $totals['source'] > 0 ? \round((1 - $now / $totals['source']) * 100, 1) : 0.0;
        };
        $report = [
            'optimized_at'      => \current_time('mysql'),
            'engine'            => self::get_capabilities()['engine'],
            'file'              => \wp_basename($file),
            'encoding'          => Settings::encoding($attachmentId),
            'format_policy'     => Settings::is_enabled('efficient_formats') ? 'efficient' : 'standard',
            'sizes'             => $files,
            'skipped'           => (int) $summary['skipped'] + (int) $summary['failed'],
            'source_bytes'      => $totals['source'],
            'optimized_bytes'   => $totals['optimized'],
            'delivered_bytes'   => $totals['delivered'],
            'saved_bytes'       => $saved,
            'saved_percent'     => \max(0.0, $percent($totals['optimized'])),
            'delivered_percent' => \max(0.0, $percent($totals['delivered'])),
            'webp'              => $hasVariant['webp'],
            'avif'              => $hasVariant['avif'],
        ];

        \update_post_meta($attachmentId, self::OPTIMIZED_AT_META_KEY, $report['optimized_at']);
        \update_post_meta($attachmentId, self::REPORT_META_KEY, $report);
        \update_post_meta($attachmentId, self::VARIANTS_META_KEY, $variants);
        \update_post_meta($attachmentId, self::BACKUP_BYTES_META_KEY, $backupBytes);
        \update_post_meta($attachmentId, self::SOURCE_BYTES_META_KEY, $totals['source']);
        \update_post_meta($attachmentId, self::SAVED_BYTES_META_KEY, $saved);
        if ($notify) \do_action('helios_images_optimized', $attachmentId, $report);
    }

    public function record_existing_resize(int $id, string $file, array $metadata, int $archive_bytes): void
    {
        $this->store_report($id,$file,$metadata,['skipped'=>0,'failed'=>0],false);
        \update_post_meta($id,self::BACKUP_BYTES_META_KEY,(int) \get_post_meta($id,self::BACKUP_BYTES_META_KEY,true)+$archive_bytes);
        \update_post_meta($id,self::PROFILE_META_KEY,Settings::profile_marker($id));
        \delete_post_meta($id,self::ERROR_META_KEY);
        \delete_post_meta($id,self::BUDGET_META_KEY);
    }

    /**
     * @return array<string, mixed>
     */
    private function load_attachment_report(int $attachmentId): array
    {
        if (! empty($this->read_file_state((string) \get_attached_file($attachmentId))['restore_pending'])) {
            return [];
        }
        $report = \get_post_meta($attachmentId, self::REPORT_META_KEY, true);

        return \is_array($report) ? $report : [];
    }

    public static function reason_label(string $reason): string
    {
        $labels = [
            'budget'          => __('The processing checkpoint could not be saved. No encoder was started. Ask your administrator to check database writes.', 'eidothea-image-optimizer'),
            'time_limit'      => __('The image exceeded its processing time limit. Replace it with a smaller file using Replace image; its attachment ID and URLs are kept.', 'eidothea-image-optimizer'),
            'worker_unavailable' => __('Safe image processing is unavailable. Open Server checks and ask your host to enable the isolated PHP worker and its watchdog.', 'eidothea-image-optimizer'),
            'replace_pending' => __('An image replacement was interrupted. Open Replace image to recover it before optimizing.', 'eidothea-image-optimizer'),
            'too_large'       => __('The image is larger than 50 megapixels or 64 MB.', 'eidothea-image-optimizer'),
            'memory'          => __('The server does not have enough PHP memory for this image.', 'eidothea-image-optimizer'),
            'cmyk'            => __('CMYK images are left untouched to protect their colours.', 'eidothea-image-optimizer'),
            'animated'        => __('Animated images are left untouched.', 'eidothea-image-optimizer'),
            'animation_codec' => __('The server needs an Imagick build with animated WebP support. Eidothea kept the animation as uploaded.', 'eidothea-image-optimizer'),
            'animation_limits' => __('This animation exceeds the safe limits or uses an unsupported frame layout. Eidothea kept the original.', 'eidothea-image-optimizer'),
            'animation_unsupported' => __('Eidothea kept the original because it could not verify an equivalent WebP animation.', 'eidothea-image-optimizer'),
            'animation_no_gain' => __('Eidothea kept the animation as uploaded because the verified WebP would not save space.', 'eidothea-image-optimizer'),
            'profile'         => __('The image has a wide-gamut colour profile. Imagick is required to keep its colours.', 'eidothea-image-optimizer'),
            'variant_budget' => __('AVIF skipped because WebP is already small and little processing time remains.', 'eidothea-image-optimizer'),
            'variant_webp_smaller' => __('AVIF skipped because WebP is as small or smaller.', 'eidothea-image-optimizer'),
            'variant_small_gain' => __('AVIF skipped because the extra encoding time saved less than 5% over WebP.', 'eidothea-image-optimizer'),
            'original_unavailable' => __('The verified original is unavailable. The existing files were kept.', 'eidothea-image-optimizer'),
            'profile_variant' => __('This format cannot preserve the image colour profile with the installed Imagick codecs. The original and supported formats are kept.', 'eidothea-image-optimizer'),
            'changed'         => __('The file changed outside Eidothea. Optimize this image individually to accept the new file.', 'eidothea-image-optimizer'),
            'backup'          => __('A verified backup could not be created or confirmed.', 'eidothea-image-optimizer'),
            'backup_unknown'  => __('An older backup has no Eidothea record, so Eidothea cannot tell which file is the original. That file was left as it is.', 'eidothea-image-optimizer'),
            'choice_changed'  => __('The files changed since they were shown. Reload the page and compare them again.', 'eidothea-image-optimizer'),
            'choice_shape'    => __('The older file has other dimensions or another type, so it cannot replace the image.', 'eidothea-image-optimizer'),
            'restore_pending' => __('A restore was interrupted. Retry the restore first.', 'eidothea-image-optimizer'),
            'busy'            => __('Another process is working on this image.', 'eidothea-image-optimizer'),
            'missing'         => __('The image file is missing, read-only or not supported.', 'eidothea-image-optimizer'),
            'missing_size'    => __('A thumbnail file is missing. Regenerate thumbnails and try again.', 'eidothea-image-optimizer'),
            'invalid'         => __('The file is not a valid image of its declared type.', 'eidothea-image-optimizer'),
            'variant'         => __('A WebP or AVIF copy could not be created.', 'eidothea-image-optimizer'),
            'encoder'         => __('The server image library could not encode this file.', 'eidothea-image-optimizer'),
            'excluded'        => __('The image is in an excluded folder.', 'eidothea-image-optimizer'),
            'disk'            => __('The disk is almost full. Free some space and try again.', 'eidothea-image-optimizer'),
            'crashed'         => __('The server interrupted image processing. Automatic retries are stopped. Use Replace image to provide a smaller file without changing site links.', 'eidothea-image-optimizer'),
            'denied'          => __('You are not allowed to edit this image.', 'eidothea-image-optimizer'),
        ];

        return $labels[$reason] ?? '';
    }

    public function get_media_metric_markup(int $attachmentId, bool $compact = false, bool $choosing = false): string
    {
        if (! \in_array((string) \get_post_mime_type($attachmentId), self::MIME_TYPES, true)) {
            return '<span aria-hidden="true">&mdash;</span>';
        }
        if ($this->restore_interrupted($attachmentId)) {
            return '<div class="helios-media-metric">' . \esc_html__('Restore interrupted. Retry restore to complete recovery.', 'eidothea-image-optimizer') . '</div>';
        }
        $report = $this->load_attachment_report($attachmentId);
        $problem = self::reason_label((string) \get_post_meta($attachmentId, self::ERROR_META_KEY, true));
        $note = '' !== $problem && ! $choosing ? '<p class="helios-media-note">' . \esc_html($problem) . '</p>' : '';
        $class = 'helios-media-metric' . ($compact ? ' helios-media-metric--panel' : '');

        if ([] === $report) {
            // The panel names the state itself.
            $title = $compact ? '' : '<strong class="helios-media-metric__state">' . ('' === $problem ? \esc_html__('Not optimized yet', 'eidothea-image-optimizer') : \esc_html__('Left unchanged', 'eidothea-image-optimizer')) . '</strong>';

            return '' === $title . $note ? '' : '<div class="' . $class . '">' . $title . $note . '</div>';
        }

        $source = (int) ($report['source_bytes'] ?? 0);
        $files = (int) ($report['optimized_bytes'] ?? 0);
        $filesPercent = (float) ($report['saved_percent'] ?? 0);
        // Without delivery visitors never receive the copies, so only the files themselves count.
        $delivers = 'none' !== Settings::delivery_mode();
        $percent = $delivers ? (float) ($report['delivered_percent'] ?? $filesPercent) : $filesPercent;
        $bytes = $delivers ? (int) ($report['delivered_bytes'] ?? \round($source * (1 - $percent / 100))) : $files;
        $change = static function (int $from, int $to): string {
            return \esc_html((string) \size_format($from, 1)) . ' <span aria-hidden="true">&rarr;</span><span class="screen-reader-text">' . \esc_html__('to', 'eidothea-image-optimizer') . '</span> ' . \esc_html((string) \size_format($to, 1));
        };
        $count = (int) ($report['sizes'] ?? 0);
        /* translators: %d: number of image files. */
        $facts = [sprintf(_n('%d file', '%d files', $count, 'eidothea-image-optimizer'), $count)];
        // Recorded sizes, so a long list does not read every file.
        $variants = \get_post_meta($attachmentId, self::VARIANTS_META_KEY, true);
        $estimate = Download_Stats::calculate($report, $variants, 'picture' === Settings::delivery_mode() && Settings::is_enabled('efficient_formats'));
        if ($delivers && $estimate) {
            $webp = Settings::is_enabled('enable_webp');
            $avif = Settings::is_enabled('enable_avif');
            $selected = $avif ? ($webp ? 'avif_webp' : 'avif') : ($webp ? 'webp' : 'original');
            $bytes = $estimate[$selected];
            $percent = $source > 0 ? \round((1 - $bytes / $source) * 100, 1) : 0;
        }
        $full = \is_array($variants) ? ($variants[\wp_basename((string) \get_attached_file($attachmentId))] ?? []) : [];
        foreach (['webp' => 'WebP', 'avif' => 'AVIF'] as $format => $label) {
            if (! empty($full[$format])) {
                $facts[] = $label . ' ' . \size_format((int) $full[$format], 1);
            } elseif (! empty($report[$format])) {
                $facts[] = $label;
            }
        }
        $html = sprintf(
            '<p class="helios-media-metric__result"><strong>%1$s</strong> <span>%2$s</span></p><div class="helios-media-metric__bar" aria-hidden="true"><span style="width:%3$s%%"></span></div>',
            \esc_html(($percent > 0 ? '−' : '') . \number_format_i18n($percent, 1) . '%'),
            $delivers ? \esc_html__('smaller for modern browsers', 'eidothea-image-optimizer') : \esc_html__('smaller files', 'eidothea-image-optimizer'),
            \esc_attr((string) \max(0, \min(100, $percent)))
        );
        if (! $compact) {
            $html .= '<p class="helios-media-metric__facts">' . $change($source, $bytes) . '<br />' . \esc_html(\implode(' · ', $facts)) . '</p>';
        } else {
            $rows = $delivers ? [[__('Visitors download', 'eidothea-image-optimizer'), $source, $bytes]] : [];
            $rows[] = [__('JPEG, PNG or WebP files', 'eidothea-image-optimizer'), $source, $files];
            /* translators: %d: number of image files. */
            $heading = \esc_html(sprintf(_n('All sizes (%d file)', 'All sizes (%d files)', $count, 'eidothea-image-optimizer'), $count));
            // While the owner has to decide, the figures step back.
            $html .= $this->render_format_sizes($attachmentId) . ($choosing ? '<details class="helios-media-metric__more"><summary>' . $heading . '</summary><dl>' : '<p class="helios-media-metric__heading">' . $heading . '</p><dl>');
            foreach ($rows as [$label, $from, $to]) {
                $html .= '<div><dt>' . \esc_html($label) . '</dt><dd>' . $change($from, $to) . '</dd></div>';
            }
            $html .= '</dl>' . ($choosing ? '</details>' : '');
        }

        return '<div class="' . $class . '">' . $html . $note . Queue_Policy::render_result($attachmentId) . '</div>';
    }

    /**
     * The full-size image in every format, against the file that was uploaded.
     *
     * @return array<int, array{label: string, bytes: int, note: string}>
     */
    public function get_format_sizes(int $attachmentId): array
    {
        $file = (string) \get_attached_file($attachmentId);
        $name = ['image/jpeg' => 'JPEG', 'image/png' => 'PNG', 'image/webp' => 'WebP', 'image/gif' => 'GIF'][(string) \get_post_mime_type($attachmentId)] ?? '';
        if ('' === $name || ! $this->is_processable_file($file)) {
            return [];
        }
        $now = $this->safe_filesize($file);
        $backed = $this->verified_backup($file);
        /* translators: %s: image format. */
        $rows = [['label' => sprintf(__('Original %s', 'eidothea-image-optimizer'), $name), 'bytes' => $backed ? $this->safe_filesize($this->build_backup_path($file)) : $now, 'note' => '']];
        if ($backed) {
            /* translators: %s: image format. */
            $rows[] = ['label' => sprintf(__('%s now', 'eidothea-image-optimizer'), $name), 'bytes' => $now, 'note' => ''];
        }
        $state = $this->read_file_state($file);
        $capabilities = self::get_capabilities();
        $undecided = Settings::is_enabled('keep_original') && $this->is_undecided($file);
        foreach (['webp' => 'WebP', 'avif' => 'AVIF'] as $format => $label) {
            if ($label === $name) {
                continue;
            }
            $row = ['label' => $label, 'bytes' => 0, 'note' => ''];
            if ($this->owned_variant($file, $format)) {
                $row['bytes'] = $this->safe_filesize($this->replace_extension($file, $format));
                $row['note'] = Settings::is_enabled('enable_' . $format) ? '' : __('Not used: turned off', 'eidothea-image-optimizer');
            } elseif (empty($capabilities[$format])) {
                $row['note'] = __('Not supported by this server', 'eidothea-image-optimizer');
            } elseif (! Settings::is_enabled('enable_' . $format)) {
                $row['note'] = __('Turned off', 'eidothea-image-optimizer');
            } elseif (! empty($state['variant_unsupported'][$format])) {
                $row['note'] = self::reason_label((string) $state['variant_unsupported'][$format]);
            } elseif (! empty($state['variant_skipped'][$format])) {
                $row['note'] = self::reason_label((string) ($state['variant_policy_note'][$format] ?? '')) ?: __('Not kept: it was not smaller', 'eidothea-image-optimizer');
            } else {
                $row['note'] = $undecided ? __('Created after you choose', 'eidothea-image-optimizer') : __('Not created yet', 'eidothea-image-optimizer');
            }
            $rows[] = $row;
        }

        return $rows;
    }

    private function render_format_sizes(int $attachmentId): string
    {
        $rows = $this->get_format_sizes($attachmentId);
        if ([] === $rows) {
            return '';
        }
        $original = $rows[0]['bytes'];
        $html = '';
        foreach ($rows as $index => $row) {
            $share = $original > 0 ? $row['bytes'] / $original * 100 : 0;
            $change = 100 - $share;
            $size = '';
            if ($row['bytes'] > 0) {
                $size = '<strong>' . \esc_html((string) \size_format($row['bytes'], 1)) . '</strong>';
                if ($index > 0) {
                    $size .= ' <span>' . \esc_html(($change >= 0.05 ? '−' : ($change <= -0.05 ? '+' : '')) . \number_format_i18n(\abs($change), 1) . '%') . '</span>';
                }
            }
            $html .= sprintf(
                '<tr><th scope="row">%1$s</th><td>%2$s%3$s%4$s</td></tr>',
                \esc_html($row['label']),
                '' !== $size ? '<span class="helios-formats__bar" aria-hidden="true"><span style="width:' . \esc_attr((string) \round(\min(100, $share), 1)) . '%"></span></span>' : '',
                $size,
                '' !== $row['note'] ? ' <em>' . \esc_html($row['note']) . '</em>' : ''
            );
        }

        return '<table class="helios-formats"><caption>' . \esc_html__('Full-size image', 'eidothea-image-optimizer') . '</caption><tbody>' . $html . '</tbody></table>';
    }

    /** Bounded snapshot of the attachment's registered local paths and adjacent Eidothea copies. */
    public function library_inventory(int $id): array
    {
        $main = (string) \get_attached_file($id);
        $metadata = (array) \wp_get_attachment_metadata($id, true);
        $files = [];
        $formats = [];
        $skipped = [];
        $cleanup = false;
        $digest = '';
        $remaining = 32 * 1048576;
        $incomplete = false;
        $blocked = ! $this->is_processable_file($main) || $this->restore_interrupted($id)
            || (bool) \get_post_meta($id, Replacement::JOURNAL, true);
        if (! $this->is_processable_file($main)) {
            return ['files' => [], 'formats' => [], 'skipped_formats' => [], 'cleanup' => false, 'digest' => '', 'path_key' => '', 'main_bytes' => 0, 'blocked' => true, 'incomplete' => true];
        }

        $paths = $this->attachment_files($main, $metadata);
        $original = $this->local_sibling($main, $metadata['original_image'] ?? null);
        if ($original) $paths[] = $original;
        foreach (Responsive_Cleanup::WIDTHS as $width) {
            $record = \get_post_meta($id, Responsive_Cleanup::key($width), true);
            $retired = $record && !empty($record['hash']) ? $this->local_sibling($main, $record['size']['file'] ?? null) : '';
            if ($retired && $retired === $this->responsive_target($main, $width)) {
                $paths[] = $retired;
                $cleanup = $cleanup || !$blocked;
            }
        }
        $paths = \array_values(\array_unique($paths));
        $incomplete = \count($paths) > 24;

        $push = function (string $path, string $kind, ?string $expected = null) use (&$files, &$remaining, &$incomplete): string {
            if (!\file_exists($path) && !\is_link($path)) {
                if (null === $expected) $incomplete = true;
                return '';
            }
            $safe = $this->is_processable_file($path);
            $key = \hash('sha256', $safe ? (string) \realpath($path) : $path);
            $bytes = $safe ? $this->safe_filesize($path) : 0;
            $digest = '';
            if (null !== $expected && $safe && $bytes > 0) {
                if ($bytes <= $remaining) {
                    $remaining -= $bytes;
                    $digest = (string) \hash_file('sha256', $path);
                    if ($expected !== '' && !\hash_equals($expected, $digest)) $safe = false;
                } else {
                    $safe = '' === $expected;
                    $incomplete = true;
                }
            }
            $files[$key] = [
                'path_key' => $key, 'kind' => Library_Index::KINDS[$safe ? $kind : 'unknown'], 'bytes' => $bytes,
            ];
            return $safe ? $digest : '';
        };

        foreach (\array_slice($paths, 0, 24) as $path) {
            $isMain = $path === $main;
            $hash = $push($path, $isMain || $path === $original ? 'public' : 'thumbnail', $isMain ? '' : null);
            if ($isMain && !$blocked) $digest = $hash;
            $state = $this->read_file_state($path);
            foreach (['webp', 'avif'] as $kind) {
                if ($isMain && (!empty($state['variant_skipped'][$kind]) || !empty($state['variant_unsupported'][$kind]))) $skipped[] = $kind;
                $sidecar = $this->replace_extension($path, $kind);
                $expected = (string) ($state['variants'][$kind] ?? '');
                if (!\file_exists($sidecar) && !\is_link($sidecar)) {
                    if ($expected) $incomplete = true;
                    continue;
                }
                $owned = $push($sidecar, '' === $expected ? 'unknown' : $kind, '' === $expected ? null : $expected);
                if ($isMain && $owned && !$blocked && empty($state['restore_pending']) && empty($state['replacement_pending'])) $formats[] = $kind;
            }
            $backup = $this->build_backup_path($path);
            if (\file_exists($backup) || \is_link($backup)) {
                $expected = (string) ($state['backup_sha256'] ?? '');
                $push($backup, '' === $expected ? 'unknown' : 'private', '' === $expected ? null : $expected);
            }
        }
        foreach (Replacement::library_archives($id, $incomplete) as $archive) {
            $push($archive['path'], 'private', $archive['hash']);
        }
        return ['files' => $files, 'formats' => $formats, 'skipped_formats' => $skipped, 'cleanup' => $cleanup, 'digest' => $digest, 'path_key' => \hash('sha256', (string) \realpath($main)),
            'main_bytes' => $this->safe_filesize($main), 'blocked' => $blocked, 'incomplete' => $incomplete];
    }

    private function local_sibling(string $source, $name): string
    {
        return \is_string($name) && $name !== '' && \basename($name) === $name && false === \strpos($name, '\\')
            ? \dirname($source) . '/' . $name : '';
    }

    private function is_processable_file(?string $file): bool
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Local-filesystem-only safety operation; requires native atomic rename, exclusive creation or flock-compatible resource, not remote WP_Filesystem transports.
        if (empty($file) || false !== strpos($file, "\0") || \is_link($file) || ! \is_file($file) || ! \is_readable($file) || ! \is_writable($file)) {
            return false;
        }
        $uploads = \wp_get_upload_dir();
        $root = \realpath((string) ($uploads['basedir'] ?? ''));
        $actual = \realpath($file);
        if (false === $root || false === $actual || 0 !== strpos($actual, $root . DIRECTORY_SEPARATOR)) {
            return false;
        }
        // Reject symlinked parent directories too; only native upload files belong here.
        for ($parent = dirname($file); realpath($parent) !== $root && $parent !== dirname($parent); $parent = dirname($parent)) {
            if (is_link($parent)) {
                return false;
            }
        }
        return true;
    }

    private function is_supported_mime(string $mime): bool
    {
        return \in_array($mime, self::MIME_TYPES, true);
    }

    private function can_use_imagick(): bool
    {
        return ! empty(self::get_capabilities()['imagick']);
    }

    private function detect_mime(string $file): string
    {
        if (! $this->is_processable_file($file)) {
            return '';
        }
        $type = Encoder::image_info($file);
        return is_array($type) ? (string) ($type['mime'] ?? '') : '';
    }

    private function safe_filesize(string $file): int
    {
        \clearstatcache(true, $file);
        $size = @\filesize($file);

        return false === $size ? 0 : (int) $size;
    }

    /** @param array<string, mixed> $metadata */
    private function delete_attachment_variants(string $file, array $metadata): void
    {
        foreach ($this->attachment_files($file, $metadata) as $target) {
            $this->delete_owned_variants($target);
        }
    }
}
