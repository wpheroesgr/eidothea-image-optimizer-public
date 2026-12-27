<?php
namespace WPHeroes\Eidothea;
\defined('ABSPATH') || exit;

/** Scheduling changes when work starts, never the existing encoder safety limits. */
class Queue_Policy
{
    const NEXT = 'helios_images_queue_next';
    const RESULT = '_helios_work_result';

    public static function register(): void
    {
        \add_action('update_option_'.Settings::OPTION_NAME,[self::class,'reschedule'],20,2);
    }

    /** Settings edits wake deferred jobs; execution still checks the policy and existing locks. */
    public static function reschedule($old,$new): void
    {
        if (!\is_array($old)||!\is_array($new)) return;
        $changed=false;
        foreach (['queue_window_enabled','queue_window_start','queue_window_end','queue_delay'] as $key) if (($old[$key]??null)!==($new[$key]??null)) $changed=true;
        if (!$changed) return;
        $next=self::status()['next'];
        foreach ((array)\_get_cron_array() as $time=>$hooks) {
            foreach ([Settings::BULK_HOOK,Converter::UPLOAD_HOOK] as $hook) {
                foreach (($hooks[$hook]??[]) as $event) {
                    $args=(array)$event['args'];
                    $delay=$hook===Converter::UPLOAD_HOOK?\max(5,60*(int)($args[1]??0)):5;
                    $when=\max(\time()+$delay,$next);
                    if ($when===(int)$time) continue;
                    // Schedule first: a scheduler failure must not discard the old continuation.
                    $scheduled=\wp_schedule_single_event($when,$hook,$args,true);
                    if ($scheduled && !\is_wp_error($scheduled)) \wp_unschedule_event($time,$hook,$args);
                }
            }
        }
    }

