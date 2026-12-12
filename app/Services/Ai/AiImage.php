<?php

namespace App\Services\Ai;

/**
 * An image sent to Claude (JPEG, PNG or WebP), with its size for the cost estimate.
 */
final readonly class AiImage
{
    /**
     * @var array<int, string>
     */
    public const array MEDIA_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(
        public string $data,
        public string $mediaType,
        public int $width,
        public int $height,
    ) {}

    /**
     * Read an image file; null for a format Claude cannot read (SVG…).
     */
    public static function fromFile(string $path): ?self
    {
        $size = @getimagesize($path);

        if ($size === false || ! in_array($size['mime'], self::MEDIA_TYPES, true)) {
            return null;
        }

        $data = file_get_contents($path);

        return $data === false ? null : new self($data, $size['mime'], $size[0], $size[1]);
    }

    /**
     * Read a base64 image; null if it is not an image Claude can read.
     */
    public static function fromBase64(string $encoded): ?self
    {
        $data = base64_decode($encoded, true);
        $size = $data === false || $data === '' ? false : @getimagesizefromstring($data);

        if ($size === false || ! in_array($size['mime'], self::MEDIA_TYPES, true)) {
            return null;
        }

        return new self($data, $size['mime'], $size[0], $size[1]);
    }
}
