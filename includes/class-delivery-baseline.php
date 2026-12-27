<?php
namespace WPHeroes\Eidothea;

\defined('ABSPATH') || exit;

/** One expiring site-local reference set from the existing administrator audit. */
final class Delivery_Baseline
{
    private const KEY = 'helios_delivery_baseline_v1';
    private const DAYS = 30;

    public static function get(): array
    {
        $baseline = \get_transient(self::KEY);
        return \is_array($baseline) ? $baseline : [];
    }

    public static function save(array $run): bool
    {
        return \set_transient(self::KEY, [
            'time' => \time(),
            'client' => $run['client'],
            'pages' => $run['captured'],
        ], self::DAYS * DAY_IN_SECONDS);
    }

    public static function remove(): void
    {
        \delete_transient(self::KEY);
    }

    /** Persist only allowlisted observations needed for comparisons. */
    public static function capture(array $report): array
    {
        $views = [];
        foreach ($report['viewports'] as $width => $viewport) {
            $views[$width] = \array_intersect_key($viewport, \array_flip(['width', 'height', 'dpr', 'coverage']));
            $views[$width]['images'] = [];
        }
        $http = [];
        foreach ($report['rows'] as $row) {
            $url = $row['browser_url'];
            $width = $row['viewport'];
            if ('' === $url) {
                if ('observed' === $views[$width]['coverage']) $views[$width]['coverage'] = 'partial';
                continue;
            }
            $views[$width]['images'][] = [
                'url' => $url,
                'image' => $row['attachment'] > 0 ? 'attachment:' . $row['attachment'] : $row['browser_image'],
                'slot' => $row['browser_slot'],
                'kind' => $row['kind'],
                'format' => $row['browser_format'],
                'format_source' => $row['browser_format_source'],
                'bytes' => $row['browser_encoded_bytes'],
            ];
            $probe = $row['http'];
            if (!isset($http[$url])) {
                $http[$url] = [
                    'state' => $probe['state'],
                    'format' => $probe['format'] ?? '',
                    'bytes' => 'sample_verified' === $probe['state'] ? ($probe['body_bytes'] ?? null) : null,
                    'disk_match' => $probe['matches_current_disk'] ?? null,
                ];
            }
        }
        return ['viewports' => $views, 'http' => $http];
    }

    /** Match unique logical images first, then unique explicitly named elements. */
    public static function pairs(array $before, array $after): array
    {
        $pairs = [];
        foreach (['image', 'slot'] as $key) {
            // Index the complete samples so a duplicate stays ambiguous after matching.
            $old = self::group($before, $key);
            $new = self::group($after, $key);
            foreach ($old as $identity => $indexes) {
                if (1 !== \count($indexes) || 1 !== \count($new[$identity] ?? [])) continue;
                $left = $indexes[0];
                $right = $new[$identity][0];
                if (isset($pairs[$left]) || \in_array($right, $pairs, true)) continue;
                $pairs[$left] = $right;
            }
        }
        return $pairs;
    }

    private static function group(array $images, string $key): array
    {
        $groups = [];
        foreach ($images as $i => $image) {
            if ('' !== $image[$key]) $groups[$image['kind'] . '|' . $image[$key]][] = $i;
        }
        return $groups;
    }

    public static function comparable(array $a, array $b, bool $same_browser): bool
    {
        return $same_browser && !empty($a['height']) && !empty($a['dpr'])
            && $a['coverage'] !== 'unavailable' && $b['coverage'] !== 'unavailable'
            && $a['width'] === $b['width'] && $a['height'] === $b['height'] && $a['dpr'] === $b['dpr'];
    }

    public static function fallback(array $before, array $after): bool
    {
        return \in_array($before['format'], ['avif', 'webp'], true)
            && \in_array($after['format'], ['jpeg', 'png', 'gif'], true)
            && ('timing' === $after['format_source'] || $before['url'] !== $after['url']);
    }

    public static function summary(array $baseline): string
    {
        if (!$baseline) return \esc_html__('No delivery baseline saved.', 'eidothea-image-optimizer');
        /* translators: %s: date and time a delivery baseline was saved. */
        $heading = \sprintf(__('Baseline saved %s', 'eidothea-image-optimizer'), \wp_date('Y-m-d H:i', $baseline['time']));
        $html = '<strong>' . \esc_html($heading) . '</strong><ul class="ul-disc">';
        foreach (\array_keys($baseline['pages']) as $url) $html .= '<li><code>' . \esc_html($url) . '</code></li>';
        return $html . '</ul>';
    }

    public static function comparison(string $page, array $before, array $after, bool $same_browser): string
    {
        $html = '<details class="helios-baseline-result" open><summary><code>' . \esc_html($page) . '</code></summary>';
        $html .= '<h4>' . \esc_html__('Signed-in browser comparison', 'eidothea-image-optimizer') . '</h4>';
        foreach ([390, 1366] as $width) {
            $a = $before['viewports'][$width] ?? [];
            $b = $after['viewports'][$width] ?? [];
            $height = $b['height'] ?? $a['height'] ?? 0;
            /* translators: 1: sample viewport width; 2: sample viewport height, both in CSS pixels. */
            $label = \sprintf($width === 390 ? __('Mobile · %1$d × %2$d px', 'eidothea-image-optimizer') : __('Desktop · %1$d × %2$d px', 'eidothea-image-optimizer'), $width, $height);
            $html .= '<h5>' . \esc_html($label) . '</h5>';
            if (!$a || !$b || 'unavailable' === $a['coverage'] || 'unavailable' === $b['coverage']) {
                $html .= '<p>' . \esc_html__('Browser evidence unavailable in one or both checks.', 'eidothea-image-optimizer') . '</p>';
                continue;
            }
            if (!self::comparable($a, $b, $same_browser)) {
                $html .= '<p>' . \esc_html__('Browser or viewport settings differ. Browser results are not comparable.', 'eidothea-image-optimizer') . '</p>';
                continue;
            }
            if ('partial' === $a['coverage'] || 'partial' === $b['coverage']) {
                $html .= '<p>' . \esc_html__('Partial sample. Some images were outside the scope or did not finish loading.', 'eidothea-image-optimizer') . '</p>';
            }
            $html .= self::images_html($a['images'], $b['images']);
        }
        return $html . self::http_html($before['http'], $after['http']) . '</details>';
    }

