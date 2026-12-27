<?php

namespace WPHeroes\Eidothea;

\defined('ABSPATH') || exit;

/**
 * Pure file-level inspection and encoding. Never touches WordPress state and
 * never decides where output lives: callers stage, validate and commit files.
 */
class Encoder
{
    private const MAX_BYTES  = 67108864; // 64 MB.
    private const MAX_PIXELS = 50000000; // 50 MP.

    /** Normalised RMSE above which a palette PNG is considered visibly different. */
    private const PNG_LOSSY_LIMITS = ['balanced' => 0.0126, 'maximum' => 0.02, 'custom' => 0.0126];

    /**
     * Decide whether a file can be processed without losing anything visible.
     *
     * @return string Empty when supported, otherwise a stable reason code.
     */
    public static function unsupported_reason(string $file, string $mime, bool $imagick): string
    {
        $info = @\getimagesize($file);
        if (! $info || ($info['mime'] ?? '') !== $mime) {
            return 'invalid';
        }
        $bytes = (int) @\filesize($file);
        $pixels = $info[0] * $info[1];
        if ($bytes > self::MAX_BYTES || $pixels > self::MAX_PIXELS) {
            return 'too_large';
        }
        if (! self::memory_available($pixels, $bytes, $imagick)) {
            return 'memory';
        }
        if ('image/jpeg' === $mime && ($info['channels'] ?? 3) > 3) {
            return 'cmyk';
        }
        $data = \file_get_contents($file);
        if (false === $data) {
            return 'invalid';
        }
        if (('image/png' === $mime && false !== \strpos($data, 'acTL')) || ('image/webp' === $mime && false !== \strpos(\substr($data, 0, 64), 'ANIM'))) {
            return 'animated';
        }
        if ('image/gif' === $mime && ! self::static_gif($data)) {
            return 'animated'; // Animated or malformed GIF: never flatten it.
        }
        // GD drops colour profiles. That is harmless for sRGB and wrong for anything else.
        if (! $imagick && 'other' === self::profile_kind($data, $mime)) {
            return 'profile';
        }

        return '';
    }

    /** Classify a small pixel sample and encode a disposable same-format comparison. */
    public static function quality_sample(string $source, string $target, string $mime, array $presets, bool $imagick): array
    {
        if ('' !== self::unsupported_reason($source, $mime, $imagick)) return [];
        $pixels = [];
        if ($imagick) {
            $image = self::imagick_load($source, $mime);
            if ($image) {
                try {
                    $image->sampleImage(48, 48);
                    $pixels = $image->exportImagePixels(0, 0, 48, 48, 'RGBA', \Imagick::PIXEL_CHAR);
                } finally {
                    $image->clear();
                }
            }
        } elseif (\function_exists('imagecreatefromstring')) {
            $image = @\imagecreatefromstring((string) \file_get_contents($source));
            if ($image) {
                $sample = \imagecreatetruecolor(48, 48);
                \imagealphablending($sample, false);
                \imagecopyresized($sample, $image, 0, 0, 0, 0, 48, 48, \imagesx($image), \imagesy($image));
                for ($y = 0; $y < 48; $y++) {
                    for ($x = 0; $x < 48; $x++) {
                        $rgba = \imagecolorat($sample, $x, $y);
                        \array_push($pixels, ($rgba >> 16) & 255, ($rgba >> 8) & 255, $rgba & 255, 255 - 2 * (($rgba >> 24) & 127));
                    }
                }
            }
        }
        $trait = self::sample_trait($pixels);
        $preset = 'photo' === $trait ? 'balanced' : 'lossless';
        if (empty($presets[$preset]) || ! self::compress($source, $target, $mime, $presets[$preset], $imagick)) return [];
        if (\filesize($target) >= \filesize($source) * 0.98 && ! \copy($source, $target)) return [];
        return ['trait' => $trait, 'preset' => $preset];
    }

