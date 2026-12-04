<?php

namespace WPHeroes\Helios;

\defined('ABSPATH') || exit;

/** A deliberately bounded search for positive WordPress usage clues. */
final class Library_References
{
    private const LIMIT = 150;
    private const TEXT_LIMIT = 16384;

    public static function inspect(int $id): array
    {
        $result = ['posts' => [], 'pages' => [], 'post_count' => 0, 'meta_count' => 0, 'limited' => false];
        if (!\current_user_can('manage_options') || !\current_user_can('edit_post', $id)) return $result;

        global $wpdb;
        $path = (string) \get_post_meta($id, '_wp_attached_file', true);
        $url = (string) \wp_parse_url((string) \wp_get_attachment_url($id), PHP_URL_PATH);
        $needles = \array_values(\array_filter([$url, $path]));
        $parent = (int) \wp_get_post_parent_id($id);
        if ($parent) $result['posts'][$parent][] = __('Attachment parent', 'helios-images');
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
                $result['posts'][(int) $row['ID']][] = __('Stored content or inline CSS', 'helios-images');
            }
        }
        foreach (\array_slice($meta, 0, self::LIMIT) as $row) {
            $result['meta_count']++;
            $result['limited'] = $result['limited'] || (bool) $row['truncated'];
            $match = false;
            $signal = '';
            if ('_thumbnail_id' === $row['meta_key']) {
                $match = (string) $id === $row['content'];
                $signal = __('Featured image', 'helios-images');
            } elseif ('_product_image_gallery' === $row['meta_key']) {
                $match = \in_array((string) $id, \preg_split('/\s*,\s*/', $row['content']), true);
                $signal = __('Product gallery', 'helios-images');
            } else {
                $match = self::content_matches($row['content'], $id, $needles)
                    || 1 === \preg_match('/"id"\s*:\s*"?'. $id . '"?(?=\s*[,}])/', $row['content']);
                $signal = __('Possible Elementor reference', 'helios-images');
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
