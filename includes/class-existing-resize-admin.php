<?php

namespace WPHeroes\Eidothea;

\defined('ABSPATH') || exit;

final class Existing_Resize_Admin
{
    private const LIMIT = 5;
    private const ACTION = 'helios_resize_existing';

    public static function register(): void
    {
        \add_action('admin_post_' . self::ACTION,[self::class,'handle']);
    }

    public static function selected(): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin page routing.
        return isset($_GET['resize_images']);
    }

    public static function url(array $ids): string
    {
        return \add_query_arg(['page'=>Settings::PAGE_SLUG,'resize_images'=>\implode(',',\array_slice($ids,0,self::LIMIT))],\admin_url('admin.php'));
    }

    private static function selection(string $input): array
    {
        if (\strlen($input) > 120 || !\preg_match('/^\d+(,\d+){0,4}$/D',$input)) return [];
        return \array_values(\array_filter(\wp_parse_id_list($input),[Existing_Resize::class,'permitted']));
    }

    private static function key(): string
    {
        return self::ACTION . '_' . \get_current_user_id();
    }

    private static function confirm(string $operation,int $id,string $revision=''): string
    {
        return self::ACTION . '_' . $operation . '_' . $id . '_' . $revision;
    }

    public static function handle(): void
    {
        if (!\current_user_can('manage_options')) \wp_die('', '', ['response'=>403]);
        if ('POST' !== \sanitize_text_field(\wp_unslash($_SERVER['REQUEST_METHOD'] ?? ''))) \wp_die('', '', ['response'=>405]);
        \check_admin_referer(self::ACTION);
        $op = isset($_POST['resize_operation']) ? \sanitize_key(\wp_unslash($_POST['resize_operation'])) : '';
        $ids = self::selection(isset($_POST['resize_ids']) ? \sanitize_text_field(\wp_unslash($_POST['resize_ids'])) : '');
        $resize = new Existing_Resize();
        if ('preview' === $op) {
            $edge = isset($_POST['long_edge']) ? \absint($_POST['long_edge']) : 0;
            \set_transient(self::key(),self::preview($resize,$ids,$edge),15 * MINUTE_IN_SECONDS);
        } elseif ('cancel' === $op) {
            \delete_transient(self::key());
        } elseif (\in_array($op,['apply','restore'],true)) {
            $id = isset($_POST['resize_attachment']) ? \absint($_POST['resize_attachment']) : 0;
            if (!\in_array($id,$ids,true)) \wp_die('', '', ['response'=>403]);
            $nonce = isset($_POST['resize_review']) ? \sanitize_text_field(\wp_unslash($_POST['resize_review'])) : '';
            $result = self::change($resize,$op,$id,$ids,$nonce);
            $message = \is_wp_error($result) ? $result->get_error_message() : ('apply' === $op
                ? __('Image resized. Its existing links are unchanged.', 'eidothea-image-optimizer')
                : __('The previous dimensions and image files were restored.', 'eidothea-image-optimizer'));
            \set_transient(self::key().'_message',$message,MINUTE_IN_SECONDS);
        } else {
            \wp_die('', '', ['response'=>400]);
        }
        \wp_safe_redirect(self::url($ids));
        exit;
    }

    private static function preview(Existing_Resize $resize,array $ids,int $edge): array
    {
        $rows = [];
        $sampled = false;
        foreach ($ids as $id) {
            $plan = $resize->inspect($id,$edge);
            if (\is_wp_error($plan)) {
                $rows[$id] = ['error'=>$plan->get_error_message()];
                continue;
            }
            $rows[$id] = \array_intersect_key($plan,\array_flip(['revision','width','height','before_width','before_height','bytes','estimate']));
            if (!$sampled) {
                $sampled = true;
                $sample = $resize->sample($id,$edge);
                if (\is_wp_error($sample)) $rows[$id]['sample_error'] = $sample->get_error_message();
                else $rows[$id]['sample'] = $sample;
            }
        }
        return ['ids'=>$ids,'edge'=>$edge,'rows'=>$rows];
    }

    private static function change(Existing_Resize $resize,string $op,int $id,array $ids,string $nonce)
    {
        if ('restore' === $op) {
            $marker = \get_post_meta($id,Replacement::RESIZE_MARKER,true);
            if (\wp_verify_nonce($nonce,self::confirm($op,$id,(string)($marker['id'] ?? '')))) return $resize->restore_resize($id);
        } else {
            $preview = \get_transient(self::key());
            $revision = $preview['rows'][$id]['revision'] ?? '';
            if ($revision && $ids === $preview['ids'] && \wp_verify_nonce($nonce,self::confirm($op,$id,$revision))) {
                $result = $resize->apply_resize($id,(int)$preview['edge'],$revision);
                if (!\is_wp_error($result)) {
                    unset($preview['rows'][$id]);
                    \set_transient(self::key(),$preview,15 * MINUTE_IN_SECONDS);
                }
                return $result;
            }
        }
        return new \WP_Error('expired',__('This confirmation expired. Open a new preview and review the image again.', 'eidothea-image-optimizer'));
    }

    private static function form(string $op,array $ids,int $id=0,string $revision=''): void
    {
        ?>
        <form method="post" class="helios-resize-action" action="<?php echo \esc_url(\admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="<?php echo \esc_attr(self::ACTION); ?>">
            <input type="hidden" name="resize_operation" value="<?php echo \esc_attr($op); ?>">
            <input type="hidden" name="resize_ids" value="<?php echo \esc_attr(\implode(',',$ids)); ?>">
            <input type="hidden" name="_wpnonce" value="<?php echo \esc_attr(\wp_create_nonce(self::ACTION)); ?>">
            <?php if ($id) : ?>
                <input type="hidden" name="resize_attachment" value="<?php echo (int) $id; ?>">
                <input type="hidden" name="resize_review" value="<?php echo \esc_attr(\wp_create_nonce(self::confirm($op,$id,$revision))); ?>">
            <?php endif; ?>
        <?php
    }

    public static function render(): void
    {
        if (!\current_user_can('manage_options')) return;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only selection; every operation uses a nonce-protected POST.
        $ids = self::selection(isset($_GET['resize_images']) ? \sanitize_text_field(\wp_unslash($_GET['resize_images'])) : '');
        $preview = \get_transient(self::key());
        $rows = ($preview['ids'] ?? null) === $ids ? $preview['rows'] : [];
        $message = \get_transient(self::key().'_message');
        \delete_transient(self::key().'_message');
        ?>
        <div class="wrap helios-admin helios-library helios-existing-resize">
            <h1><?php \esc_html_e('Resize existing images', 'eidothea-image-optimizer'); ?></h1>
            <p><a href="<?php echo \esc_url(\admin_url('upload.php?mode=list')); ?>"><?php \esc_html_e('Media Library', 'eidothea-image-optimizer'); ?></a></p>
            <?php if ($message) : ?><p role="status"><?php echo \esc_html($message); ?></p><?php endif; ?>
            <section class="helios-card">
                <h2><?php \esc_html_e('1. Choose a maximum long edge', 'eidothea-image-optimizer'); ?></h2>
                <p><?php \esc_html_e('Select up to five images in the Media Library. Eidothea checks how each image is used and keeps its existing URLs.', 'eidothea-image-optimizer'); ?></p>
                <?php if ($ids) : ?>
                    <?php self::form('preview',$ids); ?>
                        <label for="helios-resize-edge"><?php \esc_html_e('Maximum long edge (pixels)', 'eidothea-image-optimizer'); ?></label>
                        <input id="helios-resize-edge" required name="long_edge" type="number" min="320" max="4096" value="<?php echo (int) (($preview['ids'] ?? []) === $ids ? \max(320,\min(4096,$preview['edge'])) : 1600); ?>">
                        <button class="button button-secondary" type="submit"><?php \esc_html_e('Preview dimensions', 'eidothea-image-optimizer'); ?></button>
                    </form>
                <?php endif; ?>
            </section>
            <?php if ($ids) : ?>
            <section class="helios-card">
                <h2><?php \esc_html_e('2. Review and apply one image at a time', 'eidothea-image-optimizer'); ?></h2>
                <p><?php \esc_html_e('Check that the smaller image will still suit every place you use it. The sample measures one real file. Other savings are rough estimates.', 'eidothea-image-optimizer'); ?></p>
                <ul class="helios-resize-results">
                    <?php foreach ($ids as $id) : ?>
                        <li>
                            <strong><?php echo \esc_html(\get_the_title($id) ?: '#' . $id); ?></strong>
                            <?php self::row($id,$ids,$rows[$id] ?? []); ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <?php if ($rows) : ?>
                    <?php self::form('cancel',$ids); ?>
                        <button class="button" type="submit"><?php \esc_html_e('Cancel preview', 'eidothea-image-optimizer'); ?></button>
                    </form>
                <?php endif; ?>
            </section>
            <?php endif; ?>
        </div>
        <?php
    }

    private static function row(int $id,array $ids,array $row): void
    {
        if (\get_post_meta($id,Replacement::JOURNAL,true)) {
            echo '<p><a href="' . \esc_url(Replacement::url($id)) . '">' . \esc_html__('Recover image', 'eidothea-image-optimizer') . '</a></p>';
            return;
        }
        $marker = \get_post_meta($id,Replacement::RESIZE_MARKER,true);
        if (\is_array($marker) && !empty($marker['id'])) {
            self::form('restore',$ids,$id,$marker['id']);
            echo '<p><button type="submit" class="button">' . \esc_html__('Restore previous dimensions', 'eidothea-image-optimizer') . '</button></p></form>';
            return;
        }
        if (!$row) return;
        if (isset($row['error'])) {
            echo '<p>' . \esc_html($row['error']) . '</p>';
            return;
        }
        /* translators: 1: current width, 2: current height, 3: new width, 4: new height. */
        $geometry = \sprintf(__('%1$d × %2$d px → %3$d × %4$d px', 'eidothea-image-optimizer'),$row['before_width'],$row['before_height'],$row['width'],$row['height']);
        ?>
        <p><?php echo \esc_html($geometry); ?></p>
        <p><?php
            /* translators: %s: current file size. */
            echo \esc_html(\sprintf(__('Current file: %s.', 'eidothea-image-optimizer'),\size_format($row['bytes'],1)));
            echo ' ';
            if (isset($row['sample'])) {
                /* translators: %s: measured sample file size. */
                echo \esc_html(\sprintf(__('Measured sample: %s.', 'eidothea-image-optimizer'),\size_format($row['sample'],1)));
            } else {
                /* translators: %s: estimated future file size. */
                echo \esc_html(\sprintf(__('Estimated file: %s.', 'eidothea-image-optimizer'),\size_format($row['estimate'],1)));
            }
        ?></p>
        <?php if (isset($row['sample_error'])) : ?>
            <p><?php echo \esc_html($row['sample_error']); ?></p>
        <?php elseif (isset($row['sample']) && $row['sample'] >= $row['bytes']) : ?>
            <p><?php \esc_html_e('The sample saved no space. Choose a smaller long edge.', 'eidothea-image-optimizer'); ?></p>
        <?php else : ?>
            <?php self::form('apply',$ids,$id,$row['revision']); ?>
                <button class="button button-primary" type="submit"><?php \esc_html_e('Apply this resize', 'eidothea-image-optimizer'); ?></button>
            </form>
        <?php endif;
    }
}