    public static function sanitize(array $input, array $clean): array
    {
        if (isset($input['queue_window_present']) || isset($input['queue_window_enabled'])) $clean['queue_window_enabled'] = empty($input['queue_window_enabled']) ? 0 : 1;
        foreach (['queue_window_start','queue_window_end'] as $key) {
            if (isset($input[$key]) && \is_string($input[$key]) && \preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $input[$key])) $clean[$key] = $input[$key];
        }
        foreach (['queue_delay'=>[0,300], 'queue_batch_size'=>[1,15], 'queue_batch_seconds'=>[1,15]] as $key=>$bounds) {
            if (isset($input[$key]) && \is_numeric($input[$key])) $clean[$key] = \max($bounds[0], \min($bounds[1], (int)$input[$key]));
        }
        return $clean;
    }

    /** Timestamp iteration handles nonexistent/repeated local times across DST. */
    public static function next_window(int $now, \DateTimeZone $zone, bool $enabled, string $start, string $end): int
    {
        if (!$enabled || $start === $end) return $now;
        $from = (int)\substr($start,0,2)*60+(int)\substr($start,3,2);
        $to = (int)\substr($end,0,2)*60+(int)\substr($end,3,2);
        for ($t=$now, $n=0; $n<=4320; ++$n, $t=(int)(\floor($t/60)*60+60)) {
            $local = (new \DateTimeImmutable('@'.$t))->setTimezone($zone);
            $minute = (int)$local->format('H')*60+(int)$local->format('i');
            if ($from < $to ? ($minute >= $from && $minute < $to) : ($minute >= $from || $minute < $to)) return $t;
        }
        return $now+86400; // Conservative deferral if the time zone cannot yield an opening.
    }

    public static function status(?int $now=null): array
    {
        $now = $now ?? \time(); $o = Settings::get_options();
        if (\function_exists('wp_cache_delete')) \wp_cache_delete(self::NEXT,'options');
        $paced = empty($o['queue_delay']) ? $now : \max($now, (int)\get_option(self::NEXT,0));
        $zone = \function_exists('wp_timezone') ? \wp_timezone() : new \DateTimeZone('UTC');
        $next = self::next_window($paced,$zone,!empty($o['queue_window_enabled']),$o['queue_window_start'],$o['queue_window_end']);
        return ['next'=>$next, 'reason'=>$next>$paced?'window':($paced>$now?'pacing':''), 'allowed'=>$next<=$now];
    }

    /** Parent PHP headroom; isolated encoder limits still apply independently. */
    public static function has_bulk_memory(): bool
    {
        $limit = (string) \ini_get('memory_limit');
        $bytes = '-1' === $limit ? 0 : (int) \wp_convert_hr_to_bytes($limit);
        $headroom = $bytes > 0 ? $bytes - \memory_get_usage(true) : PHP_INT_MAX;
        return (bool) \apply_filters('helios_images_bulk_memory_available', $headroom >= \max(4 * 1024 * 1024, (int) ($bytes * 0.1)));
    }

    public static function finished(int $id): void
    {
        self::pace_next();
        \do_action('helios_images_queue_item_finished',$id,\time());
    }

    public static function pace_next(): void
    {
        $delay = (int)Settings::get_option('queue_delay');
        if ($delay>0) \update_option(self::NEXT,\time()+$delay,false);
    }

    public static function record(int $id, string $outcome, string $reason, float $elapsed): void
    {
        if ($id<=0 || 'denied'===$reason) return;
        $budget = (array)\get_post_meta($id,Converter::BUDGET_META_KEY,true);
        $result = ['time'=>\time(),'outcome'=>$outcome,'reason'=>$reason,'step_seconds'=>\round($elapsed,3),'active_seconds'=>\round((float)($budget['spent']??0),3)];
        \update_post_meta($id,self::RESULT,$result);
        \do_action('helios_images_work_result',$id,$result);
    }

    public static function render_result(int $id): string
    {
        if (!\current_user_can('edit_post',$id)) return '';
        $r = \get_post_meta($id,self::RESULT,true);
        if (!\is_array($r) || !isset($r['time'],$r['outcome'])) return '';
        $labels = ['pending'=>__('Continuing in bounded steps','eidothea-image-optimizer'),'busy'=>__('Waiting for the active worker','eidothea-image-optimizer'),'failed'=>__('Needs review','eidothea-image-optimizer'),'partial'=>__('Finished with format limitations','eidothea-image-optimizer'),'skipped'=>__('Left unchanged','eidothea-image-optimizer'),'success'=>__('Finished','eidothea-image-optimizer'),'optimized'=>__('Finished','eidothea-image-optimizer')];
        $label = $labels[$r['outcome']] ?? __('Processing result recorded','eidothea-image-optimizer');
        $reason = !empty($r['reason']) ? Converter::reason_label((string)$r['reason']) : '';
        /* translators: 1: work result, 2: last step seconds, 3: cumulative active seconds. */
        $text = \sprintf(__('Latest work: %1$s. Last step %2$s s; cumulative active work %3$s s.','eidothea-image-optimizer'),$label,\number_format_i18n((float)$r['step_seconds'],1),\number_format_i18n((float)$r['active_seconds'],1));
        $next='';
        if (\in_array($r['outcome'],['pending','busy'],true)) {
            $gate=self::status();
            /* translators: %s: next allowed site-local timestamp. */
            $next=$gate['allowed']?__('Automatic work can continue when WordPress runs its scheduled tasks.','eidothea-image-optimizer'):\sprintf(__('Next automatic work: %s (site time).','eidothea-image-optimizer'),\wp_date('Y-m-d H:i:s',$gate['next']));
        }
        return '<p class="helios-media-note">'.\esc_html($label.($reason?' · '.$reason:'').' '.$next).'</p><details class="helios-help"><summary>'.\esc_html__('Processing times','eidothea-image-optimizer').'</summary><p>'.\esc_html($text).'</p></details>';
    }

    public static function render_fields(array $o): void
    {
        ?>
        <fieldset class="helios-queue-policy"><legend><?php \esc_html_e('Queue schedule and pacing','eidothea-image-optimizer'); ?></legend>
        <input type="hidden" name="helios_images_settings[queue_window_present]" value="1" />
        <p><label><input type="checkbox" name="helios_images_settings[queue_window_enabled]" value="1" <?php \checked(!empty($o['queue_window_enabled'])); ?> /> <?php \esc_html_e('Only start automatic work during this window','eidothea-image-optimizer'); ?></label></p>
        <p><label><?php \esc_html_e('From','eidothea-image-optimizer'); ?> <input type="time" name="helios_images_settings[queue_window_start]" value="<?php echo \esc_attr($o['queue_window_start']); ?>" /></label> <label><?php \esc_html_e('Until','eidothea-image-optimizer'); ?> <input type="time" name="helios_images_settings[queue_window_end]" value="<?php echo \esc_attr($o['queue_window_end']); ?>" /></label></p>
        <?php /* translators: %s: WordPress site time zone. */ ?>
        <p class="description"><?php echo \esc_html(\sprintf(__('Site time zone: %s. Applies to bulk work and background uploads.', 'eidothea-image-optimizer'), \wp_timezone_string())); ?></p>
        <details class="helios-help"><summary><?php \esc_html_e('Advanced queue controls', 'eidothea-image-optimizer'); ?></summary>
        <p class="description"><?php \esc_html_e('Windows can cross midnight. Matching start and end times mean all day. Single-image actions run when you request them.', 'eidothea-image-optimizer'); ?></p>
        <?php foreach (['queue_delay'=>[0,300,__('Pause between images (seconds)','eidothea-image-optimizer')],'queue_batch_size'=>[1,15,__('Maximum images started per batch','eidothea-image-optimizer')],'queue_batch_seconds'=>[1,15,__('Stop starting new work after (seconds)','eidothea-image-optimizer')]] as $key=>$field) : ?>
        <p><label><?php echo \esc_html($field[2]); ?> <input type="number" min="<?php echo (int)$field[0]; ?>" max="<?php echo (int)$field[1]; ?>" name="helios_images_settings[<?php echo \esc_attr($key); ?>]" value="<?php echo (int)$o[$key]; ?>" /></label></p>
        <?php endforeach; ?>
        <p class="description"><?php \esc_html_e('A running encode finishes within its per-image worker limit. Pauses defer the next request; PHP does not sleep between images. WP-Cron needs site traffic or a server cron.','eidothea-image-optimizer'); ?></p>
        </details>
        </fieldset>
        <?php
    }
}
