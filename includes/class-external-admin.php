<?php

namespace WPHeroes\Eidothea;

\defined('ABSPATH') || exit;

final class External_Admin
{
    private const ACTION = 'helios_external_folders';

    public static function register(): void
    {
        \add_action('admin_post_' . self::ACTION, [self::class, 'handle']);
    }

    public static function url(array $query = []): string
    {
        return \add_query_arg($query + ['page' => Settings::PAGE_SLUG, 'external_folders' => '1'], \admin_url('admin.php'));
    }

    public static function handle(): void
    {
        if (!External_Inventory::available() || !\current_user_can('manage_options')) {
            \wp_die('', '', ['response' => 403]);
        }
        if ('POST' !== \sanitize_text_field(\wp_unslash($_SERVER['REQUEST_METHOD'] ?? ''))) {
            \wp_die('', '', ['response' => 405]);
        }
        \check_admin_referer(self::ACTION);
        $operation = isset($_POST['helios_external_op']) && \is_string($_POST['helios_external_op']) ? \sanitize_key(\wp_unslash($_POST['helios_external_op'])) : '';
        $root = isset($_POST['helios_external_root']) && \is_string($_POST['helios_external_root']) ? \sanitize_key(\wp_unslash($_POST['helios_external_root'])) : '';
        if ('allow' === $operation) {
            // Validate the literal paths so sanitization cannot turn an invalid name into a different approved folder.
            $input = \filter_input(INPUT_POST, 'helios_external_paths', FILTER_VALIDATE_REGEXP,
                ['options' => ['regexp' => '~^[\p{L}\p{N}_. /\r\n-]{0,2600}$~uD']]);
            $result = \is_string($input) && \strlen($input) <= 2600 &&
                External_Inventory::save_roots(\preg_split('/\R/u', $input) ?: []) ? 'saved' : 'invalid_root';
        } elseif (\in_array($operation, ['scan', 'restart'], true)) {
            $result = External_Inventory::scan($root, 'restart' === $operation) ? 'scanned' : 'unavailable';
        } elseif (\in_array($operation, ['optimize', 'restore', 'recover', 'exclude', 'include'], true)) {
            $key = isset($_POST['helios_external_key']) && \is_string($_POST['helios_external_key']) ? \sanitize_key(\wp_unslash($_POST['helios_external_key'])) : '';
            $result = External_Files::change($operation, $key);
        } else {
            \wp_die('', '', ['response' => 400]);
        }
        \wp_safe_redirect(self::url(['root' => $root, 'external_status' => $result]));
        exit;
    }

    public static function label(string $result): string
    {
        $labels = [
            'read_only' => __('Read-only inventory. Review large images and place independent copies in uploads/eidothea-images to optimize them.', 'eidothea-image-optimizer'),
            'excluded' => __('Excluded from optimization', 'eidothea-image-optimizer'),
            'included' => __('Exclusion removed.', 'eidothea-image-optimizer'),
            'saved' => __('Allowed folders saved.', 'eidothea-image-optimizer'),
            'scanned' => __('Inventory updated. Review the files before processing them.', 'eidothea-image-optimizer'),
            'invalid_root' => __('Enter up to five distinct, local image folders under wp-content. Protected folders and overlapping roots are excluded.', 'eidothea-image-optimizer'),
            'unavailable' => __('The folder or file is unavailable, or a folder operation is busy.', 'eidothea-image-optimizer'),
            'current' => __('This file already has a verified optimized version.', 'eidothea-image-optimizer'),
            'optimized' => __('File optimized at the same URL. Original stored privately.', 'eidothea-image-optimizer'),
            'restored' => __('Original restored at the same URL.', 'eidothea-image-optimizer'),
            'recovered' => __('Interrupted operation checked. Review the file status before continuing.', 'eidothea-image-optimizer'),
            'nothing_to_restore' => __('There is no optimized file to restore.', 'eidothea-image-optimizer'),
            'changed' => __('The file changed outside Eidothea. Its existing bytes and backup were kept.', 'eidothea-image-optimizer'),
            'preview_required' => __('Refresh the inventory and review this file before optimizing.', 'eidothea-image-optimizer'),
            'deferred' => __('Processing is outside the configured schedule or another image was just processed. Try again when the queue allows work.', 'eidothea-image-optimizer'),
            'no_gain' => __('File kept because compression saved less than 2%.', 'eidothea-image-optimizer'),
            'journal' => __('Eidothea could not confirm the operation. Review the pending recovery entry.', 'eidothea-image-optimizer'),
        ];
        return $labels[$result] ?? Converter::reason_label($result);
    }

