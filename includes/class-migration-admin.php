<?php

namespace WPHeroes\Eidothea;

\defined('ABSPATH') || exit;

final class Migration_Admin
{
    private const ACTION = 'helios_migration_audit';

    public static function register(): void
    {
        \add_action('admin_post_' . self::ACTION, [self::class, 'handle']);
    }

    public static function url(array $query = []): string
    {
        return \add_query_arg(['page' => Settings::PAGE_SLUG, 'migration_audit' => 1] + $query, \admin_url('admin.php'));
    }

    public static function selected(): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin page routing.
        return isset($_GET['migration_audit']);
    }

    private static function key(): string
    {
        return self::ACTION . '_' . \get_current_user_id();
    }

    private static function nonce(string $operation, array $sample): string
    {
        // The confirmation applies only to the exact reviewed batch and its proposed IDs.
        return self::ACTION . '_' . $operation . '_' . \hash('sha256', (string) \wp_json_encode($sample));
    }

    private static function plan(array $rows, bool $skip): array
    {
        return \array_filter($rows, static function (array $row) use ($skip): bool {
            return $skip ? ($row['eligible'] && !$row['skipped']) : $row['skipped'];
        });
    }

    public static function handle(): void
    {
        if (!\current_user_can('manage_options')) {
            \wp_die('', '', ['response' => 403]);
        }
        if ('POST' !== \sanitize_text_field(\wp_unslash($_SERVER['REQUEST_METHOD'] ?? ''))) {
            \wp_die('', '', ['response' => 405]);
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The operation chooses the nonce action below.
        $operation = isset($_POST['helios_migration_op']) ? \sanitize_key(\wp_unslash($_POST['helios_migration_op'])) : '';
        $sample = \get_transient(self::key());
        if (\in_array($operation, ['scan', 'next', 'refresh'], true)) {
            \check_admin_referer(self::ACTION);
            $before = 0;
            if ('next' === $operation && \is_array($sample)) {
                $before = (int) $sample['next'];
            } elseif ('refresh' === $operation && \is_array($sample)) {
                $before = (int) $sample['before'];
            }
            $sample = Migration_Audit::page($before);
            \set_transient(self::key(), $sample, 30 * MINUTE_IN_SECONDS);
            $result = 'scanned';
        } elseif (\in_array($operation, ['skip', 'undo'], true)) {
            $result = 'stale';
            if (\is_array($sample)) {
                \check_admin_referer(self::nonce($operation, $sample));
                $skip = 'skip' === $operation;
                $plan = self::plan($sample['rows'], $skip);
                $fresh = Migration_Audit::inspect(\array_keys($sample['rows']));
                if ($plan && $plan === self::plan($fresh, $skip)) {
                    $failed = false;
                    foreach (\array_keys($plan) as $id) {
                        if ($skip) {
                            \update_post_meta($id, Settings::MIGRATION_SKIP_META, '1');
                        } else {
                            \delete_post_meta($id, Settings::MIGRATION_SKIP_META, '1');
                        }
                        $failed = $failed || Migration_Audit::skipped($id) !== $skip;
                    }
                    $result = $failed ? 'partial' : $operation;
                }
                $sample['rows'] = Migration_Audit::inspect(\array_keys($sample['rows']));
                \set_transient(self::key(), $sample, 30 * MINUTE_IN_SECONDS);
            }
        } else {
            \wp_die('', '', ['response' => 400]);
        }
        \wp_safe_redirect(self::url(['migration_result' => $result]));
        exit;
    }

    private static function button(string $operation, string $label, string $nonce): void
    {
        ?>
        <form class="helios-migration-action" method="post" action="<?php echo \esc_url(\admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="<?php echo \esc_attr(self::ACTION); ?>">
            <input type="hidden" name="helios_migration_op" value="<?php echo \esc_attr($operation); ?>">
            <?php \wp_nonce_field($nonce); ?>
            <button type="submit" class="button button-secondary"><?php echo \esc_html($label); ?></button>
        </form>
        <?php
    }

    public static function render(): void
    {
        if (!\current_user_can('manage_options')) {
            return;
        }
        $sample = \get_transient(self::key());
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status drawn from fixed strings.
        $result = isset($_GET['migration_result']) ? \sanitize_key(\wp_unslash($_GET['migration_result'])) : '';
        $messages = [
            'scanned' => __('Sample checked.', 'eidothea-image-optimizer'),
            'skip' => __('The reviewed images are now excluded from Eidothea optimization.', 'eidothea-image-optimizer'),
            'undo' => __('The reviewed exclusions were removed. You can optimize these images later.', 'eidothea-image-optimizer'),
            'stale' => __('The sample changed or expired. Refresh and review it again.', 'eidothea-image-optimizer'),
            'partial' => __('Some changes could not be saved. Review the current status for each image.', 'eidothea-image-optimizer'),
        ];
        ?>
        <div class="wrap helios-admin helios-library helios-migration">
            <h1><?php \esc_html_e('Check images before switching optimizers', 'eidothea-image-optimizer'); ?></h1>
            <p><a href="<?php echo \esc_url(\admin_url('admin.php?page=' . Settings::PAGE_SLUG)); ?>"><?php \esc_html_e('Back to overview', 'eidothea-image-optimizer'); ?></a></p>
            <?php if (isset($messages[$result])) : ?><p role="status"><?php echo \esc_html($messages[$result]); ?></p><?php endif; ?>
            <section class="helios-card">
                <h2><?php \esc_html_e('1. Check other optimizers', 'eidothea-image-optimizer'); ?></h2>
                <ul>
                    <?php foreach (Migration_Audit::VENDORS as $vendor => [$name]) : ?>
                        <li><strong><?php echo \esc_html($name); ?></strong> · <?php echo Migration_Audit::active($vendor) ? \esc_html__('Active on this site', 'eidothea-image-optimizer') : \esc_html__('Inactive or absent', 'eidothea-image-optimizer'); ?></li>
                    <?php endforeach; ?>
                </ul>
                <p><?php \esc_html_e('Before bulk optimization, use a single optimizer for the same images. Ask the previous optimizer to restore any originals you want to process again.', 'eidothea-image-optimizer'); ?></p>
                <details>
                    <summary><?php \esc_html_e('Where to restore originals', 'eidothea-image-optimizer'); ?></summary>
                    <ul>
                        <li><?php \esc_html_e('ShortPixel: use Restore backup in the Media Library, or Bulk Restore in its Tools.', 'eidothea-image-optimizer'); ?></li>
                        <li><?php \esc_html_e('Imagify: use Restore Original in the Media Library.', 'eidothea-image-optimizer'); ?></li>
                        <li><?php \esc_html_e('Smush: use Restore in the Media Library when an original backup is available.', 'eidothea-image-optimizer'); ?></li>
                    </ul>
                </details>
            </section>
            <section class="helios-card">
                <h2><?php \esc_html_e('2. Review a sample', 'eidothea-image-optimizer'); ?></h2>
                <p><?php \esc_html_e('Check up to 24 images at a time. This reads existing records and files without starting optimization.', 'eidothea-image-optimizer'); ?></p>
                <?php self::button('scan', __('Check newest images', 'eidothea-image-optimizer'), self::ACTION); ?>
                <?php if (\is_array($sample)) : ?>
                    <?php self::button('refresh', __('Refresh this sample', 'eidothea-image-optimizer'), self::ACTION); ?>
                    <?php if ($sample['next']) self::button('next', __('Check older images', 'eidothea-image-optimizer'), self::ACTION); ?>
                    <?php self::render_sample($sample); ?>
                <?php endif; ?>
            </section>
        </div>
        <?php
    }

    private static function render_sample(array $sample): void
    {
        $rows = $sample['rows'];
        if (!$rows) {
            echo '<p>' . \esc_html__('No images in this sample.', 'eidothea-image-optimizer') . '</p>';
            return;
        }
        $labels = [
            'candidate' => __('Optimization record and matching backup candidate', 'eidothea-image-optimizer'),
            'matched' => __('Optimization record matches the current file size. Backup unverified.', 'eidothea-image-optimizer'),
            'unverified' => __('Old or incomplete record. Current file unverified.', 'eidothea-image-optimizer'),
        ];
        $skip = self::plan($rows, true);
        $undo = self::plan($rows, false);
        ?>
        <p><?php if ($sample['before'] || $sample['next']) \esc_html_e('Partial library scan. Only the images below are in this review.', 'eidothea-image-optimizer'); ?></p>
        <p><?php \esc_html_e('Unknown means there is not enough evidence to tell if the image is original. A backup candidate still needs review in the previous optimizer.', 'eidothea-image-optimizer'); ?></p>
        <ul class="helios-migration-results">
            <?php foreach ($rows as $id => $row) : ?>
                <li>
                    <a href="<?php echo \esc_url(\get_edit_post_link($id, 'raw') ?: ''); ?>"><?php echo \esc_html(\get_the_title($id) ?: '#' . $id); ?></a>
                    <?php if ($row['skipped']) : ?> · <strong><?php \esc_html_e('Excluded from optimization', 'eidothea-image-optimizer'); ?></strong>
                    <?php elseif (isset($skip[$id])) : ?> · <strong><?php \esc_html_e('Included in the exclusion plan', 'eidothea-image-optimizer'); ?></strong><?php endif; ?>
                    <?php if (!$row['evidence']) : ?>
                        <p><?php \esc_html_e('Previous optimization unknown.', 'eidothea-image-optimizer'); ?></p>
                    <?php else : ?>
                        <?php foreach ($row['evidence'] as $vendor => $state) : ?>
                            <p><strong><?php echo \esc_html(Migration_Audit::VENDORS[$vendor][0]); ?></strong> · <?php echo \esc_html($labels[$state]); ?></p>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <h2><?php \esc_html_e('3. Choose what Eidothea should skip', 'eidothea-image-optimizer'); ?></h2>
        <p><?php \esc_html_e('Only the images marked in this sample will be excluded. To undo, find the images in a sample and remove those exclusions.', 'eidothea-image-optimizer'); ?></p>
        <?php if ($skip) : ?>
            <?php /* translators: %s: number of images in the exclusion plan. */ ?>
            <?php self::button('skip', \sprintf(_n('Exclude %s image in this sample', 'Exclude %s images in this sample', \count($skip), 'eidothea-image-optimizer'), \number_format_i18n(\count($skip))), self::nonce('skip', $sample)); ?>
        <?php endif; ?>
        <?php if ($undo) : ?>
            <?php self::button('undo', __('Remove exclusions in this sample', 'eidothea-image-optimizer'), self::nonce('undo', $sample)); ?>
        <?php endif; ?>
        <?php
    }
}