    private static function sample_trait(array $pixels): string
    {
        if (9216 !== \count($pixels)) return 'uncertain';
        $palette = [];
        $edges = ['flat' => 0, 'smooth' => 0, 'sharp' => 0];
        for ($i = 0; $i < 9216; $i += 4) {
            if ($pixels[$i + 3] < 250) return 'alpha';
            [$r, $g, $b] = [$pixels[$i], $pixels[$i + 1], $pixels[$i + 2]];
            $palette[(($r >> 4) << 8) | (($g >> 4) << 4) | ($b >> 4)] = true;
            if ($i % 192 === 0) continue;
            $distance = \max(\abs($r - $pixels[$i - 4]), \abs($g - $pixels[$i - 3]), \abs($b - $pixels[$i - 2]));
            $edges[$distance <= 3 ? 'flat' : ($distance >= 45 ? 'sharp' : 'smooth')]++;
        }
        if (\count($palette) < 24 || ($edges['flat'] > 1070 && $edges['sharp'] > 65)) return 'graphic';
        if (\count($palette) > 160 && $edges['smooth'] > 750) return 'photo';
        return 'uncertain';
    }

    /**
     * Re-encode in the same format.
     *
     * @param array<string, mixed> $options
     */
    public static function compress(string $source, string $target, string $mime, array $options, bool $imagick): bool
    {
        if ('image/gif' === $mime) {
            return \copy($source, $target); // Preserve palette, transparency and the original format.
        }
        // Keep EXIF-oriented originals byte-identical: replacing them would invalidate WP's
        // existing dimensions and sub-sizes. Modern copies are normalized below.
        if ('image/jpeg' === $mime && self::jpeg_orientation((string) \file_get_contents($source)) > 1) {
            return \copy($source, $target);
        }
        if ('image/jpeg' === $mime && ! empty($options['lossless'])) {
            return self::strip_jpeg($source, $target);
        }
        if ('image/webp' === $mime && ! empty($options['lossless'])) {
            return \copy($source, $target); // Re-encoding lossy WebP is never lossless.
        }
        if ($imagick && self::imagick_compress($source, $target, $mime, $options)) {
            return true;
        }
        if ('other' === self::profile_kind((string) \file_get_contents($source), $mime)) {
            return false;
        }

        return self::gd_write($source, $target, $mime, \substr($mime, 6), $options);
    }

    /** Normalize orientation for replacement staging or an uncropped responsive size. */
    public static function resize(string $source, string $target, string $mime, int $width, int $height, bool $imagick, string $outputMime = '', bool $fit = false): bool
    {
        $outputMime = $outputMime ?: $mime;
        $formats = ['image/jpeg'=>'JPEG','image/png'=>'PNG','image/webp'=>'WEBP','image/gif'=>'GIF','image/avif'=>'AVIF'];
        if (!isset($formats[$outputMime]) || $width<0 || $height<0 || $width*$height>50000000) return false;
        if (''!==self::unsupported_reason($source,$mime,$imagick)) return false;
        if ($imagick) {
            try {
                $image=self::imagick_load($source,$mime);
                if (!$image) return false;
                if ($width>0 && $height>0) {
                    if ($fit) {
                        if (!self::same_resize_ratio($image->getImageWidth(), $image->getImageHeight(), $width, $height)) return false;
                        $image->resizeImage($width, $height, \Imagick::FILTER_LANCZOS, 1);
                    } else {
                        $image->cropThumbnailImage($width, $height);
                    }
                }
                $blob=self::imagick_blob($image,$formats[$outputMime],90,['png:compression-level'=>'6']);
                return strlen($blob)===\file_put_contents($target,$blob);
            } catch (\Throwable $exception) {
                if ('other'===self::profile_kind((string)\file_get_contents($source),$mime)) return false;
            }
        }
        if ('other'===self::profile_kind((string)\file_get_contents($source),$mime)) return false;
        $image=@\imagecreatefromstring((string)\file_get_contents($source));
        if (!$image) return false;
        if ('image/jpeg'===$mime) $image=self::gd_orient($image,self::jpeg_orientation((string)\file_get_contents($source)));
        if ($width>0 && $height>0) {
            $ratio=\max($width/\imagesx($image),$height/\imagesy($image));
            $sw=$width/$ratio;$sh=$height/$ratio;
            if ($fit) {
                $sw = \imagesx($image);
                $sh = \imagesy($image);
                if (!self::same_resize_ratio($sw, $sh, $width, $height)) return false;
            }
            $resized=\imagecreatetruecolor($width,$height);
            \imagealphablending($resized,false);\imagesavealpha($resized,true);
            if (!\imagecopyresampled($resized,$image,0,0,(int)((\imagesx($image)-$sw)/2),(int)((\imagesy($image)-$sh)/2),$width,$height,(int)$sw,(int)$sh)) return false;
            $image=$resized;
        }
        \imagepalettetotruecolor($image);\imagealphablending($image,false);\imagesavealpha($image,true);
        switch($outputMime) {
            case 'image/jpeg': return \imagejpeg($image,$target,90);
            case 'image/png': return \imagepng($image,$target,6);
            case 'image/webp': return \function_exists('imagewebp') && \imagewebp($image,$target,90);
            case 'image/avif': return \function_exists('imageavif') && \imageavif($image,$target,60,6);
            case 'image/gif': return \imagegif($image,$target);
        }
        return false;
    }

