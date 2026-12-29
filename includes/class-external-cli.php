<?php

namespace WPHeroes\Eidothea;

\defined('ABSPATH') || exit;

/** Review and operate on explicitly allowed folders. Use an administrator with --user. */
final class External_CLI
{
    private static function authorize(): void
    {
        if (!External_Inventory::available()) {
            \WP_CLI::error('External folder optimization is available on single-site WordPress.');
        }
        if (!\current_user_can('manage_options')) {
            \WP_CLI::error('Specify a WordPress administrator with --user.');
        }
    }

    /** List the configured folder identifiers and paths. */
    public function roots(): void
    {
        self::authorize();
        $rows = [];
        foreach (External_Inventory::roots() as $key => $path) {
            $rows[] = ['root' => $key, 'path' => $path];
        }
        \WP_CLI\Utils\format_items('table', $rows, ['root', 'path']);
    }

    /**
     * Scan a bounded batch and show the inventory. No images are changed.
     *
     * ## OPTIONS
     *
     * <root>
     * : A root identifier from wp helios folders roots.
     *
     * [--restart]
     * : Start a fresh inventory.
     *
     * [--after=<file>]
     * : Show entries after this file identifier.
     */
    public function preview(array $args, array $assoc): void
    {
        self::authorize();
        $root = (string) ($args[0] ?? '');
        $state = External_Inventory::scan($root, isset($assoc['restart']));
        if (!$state) {
            \WP_CLI::error('The root is unavailable or the inventory is busy.');
        }
        $rows = External_Inventory::list_files($root, (string) ($assoc['after'] ?? ''));
        \WP_CLI\Utils\format_items('table', \array_slice($rows, 0, External_Inventory::page_size()), ['file_key', 'relative_path', 'byte_count', 'published', 'pending']);
        if (!$state['complete']) {
            \WP_CLI::log('Scan paused at the batch limit. Run preview again for the next batch.');
        }
        if ($state['limited']) {
            \WP_CLI::warning('A scan limit was reached. Review a smaller allowed folder if needed.');
        }
    }

    /**
     * Optimize one file identified in the preview.
     *
     * ## OPTIONS
     *
     * <file>
     * : A preview file identifier.
     */
    public function optimize(array $args): void
    {
        self::operate('optimize', $args);
    }

    /**
     * Restore the verified original of one file.
     *
     * ## OPTIONS
     *
     * <file>
     * : A preview file identifier.
     */
    public function restore(array $args): void
    {
        self::operate('restore', $args);
    }

    /**
     * Reconcile one interrupted operation.
     *
     * ## OPTIONS
     *
     * <file>
     * : A pending file identifier.
     */
    public function recover(array $args): void
    {
        self::operate('recover', $args);
    }

    private static function operate(string $operation, array $args): void
    {
        self::authorize();
        $result = External_Files::change($operation, (string) ($args[0] ?? ''));
        $message = External_Admin::label($result) ?: $result;
        if (!\in_array($result, ['optimized', 'restored', 'recovered', 'current', 'no_gain'], true)) {
            \WP_CLI::error($message);
        }
        \WP_CLI::success($message);
    }
}
