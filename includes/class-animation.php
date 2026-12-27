<?php

namespace WPHeroes\Eidothea;

\defined('ABSPATH') || exit;

/** Animated formats are decoded only in the isolated worker. */
final class Animation
{
    private const MAX_BYTES = 8388608;
    private const MAX_EDGE = 1600;
    private const MAX_FRAMES = 48;
    private const MAX_PIXELS = 6000000;
    private const MAX_DURATION_MS = 30000;

    private static function u16(string $bytes, int $offset): int
    {
        return \ord($bytes[$offset]) | (\ord($bytes[$offset + 1]) << 8);
    }

    private static function u24(string $bytes, int $offset): int
    {
        return self::u16($bytes, $offset) | (\ord($bytes[$offset + 2]) << 16);
    }

    private static function pack24(int $value): string
    {
        return \substr(\pack('V', $value), 0, 3);
    }

    private static function canvas(int $width, int $height): bool
    {
        return $width > 0 && $height > 0 && $width <= self::MAX_EDGE && $height <= self::MAX_EDGE;
    }

    private static function limits(int $width, int $height, array $times): bool
    {
        return \count($times) <= self::MAX_FRAMES && $width * $height * \count($times) <= self::MAX_PIXELS
            && \array_sum($times) <= self::MAX_DURATION_MS;
    }

    /** Header and block preflight, before handing media to a native decoder. */
    public static function inspect(string $bytes, string $mime): array
    {
        if (\strlen($bytes) > self::MAX_BYTES) {
            return [];
        }
        if ('image/gif' === $mime) {
            return self::read_gif($bytes);
        }
        return 'image/webp' === $mime ? self::read_webp($bytes) : [];
    }

    private static function read_gif(string $bytes): array
    {
        $length = \strlen($bytes);
        if ($length < 14 || !\in_array(\substr($bytes, 0, 6), ['GIF87a', 'GIF89a'], true)) {
            return [];
        }
        $width = self::u16($bytes, 6);
        $height = self::u16($bytes, 8);
        if (!self::canvas($width, $height)) {
            return [];
        }
        $packed = \ord($bytes[10]);
        $offset = 13 + (($packed & 128) ? 3 * (1 << (($packed & 7) + 1)) : 0);
        $times = [];
        $delay = null;
        $loop = null;
        while ($offset < $length) {
            $type = \ord($bytes[$offset++]);
            if (59 === $type) {
                return $offset === $length && null === $delay && \count($times) > 1
                    ? ['width' => $width, 'height' => $height, 'loop' => $loop ?? 1, 'times' => $times] : [];
            }
            if (44 === $type) {
                if ($offset + 9 >= $length || null === $delay || $delay < 20) {
                    return []; // Browsers disagree on how very short or absent GIF delays should be clamped.
                }
                $frameWidth = self::u16($bytes, $offset + 4);
                $frameHeight = self::u16($bytes, $offset + 6);
                if ($frameWidth < 1 || $frameHeight < 1 ||
                    self::u16($bytes, $offset) + $frameWidth > $width ||
                    self::u16($bytes, $offset + 2) + $frameHeight > $height) {
                    return [];
                }
                $times[] = $delay;
                if (!self::limits($width, $height, $times)) {
                    return [];
                }
                $delay = null;
                $packed = \ord($bytes[$offset + 8]);
                $offset += 10 + (($packed & 128) ? 3 * (1 << (($packed & 7) + 1)) : 0);
            } elseif (33 === $type && $offset < $length) {
                $label = \ord($bytes[$offset++]);
                if (249 === $label) {
                    if ($offset + 5 >= $length || null !== $delay || \ord($bytes[$offset]) !== 4
                        || ((\ord($bytes[$offset + 1]) >> 2) & 7) > 3 || \ord($bytes[$offset + 5]) !== 0) {
                        return [];
                    }
                    $delay = 10 * self::u16($bytes, $offset + 2);
                } elseif (255 === $label) {
                    $name = \substr($bytes, $offset, 12);
                    if (null !== $loop || !\in_array($name, ["\x0bNETSCAPE2.0", "\x0bANIMEXTS1.0"], true)
                        || $offset + 16 >= $length || "\x03\x01" !== \substr($bytes, $offset + 12, 2)
                        || "\0" !== $bytes[$offset + 16]) {
                        return []; // Unknown application extensions may alter rendering.
                    }
                    $repeat = self::u16($bytes, $offset + 14);
                    if (65535 === $repeat) {
                        return [];
                    }
                    $loop = $repeat ? $repeat + 1 : 0;
                } elseif (254 !== $label) {
                    return []; // Plain text and unknown extensions are not decoded as images.
                }
            } else {
                return [];
            }
            do {
                if ($offset >= $length) {
                    return [];
                }
                $part = \ord($bytes[$offset++]);
                $offset += $part;
            } while ($part > 0);
        }
        return [];
    }