    private static function same_resize_ratio(int $sourceWidth, int $sourceHeight, int $width, int $height): bool
    {
        return $sourceWidth >= $width && $sourceHeight >= $height && \abs($height - $width * $sourceHeight / $sourceWidth) <= 1;
    }

    /** A globally available GD codec may still be unsafe for a profiled source. */
    public static function variant_unsupported_reason(string $source, string $mime, string $format, bool $imagick): string
    {
        if ('other' === self::profile_kind((string) \file_get_contents($source), $mime)
            && (! $imagick || ! self::can_encode($format, true))) {
            return 'profile_variant';
        }

        return '';
    }

    /**
     * Encode a WebP or AVIF sibling.
     *
     * @param array<string, mixed> $options
     */
    public static function convert(string $source, string $target, string $mime, string $format, array $options, bool $imagick): bool
    {
        if ($imagick && self::imagick_convert($source, $target, $mime, $format, $options)) {
            return true;
        }
        if ('other' === self::profile_kind((string) \file_get_contents($source), $mime)) {
            return false;
        }

        return self::gd_write($source, $target, $mime, $format, $options);
    }

    /**
     * Encode a real image with transparency. Older ImageMagick and GD builds
     * list formats their libraries cannot actually write.
     */
    public static function can_encode(string $format, bool $imagickOnly = false): bool
    {
        $magic = 'avif' === $format ? 'ftypavif' : 'WEBP';
        if (\class_exists('\Imagick')) {
            try {
                $image = new \Imagick();
                $image->newImage(32, 32, new \ImagickPixel('rgba(200, 80, 20, 0.5)'));
                $blob = self::imagick_blob($image, \strtoupper($format), 60, []);
                if (false !== \strpos(\substr($blob, 0, 64), $magic)) {
                    return true;
                }
            } catch (\Throwable $exception) {
                unset($exception); // Fall through to GD.
            }
        }
        if ($imagickOnly) {
            return false; // GD cannot preserve arbitrary embedded colour profiles.
        }
        $writer = 'image' . $format;
        if (! \function_exists($writer) || ! \function_exists('imagecreatetruecolor')) {
            return false;
        }
        $image = \imagecreatetruecolor(32, 32);
        $level = \ob_get_level();
        \ob_start();
        try {
            $written = @$writer($image, null, 60);
        } catch (\Throwable $exception) {
            $written = false;
        }
        $blob = (string) \ob_get_clean();
        while (\ob_get_level() > $level) {
            \ob_end_clean();
        }

        return $written && false !== \strpos(\substr($blob, 0, 64), $magic);
    }

    /**
     * getimagesize() cannot read AVIF before PHP 8.1 and reports 0x0 in 8.1.
     *
     * @return array<string|int, mixed>|false
     */
    public static function image_info(string $file)
    {
        $head = (string) @\file_get_contents($file, false, null, 0, 8192);
        if ('ftyp' !== \substr($head, 4, 4) || 'avif' !== \substr($head, 8, 4)) {
            return @\getimagesize($file);
        }
        // "ispe" boxes hold the dimensions; grid tiles and alpha planes are never larger than the image.
        $width = 0;
        $height = 0;
        $at = 0;
        while (false !== ($at = \strpos($head, 'ispe', $at))) {
            $size = \strlen($head) >= $at + 16 ? \unpack('N2', \substr($head, $at + 8, 8)) : false;
            if ($size) {
                $width = \max($width, (int) $size[1]);
                $height = \max($height, (int) $size[2]);
            }
            $at += 4;
        }

        return $width > 0 && $height > 0 ? [$width, $height, 'mime' => 'image/avif'] : false;
    }

