<?php

namespace WPHeroes\Eidothea;

\defined('ABSPATH') || exit;

/** Writes one explicitly approved file, with an original and journal stored outside the web filesystem. */
final class External_Files
{
    /** Results contain stable identifiers only. No path is accepted from a write request. */
    public static function change(string $operation, string $key): string
    {
        if (!\in_array($operation, ['optimize', 'restore', 'recover', 'exclude', 'include'], true)) {
            return 'invalid';
        }
        $result = External_Inventory::locked(static function () use ($operation, $key): string {
            return self::change_locked($operation, $key);
        });
        return $result ?? 'busy';
    }

    private static function change_locked(string $operation, string $key): string
    {
        $row = External_Inventory::file($key);
        $root = External_Inventory::roots()[$row['root_key'] ?? ''] ?? '';
        if (!$row || '' === $root) {
            return 'unavailable';
        }
        if (!External_Paths::writable_scope($root)) {
            return 'read_only';
        }
        $path = External_Paths::file($root, $row['relative_path']);
        $mime = External_Inventory::mime($path);
        $bytes = '' === $path ? 0 : \wp_filesize($path);
        if (!$mime || !$bytes || $bytes > External_Inventory::MAX_FILE_BYTES) {
            return 'unavailable';
        }
        if ('exclude' === $operation || 'include' === $operation) {
            return External_Inventory::set_excluded($key, 'exclude' === $operation);
        }
        if ('optimize' === $operation && External_Inventory::excluded($key)) {
            return 'excluded';
        }
        $hash = (string) \hash_file('sha256', $path);
        if ('' === $hash) {
            return 'unavailable';
        }
        if ($row['pending']) {
            $result = self::recover($row, $hash, $bytes);
            if ('' !== $result) {
                return $result;
            }
        }

        if ('recover' === $operation) {
            return 'recovered';
        }

        $expected = $row['published'] ?: $row['original'];
        if ($expected && !\hash_equals($expected, $hash)) {
            return 'changed';
        }

        if ('restore' === $operation) {
            if (!$row['original'] || !$row['published']) {
                return 'nothing_to_restore';
            }
            $original = External_Inventory::backup($key);
            if ('' === $original || !\hash_equals($row['original'], \hash('sha256', $original))) {
                return 'backup';
            }
            return self::stage($row, $root, $path, $mime, $hash, $operation, $original);
        }
        if ($row['published']) {
            return 'current';
        }
        $scan = External_Inventory::scan_state($row['root_key']);
        if (empty($scan['scan']) || $row['scan_key'] !== $scan['scan'] || !\hash_equals($row['observed'], $hash)) {
            return 'preview_required';
        }
        if (!Queue_Policy::status()['allowed']) {
            return 'deferred';
        }
        return self::stage($row, $root, $path, $mime, $hash, $operation, '');
    }

    /** Reconcile a killed PHP process without guessing who owns unexpected bytes. */
    private static function recover(array &$row, string $hash, int $bytes): string
    {
        if (\hash_equals($row['pending'], $hash)) {
            return self::finish($row, $hash, $bytes) ? 'recovered' : 'journal';
        }
        $prior = $row['published'] ?: $row['original'];
        if (!$prior || !\hash_equals($prior, $hash)) {
            return 'changed';
        }
        if (!External_Inventory::update($row['file_key'], ['pending' => '', 'pending_kind' => ''])) {
            return 'journal';
        }
        $row['pending'] = '';
        $row['pending_kind'] = '';
        return '';
    }

