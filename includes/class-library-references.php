<?php

namespace WPHeroes\Eidothea;

\defined('ABSPATH') || exit;

/** A deliberately bounded search for positive WordPress usage clues. */
final class Library_References
{
    private const LIMIT = 150;
    private const TEXT_LIMIT = 16384;

    /**
     * Target the selected image, including WordPress product associations and
     * declared full-size links. Unknown builder usage is a reason to hold.
     */
    public static function resize_usage(int $id, string $relative): array
    {
        global $wpdb;
        $parent = (int) \wp_get_post_parent_id($id);
        $types = ['product', 'product_variation'];
        if (\in_array(\get_post_type($parent), $types, true)) {
            return ['risk' => 'commerce', 'pages' => []];
        }
        // phpcs:disable WordPress.DB.DirectDatabaseQuery -- Look for positive evidence by attachment ID and cap matched content rows, before any file is staged.
        $product = $wpdb->get_var($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id=p.ID
             WHERE p.post_type IN ('product','product_variation') AND p.post_status NOT IN ('trash','auto-draft')
               AND ((m.meta_key='_thumbnail_id' AND m.meta_value=%s)
                 OR (m.meta_key='_product_image_gallery' AND FIND_IN_SET(%s, REPLACE(m.meta_value,' ',''))>0)) LIMIT 1",
            (string) $id, (string) $id
        ));
        if ($wpdb->last_error || $product) {
            return ['risk' => $product ? 'commerce' : 'usage', 'pages' => []];
        }
        $shared = $wpdb->get_var($wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key='_wp_attached_file' AND meta_value=%s AND post_id<>%d LIMIT 1",
            $relative, $id
        ));
        if ($wpdb->last_error || $shared) {
            return ['risk' => 'usage', 'pages' => []];
        }
        $name = '%' . $wpdb->esc_like(\wp_basename($relative)) . '%';
        $encoded = '%' . $wpdb->esc_like(\rawurlencode(\wp_basename($relative))) . '%';
        $image_id = '%' . $wpdb->esc_like('wp-image-' . $id) . '%';
        $compact_id = '%' . $wpdb->esc_like('"id":' . $id) . '%';
        $spaced_id = '%' . $wpdb->esc_like('"id": ' . $id) . '%';
        $builder = $wpdb->get_var($wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key='_elementor_data'
             AND (meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s) LIMIT 1",
            $name, $encoded, $compact_id, $spaced_id
        ));
        if ($wpdb->last_error || $builder) {
            return ['risk' => 'usage', 'pages' => []];
        }
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT ID,post_type,LEFT(post_content,%d) AS content,LEFT(post_excerpt,2048) AS excerpt,
                    CHAR_LENGTH(post_content)>%d OR CHAR_LENGTH(post_excerpt)>2048 AS truncated
             FROM {$wpdb->posts} WHERE post_type NOT IN ('revision','attachment','nav_menu_item')
               AND post_status IN ('publish','private','draft','future','pending')
               AND (post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s
                    OR post_excerpt LIKE %s OR post_excerpt LIKE %s) ORDER BY ID DESC LIMIT 25",
            self::TEXT_LIMIT,self::TEXT_LIMIT,$name,$encoded,$image_id,$compact_id,$spaced_id,$name,$encoded
        ), ARRAY_A);
        // phpcs:enable
        if ($wpdb->last_error || \count($rows) >= 25) {
            return ['risk' => 'usage', 'pages' => []];
        }
        $pages = [];
        foreach ($rows as $row) {
            $content = $row['content'] . "\n" . $row['excerpt'];
            if ($row['truncated']) {
                return ['risk' => 'usage', 'pages' => []];
            }
            if (!self::content_matches($content,$id,[$relative])) {
                continue;
            }
            if (\in_array($row['post_type'],$types,true) || \preg_match('/lightbox|fancybox|photoswipe|zoom|wp:gallery|\[gallery\b/i',$content)
                || (false !== \strpos($content,'wp:image') && \wp_get_global_settings(['blocks','core/image','lightbox','enabled']))) {
                return ['risk' => 'zoom', 'pages' => []];
            }
            // A direct link to the original is commonly a gallery zoom or download.
            $tags = new \WP_HTML_Tag_Processor($content);
            while ($tags->next_tag('A')) {
                if (false !== \strpos(\rawurldecode((string) $tags->get_attribute('href')), $relative)) {
                    return ['risk' => 'zoom', 'pages' => []];
                }
            }
            $page_id = (int) $row['ID'];
            if ('publish' === \get_post_status($page_id) && !\post_password_required($page_id)) {
                $page = (string) \get_permalink($page_id);
                if (Page_Cache::public_url($page)) $pages[] = $page;
            }
        }
        return ['risk' => '', 'pages' => \array_values(\array_unique($pages))];
    }

    public static function inspect(int $id): array
    {
        $result = ['posts' => [], 'pages' => [], 'post_count' => 0, 'meta_count' => 0, 'limited' => false];
        if (!\current_user_can('manage_options') || !\current_user_can('edit_post', $id)) return $result;

        global $wpdb;
        $path = (string) \get_post_meta($id, '_wp_attached_file', true);
        $url = (string) \wp_parse_url((string) \wp_get_attachment_url($id), PHP_URL_PATH);
        $needles = \array_values(\array_filter([$url, $path]));
        $parent = (int) \wp_get_post_parent_id($id);
        if ($parent) $result['posts'][$parent][] = __('Attachment parent', 'eidothea-image-optimizer');
        foreach ((array) \get_option(Page_Cache::REFERENCES, []) as $page => $attachments) {
            if (\in_array($id, (array) $attachments, true) && Page_Cache::public_url($page)) $result['pages'][] = $page;
        }

        // phpcs:disable WordPress.DB.DirectDatabaseQuery -- Explicit bounded read of stored content and known builder/gallery fields; do not deserialize stored payloads.
        $posts = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT ID, LEFT(post_content, %d) AS content, LEFT(post_excerpt, 2048) AS excerpt,
                CHAR_LENGTH(post_content) > %d OR CHAR_LENGTH(post_excerpt) > 2048 AS truncated
             FROM {$wpdb->posts} WHERE post_status IN ('publish','private','draft','future','pending')
                AND post_type NOT IN ('revision','attachment','nav_menu_item')
             ORDER BY ID DESC LIMIT %d", self::TEXT_LIMIT, self::TEXT_LIMIT, self::LIMIT + 1
        ), ARRAY_A);
        $result['limited'] = (bool) $wpdb->last_error || \count($posts) > self::LIMIT;
        $meta = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT post_id, meta_key, LEFT(meta_value, %d) AS content, CHAR_LENGTH(meta_value) > %d AS truncated
             FROM {$wpdb->postmeta} WHERE meta_key IN (%s,%s,%s)
             ORDER BY meta_id DESC LIMIT %d", self::TEXT_LIMIT, self::TEXT_LIMIT,
            '_thumbnail_id', '_product_image_gallery', '_elementor_data', self::LIMIT + 1
        ), ARRAY_A);
        // phpcs:enable
        $result['limited'] = $result['limited'] || (bool) $wpdb->last_error || \count($meta) > self::LIMIT;

        foreach (\array_slice($posts, 0, self::LIMIT) as $row) {
            $result['post_count']++;
            $result['limited'] = $result['limited'] || (bool) $row['truncated'];
            if (self::content_matches($row['content'] . "\n" . $row['excerpt'], $id, $needles)) {
                $result['posts'][(int) $row['ID']][] = __('Stored content or inline CSS', 'eidothea-image-optimizer');
            }
        }
        foreach (\array_slice($meta, 0, self::LIMIT) as $row) {
            $result['meta_count']++;
            $result['limited'] = $result['limited'] || (bool) $row['truncated'];
            $match = false;
            $signal = '';
            if ('_thumbnail_id' === $row['meta_key']) {
                $match = (string) $id === $row['content'];
                $signal = __('Featured image', 'eidothea-image-optimizer');
            } elseif ('_product_image_gallery' === $row['meta_key']) {
                $match = \in_array((string) $id, \preg_split('/\s*,\s*/', $row['content']), true);
                $signal = __('Product gallery', 'eidothea-image-optimizer');
            } else {
                $match = self::content_matches($row['content'], $id, $needles)
                    || 1 === \preg_match('/"id"\s*:\s*"?'. $id . '"?(?=\s*[,}])/', $row['content']);
                $signal = __('Possible Elementor reference', 'eidothea-image-optimizer');
            }
            if ($match) $result['posts'][(int) $row['post_id']][] = $signal;
        }
        $result['posts'] = \array_map('array_unique', $result['posts']);
        return $result;
    }

    /** Literal same-library URLs and explicit WordPress image/gallery ID forms. */
    public static function content_matches(string $content, int $id, array $needles): bool
    {
        $content = \rawurldecode(\html_entity_decode(\str_replace(['\\/', '\\u002F'], '/', $content), ENT_QUOTES, 'UTF-8'));
        foreach ($needles as $needle) {
            if ($needle !== '' && 1 === \preg_match('~' . \preg_quote(\rawurldecode($needle), '~') . '(?![\w.%/-])~u', $content)) return true;
        }
        if (1 === \preg_match('/\bwp-image-' . $id . '(?![\w-])|<!--\s+wp:image\b[^>]{0,512}"id"\s*:\s*' . $id . '(?!\d)/i', $content)) return true;
        if (\preg_match_all('/\[gallery\b[^\]]{0,768}\bids=["\']([0-9,\s]+)["\']/i', $content, $matches)) {
            foreach ($matches[1] as $list) if (\in_array((string) $id, \preg_split('/\s*,\s*/', \trim($list)), true)) return true;
        }
        return false;
    }
}