    /** Parse GIF blocks rather than mistaking compressed pixels for frame markers. */
    private static function static_gif(string $data): bool
    {
        $length = \strlen($data);
        if ($length < 14 || ! \in_array(\substr($data, 0, 6), ['GIF87a', 'GIF89a'], true)) {
            return false;
        }
        $packed = \ord($data[10]);
        $at = 13 + (($packed & 128) ? 3 * (1 << (($packed & 7) + 1)) : 0);
        $frames = 0;
        while ($at < $length) {
            $type = \ord($data[$at++]);
            if ($type === 59) {
                return $frames === 1;
            }
            if ($type === 44) {
                if (++$frames > 1 || $at + 9 > $length) {
                    return false;
                }
                $packed = \ord($data[$at + 8]);
                $at += 9 + (($packed & 128) ? 3 * (1 << (($packed & 7) + 1)) : 0);
                $at++; // LZW minimum code size.
            } elseif ($type === 33) {
                $at++; // Extension label, followed by sub-blocks.
            } else {
                return false;
            }
            do {
                if ($at >= $length) {
                    return false;
                }
                $size = \ord($data[$at++]);
                $at += $size;
            } while ($size > 0);
        }
        return false;
    }

    /** Logical dimensions after EXIF normalization. */
    public static function display_info(string $file)
    {
        $info = self::image_info($file);
        if ($info && 'image/jpeg' === ($info['mime'] ?? '') && self::jpeg_orientation((string) \file_get_contents($file)) >= 5) {
            [$info[0], $info[1]] = [$info[1], $info[0]];
        }
        return $info;
    }

    /** Classify an embedded ICC profile as none, srgb or other. */
    public static function profile_kind(string $data, string $mime): string
    {
        $profile = '';
        if ('image/jpeg' === $mime) {
            foreach (self::jpeg_segments($data) as $segment) {
                if (0xE2 === $segment['marker'] && 0 === \strpos($segment['payload'], "ICC_PROFILE\0")) {
                    $profile .= \substr($segment['payload'], 14);
                }
            }
        } elseif ('image/png' === $mime) {
            $profile = self::png_profile($data);
        } elseif ('image/webp' === $mime) {
            $at = \strpos(\substr($data, 0, 64), 'ICCP');
            if (false !== $at) {
                $size = \unpack('V', \substr($data, $at + 4, 4));
                $profile = \substr($data, $at + 8, $size ? (int) $size[1] : 0);
            }
        }
        if ('' === $profile) {
            return 'none';
        }

        return false !== \strpos(\str_replace("\0", '', $profile), 'sRGB') ? 'srgb' : 'other';
    }

    /**
     * Remove metadata without decoding pixels. Keeps JFIF, Adobe transform and
     * any non-sRGB colour profile, so the rendered image is bit-identical.
     */
    public static function strip_jpeg(string $source, string $target): bool
    {
        $data = \file_get_contents($source);
        if (false === $data || "\xFF\xD8" !== \substr($data, 0, 2)) {
            return false;
        }
        $segments = self::jpeg_segments($data);
        if ([] === $segments || 0xDA !== \end($segments)['marker']) {
            return false;
        }
        $keepProfile = 'other' === self::profile_kind($data, 'image/jpeg');
        $output = "\xFF\xD8";
        foreach ($segments as $segment) {
            $marker = $segment['marker'];
            if (0xDA === $marker) {
                $end = \strrpos($data, "\xFF\xD9");
                $output .= false === $end || $end < $segment['offset']
                    ? \substr($data, $segment['offset'])
                    : \substr($data, $segment['offset'], $end + 2 - $segment['offset']);
                break;
            }
            $isApp = $marker >= 0xE1 && $marker <= 0xEF;
            $isProfile = 0xE2 === $marker && 0 === \strpos($segment['payload'], "ICC_PROFILE\0");
            if (0xFE === $marker || ($isApp && 0xEE !== $marker && ! ($isProfile && $keepProfile))) {
                continue;
            }
            $output .= "\xFF" . \chr($marker) . \pack('n', \strlen($segment['payload']) + 2) . $segment['payload'];
        }

        return \strlen($output) === \file_put_contents($target, $output);
    }