    private static function read_webp(string $bytes): array
    {
        $length = \strlen($bytes);
        if ($length < 30 || 'RIFF' !== \substr($bytes, 0, 4) || 'WEBPVP8X' !== \substr($bytes, 8, 8)
            || \unpack('V', \substr($bytes, 4, 4))[1] !== $length - 8
            || \unpack('V', \substr($bytes, 16, 4))[1] !== 10 || !(\ord($bytes[20]) & 2)) {
            return [];
        }
        $width = 1 + self::u24($bytes, 24);
        $height = 1 + self::u24($bytes, 27);
        if (!self::canvas($width, $height)) {
            return [];
        }
        $loop = null;
        $times = [];
        $offset = 30;
        while ($offset + 8 <= $length) {
            $kind = \substr($bytes, $offset, 4);
            $size = \unpack('V', \substr($bytes, $offset + 4, 4))[1];
            $start = $offset + 8;
            $offset = $start + $size + ($size & 1);
            if ($offset > $length) {
                return [];
            }
            if ('ANIM' === $kind && 6 === $size && null === $loop && !$times) {
                $loop = self::u16($bytes, $start + 4);
            } elseif ('ANMF' === $kind && null !== $loop && 24 <= $size) {
                $delay = self::u24($bytes, $start + 12);
                $frameWidth = 1 + self::u24($bytes, $start + 6);
                $frameHeight = 1 + self::u24($bytes, $start + 9);
                if ($delay < 20 || 2 * self::u24($bytes, $start) + $frameWidth > $width
                    || 2 * self::u24($bytes, $start + 3) + $frameHeight > $height
                    || !self::webp_frame($bytes, $start + 16, $start + $size, $frameWidth, $frameHeight)) {
                    return [];
                }
                $times[] = $delay;
                if (!self::limits($width, $height, $times)) {
                    return [];
                }
            } elseif (!\in_array($kind, ['EXIF', 'XMP '], true)) {
                return []; // Keep originals with ICC profiles or unrecognized chunks.
            }
        }
        return $offset === $length && null !== $loop && \count($times) > 1
            ? ['width' => $width, 'height' => $height, 'loop' => $loop, 'times' => $times] : [];
    }

    /** Cross-check the internally coded dimensions before invoking the native decoder. */
    private static function webp_frame(string $bytes, int $offset, int $end, int $width, int $height): bool
    {
        $alpha = false;
        while ($offset + 8 <= $end) {
            $kind = \substr($bytes, $offset, 4);
            $size = \unpack('V', \substr($bytes, $offset + 4, 4))[1];
            $start = $offset + 8;
            $offset = $start + $size + ($size & 1);
            if ($offset > $end) {
                return false;
            }
            if ('ALPH' === $kind && !$alpha && $size > 0) {
                $alpha = true;
                continue;
            }
            if ($offset !== $end) {
                return false;
            }
            if ('VP8L' === $kind && !$alpha && $size >= 5 && "\x2f" === $bytes[$start]) {
                $bits = \unpack('V', \substr($bytes, $start + 1, 4))[1];
                return (($bits >> 29) === 0) && $width === 1 + ($bits & 16383) && $height === 1 + (($bits >> 14) & 16383);
            }
            if ('VP8 ' === $kind && $size >= 10 && !(\ord($bytes[$start]) & 1)
                && "\x9d\x01\x2a" === \substr($bytes, $start + 3, 3)) {
                return $width === (self::u16($bytes, $start + 6) & 16383)
                    && $height === (self::u16($bytes, $start + 8) & 16383);
            }
            return false;
        }
        return false;
    }

    private static function chunk(string $name, string $content): string
    {
        $length = \strlen($content);
        return $name . \pack('V', $length) . $content . (($length & 1) ? "\0" : '');
    }