    private static function stage(array $row, string $root, string $path, string $mime, string $hash, string $operation, string $original): string
    {
        $dir = \dirname($path);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- The destination and parent must be writable for local atomic publication.
        if (!\is_writable($path) || !\is_writable($dir)) {
            return 'unavailable';
        }
        $space = @\disk_free_space($dir);
        if (false === $space || $space < 32 * 1048576) {
            return 'disk';
        }
        $entry = @\stat($path);
        $before = @\getimagesize($path);
        if (!$entry || !$before || ($before['mime'] ?? '') !== $mime) {
            return 'invalid';
        }
        $temp = Converter::temporary_for($path);
        if (false === $temp) {
            return 'disk';
        }
        try {
            if ('optimize' === $operation) {
                $reason = self::encode($path, $temp, $mime);
                if ('' !== $reason) {
                    return $reason;
                }
            } elseif (\strlen($original) !== \file_put_contents($temp, $original)) {
                return 'disk';
            }

            $size = \wp_filesize($temp);
            $image = @\getimagesize($temp);
            if (!$image || !$size || $size > External_Inventory::MAX_FILE_BYTES || $image[0] !== $before[0]
                || $image[1] !== $before[1] || ($image['mime'] ?? '') !== $mime) {
                return 'invalid';
            }
            if ('optimize' === $operation && $size >= (int) $entry['size'] * 0.98) {
                return 'no_gain';
            }
            if (!self::unchanged($root, $row['relative_path'], $path, $entry, $hash)) {
                return 'changed';
            }

            $backup = '';
            if (!$row['backup_bytes']) {
                $backup = (string) \file_get_contents($path, false, null, 0, External_Inventory::MAX_FILE_BYTES + 1);
                if (!\hash_equals($hash, \hash('sha256', $backup))) {
                    return 'changed';
                }
            }
            $originalHash = $row['original'] ?: $hash;
            $next = (string) \hash_file('sha256', $temp);
            if ('' === $next || ('restore' === $operation && !\hash_equals($originalHash, $next))) {
                return 'backup';
            }
            if (!External_Inventory::journal($row['file_key'], $backup, $originalHash, $next, $operation)) {
                return 'journal';
            }
            $verified = External_Inventory::backup($row['file_key']);
            if ('' === $verified || !\hash_equals($originalHash, \hash('sha256', $verified))) {
                return 'backup';
            }
            if (!self::unchanged($root, $row['relative_path'], $path, $entry, $hash)) {
                return 'changed';
            }
            if (!External_Paths::writable_scope($root) || !External_Inventory::owns_lock()) {
                return 'journal';
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod,WordPress.WP.AlternativeFunctions.rename_rename -- Same-directory atomic replacement after confirming the private backup and original inode.
            if (!\chmod($temp, (int) $entry['mode'] & 0666) || !\rename($temp, $path)) {
                return 'journal';
            }
            \clearstatcache(true, $path);
            if (!\hash_equals($next, (string) \hash_file('sha256', $path))) {
                return 'journal';
            }
            $row['pending_kind'] = $operation;
            $ok = self::finish($row, $next, $size);
            return $ok ? ('restore' === $operation ? 'restored' : 'optimized') : 'journal';
        } finally {
            if (\is_file($temp)) {
                \wp_delete_file($temp);
            }
        }
    }

    private static function unchanged(string $root, string $relative, string $path, array $entry, string $hash): bool
    {
        if (External_Paths::file($root, $relative) !== $path) {
            return false;
        }
        $now = @\stat($path);
        return $now && $now['ino'] === $entry['ino'] && $now['dev'] === $entry['dev'] && $now['size'] === $entry['size']
            && \hash_equals($hash, (string) \hash_file('sha256', $path));
    }

    private static function encode(string $file, string $temp, string $mime): string
    {
        $info = \wp_getimagesize($file);
        if (!$info || $info[0] * $info[1] > 12000000) {
            return 'invalid';
        }
        $imagick = !empty(Converter::get_capabilities()['imagick']);
        $reason = Encoder::unsupported_reason($file, $mime, $imagick);
        if ('' !== $reason) {
            return $reason;
        }
        $result = Worker::run(['op' => 'compress', 'source' => $file, 'target' => $temp, 'mime' => $mime,
            'options' => Settings::encoding(), 'imagick' => $imagick], Converter::time_limit());
        if (!\in_array($result['reason'], ['busy', 'worker_unavailable'], true)) {
            Queue_Policy::pace_next();
        }
        return $result['ok'] ? '' : ($result['reason'] ?: 'encoder');
    }

    private static function finish(array $row, string $hash, int $size): bool
    {
        $restored = 'restore' === $row['pending_kind'];
        $change = ['published' => $restored ? '' : $hash, 'observed' => $hash, 'byte_count' => $size, 'pending' => '', 'pending_kind' => ''];
        if ($restored) {
            // The original has been verified at its public path. No second stored copy is needed.
            $change += ['original' => '', 'backup' => null, 'backup_bytes' => 0];
        }
        $result = External_Inventory::update($row['file_key'], $change);
        $url = \content_url(\implode('/', \array_map('rawurlencode', \explode('/', $row['relative_path']))));
        Page_Cache::collect($url);
        return $result;
    }
}