    private static function images_html(array $before, array $after): string
    {
        $pairs = self::pairs($before, $after);
        $html = $pairs ? '<ul class="helios-baseline-images">' : '';
        foreach ($pairs as $left => $right) {
            $a = $before[$left];
            $b = $after[$right];
            $html .= '<li><div><strong>' . \esc_html__('Baseline', 'eidothea-image-optimizer') . '</strong> ' . self::image_html($a) .
                '</div><div><strong>' . \esc_html__('Recheck', 'eidothea-image-optimizer') . '</strong> ' . self::image_html($b) . '</div>';
            if ($a['url'] !== $b['url']) $html .= '<p>' . \esc_html__('Selected URL changed.', 'eidothea-image-optimizer') . '</p>';
            if (self::fallback($a, $b)) {
                $html .= '<p><strong>' . \esc_html('timing' === $b['format_source']
                    ? __('Now falls back to an original format.', 'eidothea-image-optimizer')
                    : __('Now selects the original URL. Response format is inferred from the URL.', 'eidothea-image-optimizer')) . '</strong></p>';
            }
            $html .= '<p>' . \esc_html(self::delta($a['bytes'], $b['bytes'])) . '</p></li>';
        }
        if ($pairs) $html .= '</ul>';
        $old = \array_diff_key($before, $pairs);
        $new = \array_diff_key($after, \array_flip($pairs));
        if (!$pairs) $html .= '<p>' . \esc_html__('No images could be matched across these samples.', 'eidothea-image-optimizer') . '</p>';
        if ($old || $new) {
            $html .= '<details><summary>' . \esc_html__('Unmatched image observations', 'eidothea-image-optimizer') . '</summary>';
            foreach ([__('Baseline only', 'eidothea-image-optimizer') => $old, __('Recheck only', 'eidothea-image-optimizer') => $new] as $label => $images) {
                if (!$images) continue;
                $html .= '<p><strong>' . \esc_html($label) . '</strong></p><ul>';
                foreach ($images as $image) $html .= '<li>' . self::image_html($image) . '</li>';
                $html .= '</ul>';
            }
            $html .= '</details>';
        }
        return $html;
    }

    private static function image_html(array $image): string
    {
        $format = $image['format'] ? \strtoupper($image['format']) : __('Unknown format', 'eidothea-image-optimizer');
        if ('url' === $image['format_source']) {
            /* translators: %s: image format suggested by the observed URL, such as WEBP. */
            $format = \sprintf(__('%s from URL', 'eidothea-image-optimizer'), $format);
        }
        $bytes = $image['bytes'] === null ? __('Size unavailable', 'eidothea-image-optimizer') : \size_format($image['bytes'], 1);
        return '<span><code>' . \esc_html($image['url']) . '</code> (' . \esc_html($format . ' · ' . $bytes) . ')</span>';
    }

    private static function delta(?int $before, ?int $after): string
    {
        if ($before === null || $after === null) return __('Comparable byte change unavailable.', 'eidothea-image-optimizer');
        $difference = $after - $before;
        if (!$difference) return __('Observed file size did not change.', 'eidothea-image-optimizer');
        /* translators: %s: amount of image body data by which the new sample is larger or smaller. */
        $template = $difference > 0 ? __('Observed file is %s larger.', 'eidothea-image-optimizer') : __('Observed file is %s smaller.', 'eidothea-image-optimizer');
        return \sprintf($template, \size_format(\abs($difference), 1));
    }

    private static function http_html(array $before, array $after): string
    {
        $html = '<details><summary>' . \esc_html__('Separate anonymous HTTP probes', 'eidothea-image-optimizer') . '</summary>';
        foreach ([__('Baseline probes', 'eidothea-image-optimizer') => $before, __('Recheck probes', 'eidothea-image-optimizer') => $after] as $label => $probes) {
            $html .= '<h5>' . \esc_html($label) . '</h5>';
            if (!$probes) $html .= '<p>' . \esc_html__('No public probe evidence.', 'eidothea-image-optimizer') . '</p>';
            foreach ($probes as $url => $probe) {
                $state = [
                    'sample_verified' => __('Sample verified', 'eidothea-image-optimizer'),
                    'unverified' => __('Unverified', 'eidothea-image-optimizer'),
                    'unavailable' => __('Unavailable', 'eidothea-image-optimizer'),
                    'untested' => __('Untested', 'eidothea-image-optimizer'),
                ][$probe['state']];
                $result = $probe['bytes'] === null ? $state : $state . ' · ' . \strtoupper($probe['format']) . ' · ' . \size_format($probe['bytes'], 1);
                if (false === $probe['disk_match']) $result .= ' · ' . __('Response differs from disk. It may be cached or served in another format.', 'eidothea-image-optimizer');
                $html .= '<p><code>' . \esc_html($url) . '</code><br>' . \esc_html($result) . '</p>';
            }
        }
        return $html . '</details>';
    }
}