    private static function lossless_frame(\Imagick $frame): string
    {
        $frame->setImageFormat('WEBP');
        $frame->setOption('webp:lossless', 'true');
        $frame->setOption('webp:method', '4');
        $bytes = $frame->getImageBlob();
        $offset = 12;
        $length = \strlen($bytes);
        while ($offset + 8 <= $length) {
            $size = \unpack('V', \substr($bytes, $offset + 4, 4))[1];
            $end = $offset + 8 + $size + ($size & 1);
            if ($end > $length) {
                return '';
            }
            if ($size >= 5 && 'VP8L' === \substr($bytes, $offset, 4)) {
                return \substr($bytes, $offset, $end - $offset);
            }
            $offset = $end;
        }
        return '';
    }

    private static function equal_pixels(\Imagick $before, \Imagick $after, int $width, int $height): bool
    {
        for ($y = 0; $y < $height; $y += 8) {
            $rows = \min(8, $height - $y);
            $source = $before->exportImagePixels(0, $y, $width, $rows, 'RGBA', \Imagick::PIXEL_CHAR);
            $result = $after->exportImagePixels(0, $y, $width, $rows, 'RGBA', \Imagick::PIXEL_CHAR);
            if (!\is_array($source) || !\is_array($result) || \count($source) !== $width * $rows * 4
                || \count($source) !== \count($result)) {
                return false;
            }
            for ($i = 0, $count = \count($source); $i < $count; $i += 4) {
                if ($source[$i + 3] !== $result[$i + 3] || ($source[$i + 3] &&
                    ($source[$i] !== $result[$i] || $source[$i + 1] !== $result[$i + 1] || $source[$i + 2] !== $result[$i + 2]))) {
                    return false;
                }
            }
        }
        return true;
    }

    /** Lossless WebP animation with full coalesced frames, no blend and a transparent canvas. */
    public static function encode(string $file, string $target, string $mime, int $limit): string
    {
        if (!\class_exists('\Imagick') || !\Imagick::queryFormats('WEBP')) {
            return 'codec';
        }
        $bytes = \file_get_contents($file, false, null, 0, self::MAX_BYTES + 1);
        $source = \is_string($bytes) ? self::inspect($bytes, $mime) : [];
        if (!$source) {
            return 'limits';
        }
        $limit = \min($limit, \strlen($bytes));
        ['width' => $width, 'height' => $height, 'loop' => $loop, 'times' => $times] = $source;
        $image = new \Imagick();
        $output = new \Imagick();
        try {
            $image->readImageBlob($bytes);
            $frames = $image->coalesceImages();
            if ($frames->getNumberImages() !== \count($times)) {
                return 'unsupported';
            }
            $canvas = self::pack24($width - 1) . self::pack24($height - 1);
            $framesBytes = '';
            $hasAlpha = false;
            foreach ($frames as $index => $frame) {
                if ($frame->getImageWidth() !== $width || $frame->getImageHeight() !== $height || $frame->getImageProfiles('icc')) {
                    return 'unsupported';
                }
                $clone = $frame->getImage();
                $encoded = self::lossless_frame($clone);
                $clone->clear();
                if ('' === $encoded) {
                    return 'unsupported';
                }
                $hasAlpha = $hasAlpha || (bool) (\ord($encoded[12]) & 16);
                $framesBytes .= self::chunk('ANMF', "\0\0\0\0\0\0" . $canvas . self::pack24($times[$index]) . "\x02" . $encoded);
                if (\strlen($framesBytes) + 44 >= $limit) {
                    return 'no_gain';
                }
            }
            $webp = 'WEBP' . self::chunk('VP8X', ($hasAlpha ? "\x12" : "\x02") . "\0\0\0" . $canvas)
                . self::chunk('ANIM', "\0\0\0\0" . \pack('v', $loop)) . $framesBytes;
            $webp = 'RIFF' . \pack('V', \strlen($webp)) . $webp;
            if (self::inspect($webp, 'image/webp') !== $source) {
                return 'unsupported';
            }
            $output->readImageBlob($webp);
            $decoded = $output->coalesceImages();
            if ($decoded->getNumberImages() !== \count($times)) {
                return 'unsupported';
            }
            foreach ($frames as $index => $frame) {
                $decoded->setIteratorIndex($index);
                if (!self::equal_pixels($frame, $decoded, $width, $height)) {
                    return 'unsupported';
                }
            }
            return \file_put_contents($target, $webp) === \strlen($webp) ? 'written' : 'error';
        } catch (\ImagickException $error) {
            return 'unsupported';
        } finally {
            $image->clear();
            $output->clear();
        }
    }
}