    private static function form_start(string $operation, string $root = '', string $key = ''): void
    {
        ?>
        <form method="post" action="<?php echo \esc_url(\admin_url('admin-post.php')); ?>" class="helios-external-form">
            <input type="hidden" name="action" value="<?php echo \esc_attr(self::ACTION); ?>">
            <input type="hidden" name="helios_external_op" value="<?php echo \esc_attr($operation); ?>">
            <?php if ($root) : ?><input type="hidden" name="helios_external_root" value="<?php echo \esc_attr($root); ?>"><?php endif; ?>
            <?php if ($key) : ?><input type="hidden" name="helios_external_key" value="<?php echo \esc_attr($key); ?>"><?php endif; ?>
            <?php \wp_nonce_field(self::ACTION); ?>
        <?php
    }

    public static function render(): void
    {
        if (!External_Inventory::available() || !\current_user_can('manage_options')) {
            return;
        }
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only pagination and an allowlisted action result after a redirect.
        $root = isset($_GET['root']) && \is_string($_GET['root']) ? \sanitize_key(\wp_unslash($_GET['root'])) : '';
        $after = isset($_GET['after']) && \is_string($_GET['after']) ? \sanitize_key(\wp_unslash($_GET['after'])) : '';
        $result = isset($_GET['external_status']) && \is_string($_GET['external_status']) ? \sanitize_key(\wp_unslash($_GET['external_status'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        $roots = External_Inventory::roots();
        $message = self::label($result);
        ?>
        <div class="wrap helios-admin">
            <h1><?php \esc_html_e('Image folders outside Media Library', 'eidothea-image-optimizer'); ?></h1>
            <p><a href="<?php echo \esc_url(\admin_url('admin.php?page=' . Settings::PAGE_SLUG)); ?>"><?php \esc_html_e('Back to overview', 'eidothea-image-optimizer'); ?></a></p>
            <?php if ($message) : ?><div class="notice notice-info inline"><p><?php echo \esc_html($message); ?></p></div><?php endif; ?>
            <section class="helios-card">
                <h2><?php \esc_html_e('Allowed folders', 'eidothea-image-optimizer'); ?></h2>
                <p><?php \esc_html_e('Enter paths relative to wp-content, one per line. Use uploads/eidothea-images for independent images. Keep Media Library attachments outside this folder.', 'eidothea-image-optimizer'); ?></p>
                <p><?php \esc_html_e('Remove a path to stop all operations in that folder. Existing private backups remain available if the folder is allowed again.', 'eidothea-image-optimizer'); ?></p>
                <?php self::form_start('allow'); ?>
                    <label class="screen-reader-text" for="helios-external-paths"><?php \esc_html_e('Approved image folder paths', 'eidothea-image-optimizer'); ?></label>
                    <textarea id="helios-external-paths" name="helios_external_paths" class="large-text code" rows="4" maxlength="2600"><?php echo \esc_textarea(\implode("\n", $roots)); ?></textarea>
                    <p><button class="button button-primary" type="submit"><?php \esc_html_e('Save allowed folders', 'eidothea-image-optimizer'); ?></button></p>
                </form>
            </section>
            <?php if ($roots) : ?>
                <section class="helios-card">
                    <h2><?php \esc_html_e('Preview folder images', 'eidothea-image-optimizer'); ?></h2>
                    <p><?php \esc_html_e('Scan a folder, then choose JPEG, PNG or WebP files up to 4 MB and 12 megapixels. Each file keeps its URL. Originals stay private in the WordPress database.', 'eidothea-image-optimizer'); ?></p>
                    <ul>
                        <?php foreach ($roots as $key => $name) : ?>
                            <li><a href="<?php echo \esc_url(self::url(['root' => $key])); ?>"><?php echo \esc_html($name); ?></a></li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if (isset($roots[$root])) self::render_root($root, $roots[$root], $after); ?>
                </section>
            <?php endif; ?>
        </div>
        <?php
    }

    private static function render_root(string $root, string $name, string $after): void
    {
        $state = External_Inventory::scan_state($root);
        $writable = External_Paths::writable_scope($name);
        $files = External_Inventory::list_files($root, $after);
        $more = \count($files) > External_Inventory::page_size();
        if ($more) {
            \array_pop($files);
        }
        ?>
        <h3><?php echo \esc_html($name); ?></h3>
        <div class="helios-external-actions">
            <?php self::form_start('scan', $root); ?>
                <?php if (empty($state['complete'])) : ?><button class="button" type="submit"><?php \esc_html_e('Scan next batch', 'eidothea-image-optimizer'); ?></button><?php endif; ?>
            </form>
            <?php if ($state) : ?>
                <?php self::form_start('restart', $root); ?>
                    <button class="button" type="submit"><?php \esc_html_e('Restart inventory', 'eidothea-image-optimizer'); ?></button>
                </form>
            <?php endif; ?>
        </div>
        <?php if (!empty($state['limited'])) : ?>
            <p><?php \esc_html_e('The scan reached a limit. Allow a smaller folder if you need to review more files.', 'eidothea-image-optimizer'); ?></p>
        <?php endif; ?>
        <?php if (!empty($state['complete'])) : ?><p><?php \esc_html_e('Inventory scan finished.', 'eidothea-image-optimizer'); ?></p><?php endif; ?>
        <?php if (!$files) : ?><p><?php \esc_html_e('No eligible files in this inventory yet.', 'eidothea-image-optimizer'); ?></p><?php endif; ?>
        <?php if (!$writable) : ?><p><?php echo \esc_html(self::label('read_only')); ?></p><?php endif; ?>
        <ul class="helios-external-files">
            <?php foreach ($files as $row) : ?>
                <li>
                    <p><strong><?php echo \esc_html($row['relative_path']); ?></strong> · <?php echo \esc_html(\size_format((int) $row['byte_count'], 1)); ?></p>
                    <?php
                    if (!$writable) {
                        if ((int) $row['byte_count'] >= 512 * 1024) {
                            echo '<p>' . \esc_html__('Large image. Check display dimensions before compressing a copy.', 'eidothea-image-optimizer') . '</p>';
                        }
                        echo '</li>';
                        continue;
                    }
                    $pending = !empty($row['pending']);
                    $restore = !empty($row['published']);
                    $excluded = External_Inventory::excluded($row['file_key']);
                    $expected = $row['published'] ?: $row['original'];
                    $stale = $row['scan_key'] !== ($state['scan'] ?? '') || ($expected && $expected !== $row['observed']);
                    $status = $stale ? __('Scan again to verify this file', 'eidothea-image-optimizer') :
                        ($restore ? __('Optimized by Eidothea', 'eidothea-image-optimizer') : __('Original file', 'eidothea-image-optimizer'));
                    ?>
                    <p><?php echo \esc_html($status); ?><?php if ($excluded) echo ' · ' . \esc_html(self::label('excluded')); ?></p>
                    <?php if ($pending || $restore || (!$excluded && !$stale)) :
                    self::form_start($pending ? 'recover' : ($restore ? 'restore' : 'optimize'), $root, $row['file_key']);
                    ?>
                        <button class="button" type="submit"><?php
                            echo \esc_html($pending ? __('Check interrupted operation', 'eidothea-image-optimizer') :
                                ($restore ? __('Restore original file', 'eidothea-image-optimizer') : __('Optimize this file', 'eidothea-image-optimizer')));
                        ?></button>
                    </form>
                    <?php endif; ?>
                    <?php self::form_start($excluded ? 'include' : 'exclude', $root, $row['file_key']); ?>
                        <button class="button" type="submit"><?php echo \esc_html($excluded ?
                            __('Remove exclusion', 'eidothea-image-optimizer') : __('Exclude this file', 'eidothea-image-optimizer')); ?></button>
                    </form>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if ($more) : ?><p><a href="<?php echo \esc_url(self::url(['root' => $root, 'after' => \end($files)['file_key']])); ?>"><?php \esc_html_e('Next files', 'eidothea-image-optimizer'); ?></a></p><?php endif; ?>
        <?php if ($after) : ?><p><a href="<?php echo \esc_url(self::url(['root' => $root])); ?>"><?php \esc_html_e('First files', 'eidothea-image-optimizer'); ?></a></p><?php endif; ?>
        <?php
    }
}
