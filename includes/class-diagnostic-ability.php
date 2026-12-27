<?php
namespace WPHeroes\Eidothea;

\defined('ABSPATH') || exit;

/** Keep REST and compatible client discovery restricted even after the registry is cached. */
final class Diagnostic_Ability extends \WP_Ability
{
    public function get_meta(): array
    {
        $meta = parent::get_meta();
        if (!Abilities::permitted()) {
            $meta['show_in_rest'] = false;
            $meta['public'] = false;
            $meta['mcp']['public'] = false;
        }
        return $meta;
    }

    public function get_meta_item(string $key, $default_value = null)
    {
        $meta = $this->get_meta();
        return \array_key_exists($key, $meta) ? $meta[$key] : $default_value;
    }
}