    /**
     * Header segments up to and including start-of-scan.
     *
     * @return array<int, array{marker: int, payload: string, offset: int}>
     */
    private static function jpeg_segments(string $data): array
    {
        $segments = [];
        $length = \strlen($data);
        $at = 2;
        while ($at + 4 <= $length && "\xFF" === $data[$at]) {
            $marker = \ord($data[$at + 1]);
            if (0xFF === $marker) {
                $at++;
                continue;
            }
            $size = (\ord($data[$at + 2]) << 8) | \ord($data[$at + 3]);
            if ($size < 2 || $at + 2 + $size > $length) {
                return [];
            }
            $segments[] = ['marker' => $marker, 'payload' => \substr($data, $at + 4, $size - 2), 'offset' => $at];
            if (0xDA === $marker) {
                break;
            }
            $at += 2 + $size;
        }

        return $segments;
    }

    /** Read EXIF orientation directly so the exif extension is not required. */
    private static function jpeg_orientation(string $data): int
    {
        foreach (self::jpeg_segments($data) as $segment) {
            if (0xE1 !== $segment['marker'] || 0 !== \strpos($segment['payload'], "Exif\0\0")) {
                continue;
            }
            $tiff = \substr($segment['payload'], 6);
            $little = 'II' === \substr($tiff, 0, 2);
            $short = $little ? 'v' : 'n';
            $long = $little ? 'V' : 'N';
            if (\strlen($tiff) < 10) {
                return 1;
            }
            $offset = (int) \unpack($long, \substr($tiff, 4, 4))[1];
            if ($offset < 8 || $offset + 2 > \strlen($tiff)) {
                return 1;
            }
            $count = (int) \unpack($short, \substr($tiff, $offset, 2))[1];
            for ($i = 0; $i < $count; $i++) {
                $entry = \substr($tiff, $offset + 2 + $i * 12, 12);
                if (\strlen($entry) < 12) {
                    return 1;
                }
                if (0x112 === (int) \unpack($short, $entry)[1]) {
                    return (int) \unpack($short, \substr($entry, 8, 2))[1];
                }
            }
        }

        return 1;
    }

    private static function png_profile(string $data): string
    {
        $at = 8;
        while ($at + 12 <= \strlen($data)) {
            $size = (int) \unpack('N', \substr($data, $at, 4))[1];
            $type = \substr($data, $at + 4, 4);
            if ('IDAT' === $type) {
                break;
            }
            if ('iCCP' === $type) {
                $payload = \substr($data, $at + 8, $size);
                $split = \strpos($payload, "\0");
                if (false === $split) {
                    return 'invalid';
                }
                $profile = @\gzuncompress(\substr($payload, $split + 2));
                return false === $profile || '' === $profile ? 'invalid' : $profile;
            }
            $at += 12 + $size;
        }

        return '';
    }

    private static function memory_available(int $pixels, int $bytes, bool $imagick): bool
    {
        $limit = \trim((string) \ini_get('memory_limit'));
        if ('-1' === $limit || ! \preg_match('/^(\d+)([KMG]?)$/i', $limit, $match)) {
            return true;
        }
        $factor = ['' => 1, 'K' => 1024, 'M' => 1048576, 'G' => 1073741824];
        $available = (int) $match[1] * $factor[\strtoupper($match[2])] - \memory_get_usage(true);
        // Imagick keeps pixels outside the PHP heap; GD and its copies live inside it.
        $needed = $imagick ? $bytes * 3 : $pixels * 6 + $bytes * 2;

        return $needed < $available;
    }

    private static function imagick_load(string $source, string $mime): ?\Imagick
    {
        $image = new \Imagick($source);
        if (1 !== $image->getNumberImages()) {
            return null;
        }
        // PHP Imagick exposes autoOrient(), not autoOrientImage(). Use explicit
        // transforms so older builds and both EXIF byte orders behave identically.
        if ('image/jpeg' === $mime) {
            $orientation = self::jpeg_orientation((string) \file_get_contents($source));
            switch ($orientation) {
                case 2: $image->flopImage(); break;
                case 3: $image->rotateImage(new \ImagickPixel('none'), 180); break;
                case 4: $image->flipImage(); break;
                case 5: $image->transposeImage(); break;
                case 6: $image->rotateImage(new \ImagickPixel('none'), 90); break;
                case 7: $image->transverseImage(); break;
                case 8: $image->rotateImage(new \ImagickPixel('none'), -90); break;
            }
            $image->setImageOrientation(\Imagick::ORIENTATION_TOPLEFT);
        }
        $profiles = $image->getImageProfiles('icc', true);
        $icc = (string) ($profiles['icc'] ?? '');
        $image->stripImage();
        if ('' !== $icc && 'other' === self::profile_kind((string) \file_get_contents($source), $mime)) {
            $image->profileImage('icc', $icc);
        }

        return $image;
    }

