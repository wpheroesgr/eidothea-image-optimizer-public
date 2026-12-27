<?php
namespace WPHeroes\Eidothea;
\defined('ABSPATH') || exit;

/** Deliberately limited to server-rendered, quoted inline style attributes. */
class Background_Delivery
{
    public function filter_page(string $html, callable $variant): string
    {
        $result = \preg_replace_callback(
            '~<!--.*?-->|<(script|style|textarea|noscript|template|svg)\b.*?</\1\s*>|<[a-z][a-z0-9:-]*\b(?:[^>"\']++|"[^"]*"|\'[^\']*\')*>~is',
            function (array $m) use ($variant): string {
                if (isset($m[1]) && '' !== $m[1] || 0 === \strpos($m[0], '<!--')) { return $m[0]; }
                $tag = \preg_replace_callback('~(\s[^\s=<>]+\s*=\s*)(["\'])(.*?)\2~is', function (array $a) use ($variant): string {
                    if (!\preg_match('/^\sstyle\s*=/i', $a[1])) { return $a[0]; }
                    $css = \html_entity_decode($a[3], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $changed = $this->style($css, $variant);
                    return $css === $changed ? $a[0] : $a[1] . $a[2] . \htmlspecialchars($changed, ENT_QUOTES, 'UTF-8') . $a[2];
                }, $m[0]);
                return \is_string($tag) ? $tag : $m[0];
            }, $html
        );
        return \is_string($result) ? $result : $html;
    }

    /** Split only at declaration boundaries; quoted semicolons and nested functions stay intact. */
    public static function declarations(string $css): array
    {
        $parts = []; $start = 0; $depth = 0; $quote = '';
        for ($i = 0, $n = \strlen($css); $i < $n; ++$i) {
            $c = $css[$i];
            if ('\\' === $c) { ++$i; continue; }
            if ('' !== $quote) { if ($c === $quote) { $quote = ''; } continue; }
            if ('"' === $c || "'" === $c) { $quote = $c; }
            elseif ('(' === $c) { ++$depth; }
            elseif (')' === $c) { if (--$depth < 0) { return []; } }
            elseif (';' === $c && 0 === $depth) { $parts[] = \substr($css, $start, $i - $start); $start = $i + 1; }
        }
        if ('' !== $quote || 0 !== $depth) { return []; }
        $parts[] = \substr($css, $start);
        return $parts;
    }

    public function style(string $css, callable $variant): string
    {
        // Avoid nested image-set(), CSS comments, escapes in property names and custom functions.
        if (\preg_match('~image-set\s*\(|/\*|var\s*\(|cross-fade\s*\(~i', $css)) { return $css; }
        $parts = self::declarations($css);
        if ([] === $parts) { return $css; }
        $output = [];
        foreach ($parts as $part) {
            $output[] = $part;
            if (!\preg_match('~^\s*background-image\s*:(.*)$~is', $part, $match)) { continue; }
            $found = false;
            $value = (string) \preg_replace_callback('~url\(\s*(?:"((?:\\\\.|[^"\\\\])*)"|\'((?:\\\\.|[^\'\\\\])*)\'|((?:\\\\.|[^\s()"\'\\\\])+))\s*\)~is', function (array $m) use ($variant, &$found): string {
                $raw = $m[1] ?? '';
                if ('' === $raw) { $raw = $m[2] ?? ''; }
                if ('' === $raw) { $raw = $m[3] ?? ''; }
                $url = (string) \preg_replace_callback('~\\\\(?:([0-9a-f]{1,6})\s?|([^\r\n]))~i', static function (array $e): string {
                    return '' !== $e[1] ? \html_entity_decode('&#x'.$e[1].';', ENT_QUOTES, 'UTF-8') : $e[2];
                }, $raw);
                $choices = [];
                $bytes = [];
                foreach (['avif', 'webp'] as $format) {
                    if (!Settings::is_enabled('enable_'.$format)) { continue; }
                    $size = 0;
                    $modern = $variant($url, $format, $size);
                    if ('' !== $modern) {
                        $bytes[$format] = $size;
                        $choices[$format] = self::css_url($modern).' type("image/'.$format.'")';
                    }
                }
                if ([] === $choices) { return $m[0]; }
                $found = true;
                if (Settings::is_enabled('efficient_formats') && !\in_array(0, $bytes, true)) {
                    \asort($bytes, SORT_NUMERIC);
                    $choices = \array_replace($bytes, $choices);
                }
                $choices[] = self::css_url($url); // Untyped original works for every supported source format.
                return 'image-set('.\implode(', ', $choices).')';
            }, $match[1]);
            if ($found) { $output[] = 'background-image:'.$value; }
        }
        return \implode(';', $output);
    }

    private static function css_url(string $url): string
    {
        return 'url("'.\str_replace(["\\", '"', "\r", "\n", "\f", '<'], ['\\\\', '\\"', '\\d ', '\\a ', '\\c ', '\\3c '], $url).'")';
    }
}
