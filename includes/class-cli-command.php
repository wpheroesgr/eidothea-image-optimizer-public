<?php

namespace WPHeroes\Eidothea;

\defined('ABSPATH') || exit;

/** Optimize, restore and inspect images from the command line. */
class Cli_Command
{
    private Converter $converter;
    private Settings $settings;

    public function __construct(Converter $converter, Settings $settings)
    {
        $this->converter = $converter;
        $this->settings  = $settings;
    }

    /**
     * Optimize attachments.
     *
     * ## OPTIONS
     *
     * [<id>...]
     * : Attachment IDs.
     *
     * [--all]
     * : Every image that is new, failed or was processed with other settings.
     *
     * [--ids=<ids>]
     * : Comma-separated attachment IDs.
     *
     * [--status]
     * : Print status instead of optimizing.
     *
     * [--force]
     * : With --all, check every image again.
     *
     * [--ignore-window]
     * : Explicitly bypass queue window and pacing for this CLI run.
     *
     * ## EXAMPLES
     *
     *     wp helios optimize 12 34
     *     wp helios optimize --all
     *
     * @param array<int, string> $args
     * @param array<string, mixed> $assoc
     */
    public function optimize(array $args, array $assoc): void
    {
        if (isset($assoc['status'])) {
            $this->status($args);
            return;
        }
        if (isset($assoc['ids'])) {
            $args = \array_merge($args, \explode(',', (string) $assoc['ids']));
        }
        $all = ! empty($assoc['all']);
        $ids = $all ? $this->settings->find_attachment_ids(! empty($assoc['force'])) : \array_map('intval', $args);
        if (! $all && [] === $ids) {
            \WP_CLI::error('Give attachment IDs or --all.');
        }
        $totals = [];
        $progress = \WP_CLI\Utils\make_progress_bar('Optimizing', \count($ids));
        foreach ($ids as $id) {
            if ($all && empty($assoc['ignore-window']) && !Queue_Policy::status()['allowed']) {
                $progress->finish();
                \WP_CLI::warning('Deferred by queue policy until '.\wp_date('Y-m-d H:i:s',Queue_Policy::status()['next']).'. Run --all again then, use the background bulk queue, or explicitly pass --ignore-window.');
                return;
            }
            $this->converter->run_as_system(function () use ($id, $all): void {
                $all ? $this->converter->optimize_attachment($id) : $this->converter->reoptimize_attachment($id);
            });
            if ($all) Queue_Policy::finished((int)$id);
            $outcome = $this->converter->get_last_outcome();
            $totals[$outcome] = ($totals[$outcome] ?? 0) + 1;
            if (\in_array($outcome, ['failed', 'busy'], true)) {
                \WP_CLI::warning(\sprintf('#%d: %s', $id, $this->converter->get_last_reason_label()));
            }
            $progress->tick();
        }
        $progress->finish();
        if (! empty($totals['optimized']) || ! empty($totals['partial'])) {
            Page_Cache::request_purge();
        }
        $summary = [];
        foreach ($totals as $outcome => $count) {
            $summary[] = $count . ' ' . $outcome;
        }
        $message = [] === $summary ? 'Nothing to optimize.' : \implode(', ', $summary) . '.';
        if (! empty($totals['failed']) || ! empty($totals['busy'])) {
            \WP_CLI::error($message);
        }
        \WP_CLI::success($message);
    }

    /**
     * Update settings, e.g. wp helios settings set preset=maximum.
     *
     * ## OPTIONS
     *
     * <action>
     * : set
     *
     * <setting>...
     * : key=value pairs.
     */
    public function settings(array $args): void
    {
        if (\array_shift($args) !== 'set') {
            \WP_CLI::error('Use: wp helios settings set key=value');
        }
        $input = Settings::get_options();
        foreach ($args as $pair) {
            $parts = \explode('=', $pair, 2);
            if (\count($parts) !== 2 || ! \array_key_exists($parts[0], Settings::defaults())) {
                \WP_CLI::error('Unknown setting: ' . $pair);
            }
            $input[$parts[0]] = $parts[1];
        }
        \update_option(Settings::OPTION_NAME, $this->settings->sanitize_options($input));
        \WP_CLI::success('Settings saved.');
    }

    /**
     * Restore the exact original files.
     *
     * ## OPTIONS
     *
     * [<id>...]
     * : Attachment IDs.
     *
     * [--all]
     * : Every image with a Eidothea backup.
     *
     * [--yes]
     * : Skip the confirmation for --all.
     *
     * @param array<int, string> $args
     * @param array<string, mixed> $assoc
     */
    public function restore(array $args, array $assoc): void
    {
        $ids = \array_map('intval', $args);
        if (! empty($assoc['all'])) {
            \WP_CLI::confirm('Restore every optimized image to its original?', $assoc);
            $ids = \array_filter($this->settings->find_attachment_ids(true, false), [$this->converter, 'has_backup']);
        }
        if ([] === $ids) {
            \WP_CLI::error('Nothing to restore. Give attachment IDs or --all.');
        }
        $failed = 0;
        foreach ($ids as $id) {
            $ok = $this->converter->run_as_system(function () use ($id): bool {
                return $this->converter->restore_attachment($id);
            });
            if (! $ok) {
                $failed++;
                \WP_CLI::warning(\sprintf('#%d could not be restored.', $id));
            }
        }
        if ($failed > 0) {
            \WP_CLI::error(\sprintf('%d of %d failed.', $failed, \count($ids)));
        }
        \WP_CLI::success(\sprintf('Restored %d.', \count($ids)));
    }

    /**
     * Permanently delete original backups. Restore is impossible afterwards.
     *
     * ## OPTIONS
     *
     * [--older-than=<days>]
     * : Minimum backup age in days. Default 90.
     *
     * [--dry-run]
     * : Only show how much would be freed.
     *
     * [--yes]
     * : Skip the confirmation.
     *
     * @subcommand prune-backups
     * @param array<int, string> $args
     * @param array<string, mixed> $assoc
     */
    public function prune_backups(array $args, array $assoc): void
    {
        $days = \max(0, (int) ($assoc['older-than'] ?? 90));
        $dry = ! empty($assoc['dry-run']);
        if (! $dry) {
            \WP_CLI::confirm(\sprintf('Permanently delete backups older than %d days?', $days), $assoc);
        }
        $freed = 0;
        $after = 0;
        while ([] !== ($ids = $this->settings->find_backup_ids($after, 100))) {
            foreach ($ids as $id) {
                $freed += $this->converter->run_as_system(function () use ($id, $days, $dry): int {
                    return $this->converter->prune_backups($id, $days * DAY_IN_SECONDS, $dry);
                });
            }
            $after = (int) \end($ids);
        }
        \WP_CLI::success(\sprintf('%s %s.', $dry ? 'Would free' : 'Freed', \size_format($freed, 1) ?: '0 B'));
    }

    /**
     * Show totals, or the report of one attachment, as JSON.
     *
     * ## OPTIONS
     *
     * [<id>]
     * : Attachment ID.
     *
     * @param array<int, string> $args
     */
    public function status(array $args): void
    {
        $data = isset($args[0])
            ? $this->converter->get_attachment_report((int) $args[0])
            : ['server' => Converter::get_capabilities(), 'library' => $this->settings->get_media_counts()];
        \WP_CLI::line((string) \wp_json_encode($data, JSON_PRETTY_PRINT));
    }
}