    /** @param array<string, mixed> $options */
    private static function imagick_compress(string $source, string $target, string $mime, array $options): bool
    {
        try {
            $image = self::imagick_load($source, $mime);
            if (! $image) {
                return false;
            }
            if ('image/png' === $mime) {
                $blob = self::imagick_png($image, $options);
            } elseif ('image/webp' === $mime) {
                $blob = self::imagick_blob($image, 'WEBP', (int) $options['webp'], ['webp:method' => '4']);
            } else {
                $image->setInterlaceScheme(\Imagick::INTERLACE_PLANE);
                $blob = self::imagick_blob($image, 'JPEG', (int) $options['jpeg'], ['jpeg:optimize-coding' => 'true']);
            }
            $image->clear();

            return '' !== $blob && \strlen($blob) === \file_put_contents($target, $blob);
        } catch (\Throwable $exception) {
            return false;
        }
    }

    /** @param array<string, mixed> $options */
    private static function imagick_convert(string $source, string $target, string $mime, string $format, array $options): bool
    {
        try {
            $image = self::imagick_load($source, $mime);
            if (! $image) {
                return false;
            }
            if ('avif' === $format) {
                $blob = self::imagick_blob($image, 'AVIF', (int) $options['avif'], ['heic:speed' => '6']);
            } else {
                $lossless = ['webp:lossless' => 'true', 'webp:method' => '4'];
                $isPng = 'image/png' === $mime;
                $blob = $isPng && ! empty($options['lossless'])
                    ? self::imagick_blob($image, 'WEBP', 75, $lossless)
                    : self::imagick_blob($image, 'WEBP', (int) $options['webp'], ['webp:method' => '4']);
                if ($isPng && empty($options['lossless'])) {
                    // Flat graphics and screenshots are usually smaller, and sharper, as lossless WebP.
                    $alternative = self::imagick_blob($image, 'WEBP', 75, $lossless);
                    $blob = '' !== $alternative && \strlen($alternative) < \strlen($blob) ? $alternative : $blob;
                }
            }
            $image->clear();

            return '' !== $blob && \strlen($blob) === \file_put_contents($target, $blob);
        } catch (\Throwable $exception) {
            return false;
        }
    }

    /** @param array<string, string> $settings */
    private static function imagick_blob(\Imagick $image, string $format, int $quality, array $settings): string
    {
        $copy = clone $image;
        $copy->setImageFormat($format);
        $copy->setImageCompressionQuality($quality);
        foreach ($settings as $name => $value) {
            $copy->setOption($name, $value);
        }
        $blob = (string) $copy->getImageBlob();
        $copy->clear();

        return $blob;
    }

    /** @param array<string, mixed> $options */
    private static function imagick_png(\Imagick $image, array $options): string
    {
        $few = $image->getImageColors() <= 256;
        $limit = empty($options['lossless']) ? (self::PNG_LOSSY_LIMITS[$options['preset'] ?? ''] ?? 0.0) : 0.0;
        if (! $few && $limit > 0.0) {
            $blob = self::imagick_palette_png($image, $limit);
            if ('' !== $blob) {
                return $blob; // Level-9 truecolour deflate is slow and never beats a faithful palette.
            }
        }

        // Photographs favour adaptive filtering, flat graphics favour none.
        return self::imagick_blob($image, 'PNG', 95, [
            'png:compression-level' => '9',
            'png:compression-filter' => $few ? '0' : '5',
            'png:compression-strategy' => $few ? '0' : '1',
        ]);
    }

