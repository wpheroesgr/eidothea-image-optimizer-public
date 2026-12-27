<?php
namespace WPHeroes\Eidothea;

\defined('ABSPATH') || exit;

/** WordPress 6.9+ diagnostics that return existing site records only. */
final class Abilities
{
    private const CATEGORY = 'helios-diagnostics';
    private const QUEUE_STATES = ['idle', 'running', 'paused', 'completed', 'completed-with-errors', 'error', 'unknown'];
    private const FORMAT_STATES = ['no_data', 'recorded', 'stale', 'different_runtime'];
    private const DELIVERY_STATES = ['no_data', 'unknown', 'original_only', 'sample_passed', 'unsafe', 'observed', 'partial', 'unavailable'];

    public static function register(): void
    {
        if (!\function_exists('wp_register_ability') || !\function_exists('wp_register_ability_category')) return;
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core Abilities API lifecycle.
        \add_action('wp_abilities_api_categories_init', [self::class, 'category']);
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core Abilities API lifecycle.
        \add_action('wp_abilities_api_init', [self::class, 'abilities']);
    }

    public static function category(): void
    {
        \wp_register_ability_category(self::CATEGORY, [
            'label' => __('Eidothea diagnostics', 'eidothea-image-optimizer'),
            'description' => __('Read saved image optimization and delivery diagnostics for this site.', 'eidothea-image-optimizer'),
        ]);
    }

    public static function permitted(): bool
    {
        return \current_user_can('manage_options');
    }

    public static function abilities(): void
    {
        require_once __DIR__ . '/class-diagnostic-ability.php';
        $count = ['type'=>'integer', 'minimum'=>0];
        $date = ['type'=>['integer', 'null'], 'minimum'=>1, 'description'=>__('Unix timestamp in seconds, when available.', 'eidothea-image-optimizer')];
        $format = ['type'=>['boolean', 'null'], 'description'=>__('Result of the recorded encoder check. Null means no evidence was recorded.', 'eidothea-image-optimizer')];

        self::add('queue-status', __('Eidothea queue status', 'eidothea-image-optimizer'),
            __('Read the last saved optimization queue status and counts.', 'eidothea-image-optimizer'), [self::class, 'queue'], [
                'status'=>['type'=>'string', 'enum'=>self::QUEUE_STATES],
                'total'=>$count, 'processed'=>$count, 'optimized'=>$count, 'skipped'=>$count, 'errors'=>$count,
            ]);

        self::add('image-format-support', __('Eidothea image format support', 'eidothea-image-optimizer'),
            __('Read the last recorded results for WebP and AVIF encoders, with their freshness and runtime status.', 'eidothea-image-optimizer'), [Converter::class, 'recorded_capabilities'], [
                'status'=>['type'=>'string', 'enum'=>self::FORMAT_STATES],
                'checked_at'=>$date,
                'webp'=>$format, 'avif'=>$format, 'imagick_webp'=>$format, 'imagick_avif'=>$format,
            ]);

        self::add('delivery-sample-status', __('Eidothea delivery sample status', 'eidothea-image-optimizer'),
            __('Read the latest recorded homepage check or your own selected-page audit. Returns only a status summary.', 'eidothea-image-optimizer'), [self::class, 'delivery'], [
                'source'=>['type'=>'string', 'enum'=>['none', 'homepage_http', 'page_audit']],
                'status'=>['type'=>'string', 'enum'=>self::DELIVERY_STATES],
                'checked_at'=>$date, 'sampled_images'=>$count,
            ]);
    }

    private static function add(string $name, string $label, string $description, callable $execute, array $properties): void
    {
        \wp_register_ability('helios/' . $name, [
            'label'=>$label,
            'description'=>$description,
            'category'=>self::CATEGORY,
            'ability_class'=>Diagnostic_Ability::class,
            'input_schema'=>['type'=>'object', 'additionalProperties'=>false, 'default'=>[]],
            'output_schema'=>[
                'type'=>'object', 'additionalProperties'=>false,
                'properties'=>$properties, 'required'=>\array_keys($properties),
            ],
            'permission_callback'=>[self::class, 'permitted'],
            'execute_callback'=>$execute,
            'meta'=>[
                'show_in_rest'=>true,
                'mcp'=>['public'=>true, 'type'=>'tool'],
                'annotations'=>['readonly'=>true, 'destructive'=>false, 'idempotent'=>true],
            ],
        ]);
    }

    public static function queue(): array
    {
        $state = Settings::stored_bulk_state();
        $status = $state['status'] ?? 'idle';
        return [
            'status'=>\in_array($status, self::QUEUE_STATES, true) ? $status : 'unknown',
            'total'=>\max(0, (int) ($state['total'] ?? 0)),
            'processed'=>\max(0, (int) ($state['processed'] ?? 0)),
            'optimized'=>\max(0, (int) ($state['success'] ?? 0)),
            'skipped'=>\max(0, (int) ($state['skipped'] ?? 0)),
            'errors'=>\max(0, (int) ($state['errors_total'] ?? 0)),
        ];
    }

    public static function delivery(): array
    {
        $summary = ['source'=>'none', 'status'=>'no_data', 'checked_at'=>null, 'sampled_images'=>0];
        $home = \get_transient(Delivery_Diagnostics::CACHE);
        $time = self::sample_time($home);
        if ($time > 0) {
            $status = $home['readiness'] ?? '';
            $summary = [
                'source'=>'homepage_http', 'checked_at'=>$time,
                'status'=>\in_array($status, ['unknown', 'original_only', 'sample_passed', 'unsafe'], true) ? $status : 'unknown',
                'sampled_images'=>\min(3, \count((array) ($home['samples'] ?? []))),
            ];
        }
        foreach ((array) \get_transient(Delivery_Audit::KEY . \get_current_user_id()) as $report) {
            $candidate = self::sample_time($report);
            if ($candidate <= $time) continue;
            $time = $candidate;
            $rows = \array_slice((array) ($report['rows'] ?? []), 0, Delivery_Audit::MAX_IMAGES);
            $observed = \count(\array_filter($rows, static function ($row): bool { return !empty($row['browser_url']); }));
            $views = (array) ($report['viewports'] ?? []);
            $fully_observed = \count($views) === 2;
            foreach ($views as $view) $fully_observed = $fully_observed && ('observed' === ($view['coverage'] ?? ''));
            $summary = [
                'source'=>'page_audit', 'checked_at'=>$time, 'sampled_images'=>$observed,
                'status'=>$observed === 0 ? 'unavailable' : ($fully_observed && $observed === \count($rows) ? 'observed' : 'partial'),
            ];
        }
        return $summary;
    }

    private static function sample_time($report): int
    {
        $time = \is_array($report) ? (int) ($report['time'] ?? 0) : 0;
        return $time > 0 && $time <= \time() ? $time : 0;
    }
}
