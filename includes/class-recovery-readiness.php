<?php
namespace WPHeroes\Eidothea;
\defined('ABSPATH') || exit;

final class Recovery_Readiness
{
    private const PAGE = 3;

    public static function render(): void
    {
        if (!\current_user_can('manage_options')) return;
        \wp_enqueue_script('eidothea-recovery', PLUGIN_URL . 'assets/js/recovery.js', [], PLUGIN_VERSION, true);
        ?>
        <details class="helios-note helios-help helios-delivery-diagnostics" id="eidothea-recovery"
            data-nonce="<?php echo \esc_attr(\wp_create_nonce('eidothea_recovery')); ?>"
            data-busy="<?php \esc_attr_e('Checking backups…', 'eidothea-image-optimizer'); ?>"
            data-error="<?php \esc_attr_e('Check failed. Reload the page and try again.', 'eidothea-image-optimizer'); ?>">
            <summary><?php \esc_html_e('Recovery Readiness', 'eidothea-image-optimizer'); ?></summary>
            <p><?php \esc_html_e('Check an attachment or leave the ID blank to review recorded backups, three images at a time. This does not restore files or change settings.', 'eidothea-image-optimizer'); ?></p>
            <label for="eidothea-recovery-id"><?php \esc_html_e('Attachment ID (optional)', 'eidothea-image-optimizer'); ?></label>
            <input id="eidothea-recovery-id" type="text" inputmode="numeric" maxlength="18" class="small-text" />
            <p><button type="button" class="button" id="eidothea-recovery-check"><?php \esc_html_e('Check recovery', 'eidothea-image-optimizer'); ?></button>
            <button type="button" class="button" id="eidothea-recovery-next" hidden><?php \esc_html_e('Check next images', 'eidothea-image-optimizer'); ?></button></p>
            <div role="status" aria-live="polite" id="eidothea-recovery-result"></div>
        </details>
        <?php
    }

    public static function check(): void
    {
        if (!\current_user_can('manage_options')) \wp_send_json_error([], 403);
        \check_ajax_referer('eidothea_recovery', 'nonce');
        $id = isset($_POST['attachment']) && is_string($_POST['attachment']) ? trim(\sanitize_text_field(\wp_unslash($_POST['attachment']))) : '-';
        $offset = isset($_POST['offset']) && is_string($_POST['offset']) ? \absint($_POST['offset']) : 0;
        if ('' !== $id && (!preg_match('/^[1-9][0-9]{0,17}$/D', $id) || !Existing_Resize::permitted((int) $id))) {
            \wp_send_json_success(['lines' => [__('Enter an accessible image attachment ID.', 'eidothea-image-optimizer')], 'next' => null]);
        }
        $ids = '' !== $id ? [(int) $id] : \get_posts([
            'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image',
            'fields' => 'ids', 'orderby' => 'ID', 'order' => 'DESC', 'posts_per_page' => self::PAGE + 1,
            'offset' => $offset, 'suppress_filters' => false,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- On-demand page of recorded attachments only.
            'meta_query' => ['relation' => 'OR', ['key' => Converter::BACKUP_META_KEY, 'compare' => 'EXISTS'],
                ['key' => Replacement::JOURNAL, 'compare' => 'EXISTS']],
        ]);
        $protected = 'protected' === Backup_Access::status();
        $lines = [$protected ? __('Last server check: private originals protected.', 'eidothea-image-optimizer')
            : __('Privacy unverified. Run Server checks before relying on backups.', 'eidothea-image-optimizer')];
        $messages = [
            'verified' => __('Backup integrity and estimated space checked.', 'eidothea-image-optimizer'),
            'unknown' => __('Free space unknown. Check the hosting quota.', 'eidothea-image-optimizer'),
            'low' => __('Insufficient space. Free space before restoring.', 'eidothea-image-optimizer'),
            'pending' => __('Interrupted operation. Review recovery in the Media Library first.', 'eidothea-image-optimizer'),
            'resize' => __('Resized or converted image. Review its separate recovery action.', 'eidothea-image-optimizer'),
            'records' => __('Recovery records are missing or unreadable.', 'eidothea-image-optimizer'),
            'missing' => __('Original backup missing. Locate a trusted copy.', 'eidothea-image-optimizer'),
            'invalid' => __('Backup checksum or image details do not match. Review before restoring.', 'eidothea-image-optimizer'),
            'legacy' => __('Older records outside private storage. Review before restoring.', 'eidothea-image-optimizer'),
            'unavailable' => __('Check local files and folder permissions.', 'eidothea-image-optimizer'),
            'limit' => __('Manual review required above 64 sizes or 64 MiB per image set.', 'eidothea-image-optimizer'),
        ];
        $converter = new Converter();
        foreach (array_slice($ids, 0, self::PAGE) as $attachment) {
            if (!Existing_Resize::permitted($attachment)) continue;
            $result = $converter->recovery_snapshot($attachment);
            /* translators: 1: attachment ID, 2: result, 3: backup count, 4: free space, 5: estimated space with reserve. */
            $lines[] = sprintf(__('#%1$d · %2$s Verified files: %3$d. Free: %4$s. Estimated need: %5$s.', 'eidothea-image-optimizer'),
                $attachment, $messages[$result['status']], $result['verified'],
                null === $result['free'] ? '—' : \size_format($result['free'], 1),
                null === $result['required'] ? '—' : \size_format($result['required'], 1));
        }
        if (count($lines) === 1) $lines[] = __('No recorded backups on this page.', 'eidothea-image-optimizer');
        $lines[] = __('Estimates include a 64 MiB reserve per restore. Check hosting quotas and test recovery on staging.', 'eidothea-image-optimizer');
        \wp_send_json_success(['lines' => $lines, 'next' => count($ids) > self::PAGE ? $offset + self::PAGE : null]);
    }
}