    private static function imagick_palette_png(\Imagick $image, float $limit): string
    {
        $palette = clone $image;
        $palette->quantizeImage(256, \Imagick::COLORSPACE_SRGB, 0, true, false);
        $blob = self::imagick_blob($palette, 'PNG8', 95, ['png:compression-level' => '9', 'png:compression-filter' => '0']);
        $palette->clear();
        if ('' === $blob) {
            return '';
        }
        // Judge the decoded palette file, not the in-memory quantisation, so alpha loss is caught.
        $decoded = new \Imagick();
        $decoded->readImageBlob($blob);
        $distortion = $image->getImageChannelDistortion($decoded, \Imagick::CHANNEL_DEFAULT, \Imagick::METRIC_ROOTMEANSQUAREDERROR);
        $alpha = $image->getImageAlphaChannel()
            ? $image->getImageChannelDistortion($decoded, \Imagick::CHANNEL_ALPHA, \Imagick::METRIC_ROOTMEANSQUAREDERROR)
            : 0.0;
        $decoded->clear();

        return self::normalised($distortion) <= $limit && self::normalised($alpha) <= $limit ? $blob : '';
    }

    private static function normalised(float $value): float
    {
        return $value > 1.0 ? $value / \Imagick::getQuantum() : $value;
    }

    /** @param array<string, mixed> $options */
    private static function gd_write(string $source, string $target, string $mime, string $format, array $options): bool
    {
        $loader = ['image/jpeg' => 'imagecreatefromjpeg', 'image/png' => 'imagecreatefrompng', 'image/webp' => 'imagecreatefromwebp', 'image/gif' => 'imagecreatefromgif'][$mime] ?? '';
        if ('' === $loader || ! \function_exists($loader)) {
            return false;
        }
        $image = @$loader($source);
        if (! $image) {
            return false;
        }
        // Auto-rotate JPEGs with EXIF orientation when using GD.
        if ('image/jpeg' === $mime) {
            $data = (string) @\file_get_contents($source);
            $orientation = '' !== $data ? self::jpeg_orientation($data) : 1;
            $image = self::gd_orient($image, $orientation);
        }
        if ('jpeg' === $format) {
            \imageinterlace($image, true);
            $success = \imagejpeg($image, $target, (int) $options['jpeg']);
        } elseif ('png' === $format) {
            \imagealphablending($image, false);
            \imagesavealpha($image, true);
            $success = \imagepng($image, $target, 9);
        } else {
            \imagepalettetotruecolor($image);
            \imagealphablending($image, false);
            \imagesavealpha($image, true);
            $success = false;
            if ('webp' === $format && \function_exists('imagewebp')) {
                $success = self::gd_webp($image, $target, $mime, $options);
            } elseif ('avif' === $format && \function_exists('imageavif')) {
                $success = \imageavif($image, $target, (int) $options['avif'], 6);
            }
        }
        if (PHP_VERSION_ID < 80000) {
            \imagedestroy($image);
        }

        return (bool) $success;
    }

    /**
     * @param resource|\GdImage $image
     * @param array<string, mixed> $options
     */
    private static function gd_webp($image, string $target, string $mime, array $options): bool
    {
        $canLossless = 'image/png' === $mime && \defined('IMG_WEBP_LOSSLESS');
        if (! empty($options['lossless']) && $canLossless) {
            return \imagewebp($image, $target, \IMG_WEBP_LOSSLESS);
        }
        if (! \imagewebp($image, $target, (int) $options['webp'])) {
            return false;
        }
        if ($canLossless) {
            $lossy = (string) \file_get_contents($target);
            \clearstatcache(true, $target);
            if (! \imagewebp($image, $target, \IMG_WEBP_LOSSLESS) || \strlen((string) \file_get_contents($target)) >= \strlen($lossy)) {
                return \strlen($lossy) === \file_put_contents($target, $lossy);
            }
        }

        return true;
    }

    /**
     * Rotate/flip a GD image according to EXIF orientation.
     *
     * @param resource|\GdImage $image
     * @return resource|\GdImage
     */
    private static function gd_orient($image, int $orientation)
    {
        switch ($orientation) {
            case 2:
                \imageflip($image, \IMG_FLIP_HORIZONTAL);
                break;
            case 3:
                $image = \imagerotate($image, 180, 0);
                break;
            case 4:
                \imageflip($image, \IMG_FLIP_VERTICAL);
                break;
            case 5:
                $image = \imagerotate($image, 270, 0);
                \imageflip($image, \IMG_FLIP_HORIZONTAL);
                break;
            case 6:
                $image = \imagerotate($image, 270, 0);
                break;
            case 7:
                $image = \imagerotate($image, 90, 0);
                \imageflip($image, \IMG_FLIP_HORIZONTAL);
                break;
            case 8:
                $image = \imagerotate($image, 90, 0);
                break;
        }

        return $image;
    }
}
