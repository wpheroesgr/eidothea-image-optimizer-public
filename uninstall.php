<?php
/**
 * Removes settings and scheduled work. Optimized images, sidecars and original
 * backups stay on disk, and so does the rule that keeps backups private: deleting a plugin must never destroy someone's photos.
 */

namespace WPHeroes\Eidothea;

\defined('WP_UNINSTALL_PLUGIN') || exit;

// Keep shared data available for a rollback to the older installation.
if (\is_file(WP_PLUGIN_DIR . '/helios-images/helios-images.php') || \is_file(WP_PLUGIN_DIR . '/kirke-image-optimizer/kirke-image-optimizer.php')) {
    return;
}

function uninstall_site(): void
{
    // External folder roots, journal and private originals are retained so reinstall can recover existing files.
    foreach (['helios_images_settings', 'helios_images_bulk_state', 'helios_images_bulk_queue', 'helios_images_bulk_pause', 'helios_images_capabilities', 'helios_images_backup_access', 'helios_images_rules_version'] as $option) {
        delete_option($option);
    }
    global $wpdb;
    foreach (['helios_library_images', 'helios_library_files', 'helios_library_events'] as $suffix) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Uninstall only the plugin-owned rebuildable indexes and audit table.
        $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . $suffix));
    }
    delete_option('helios_images_library_scan');
    delete_option('helios_images_library_schema');
    delete_post_meta_by_key('_helios_library_delivery_sample');
    delete_post_meta_by_key('_helios_migration_skip');
    wp_unschedule_hook('helios_images_trim_history');
    wp_unschedule_hook('helios_images_bulk_tick');
    wp_unschedule_hook('helios_images_bulk_watchdog');
    wp_unschedule_hook('helios_images_process_upload');
    wp_unschedule_hook('helios_images_index_downloads');
    delete_option('helios_images_download_index');
    delete_transient('helios_delivery_baseline_v1');
    foreach (['source', 'original', 'webp', 'avif', 'avif_webp'] as $field) {
        delete_post_meta_by_key('_helios_download_' . $field);
    }
    foreach (['_helios_variants', '_helios_profile', '_helios_source_bytes', '_helios_saved_bytes', '_helios_last_error', '_helios_attempts', '_helios_backup_bytes'] as $key) {
        delete_post_meta_by_key($key);
    }
}

if (is_multisite()) {
    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $helios_images_site) {
        switch_to_blog((int) $helios_images_site);
        uninstall_site();
        restore_current_blog();
    }
} else {
    uninstall_site();
}
