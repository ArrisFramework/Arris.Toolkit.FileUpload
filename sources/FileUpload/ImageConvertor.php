<?php

namespace Arris\Toolkit\FileUpload;

class ImageConvertor
{
    public const SUPPORTED_SOURCE_MIME_TYPES = [
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'image/bmp',
    ];

    public const SUPPORTED_TARGET_MIME_TYPES = [
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
    ];

    private const DEFAULT_MAX_PIXELS = 40_000_000;

    private static int $maxPixels = self::DEFAULT_MAX_PIXELS;

    private string $sourcePath;
    private string $targetMime = 'image/jpeg';
    private int $quality = 90;

    public function __construct(string $sourcePath)
    {
        $this->sourcePath = $sourcePath;
    }

    /**
     * Ограничение на количество пикселей декодируемого изображения
     * (защита от decompression bomb). По умолчанию 40 млн пикселей.
     */
    public static function setMaxPixels(int $maxPixels): void
    {
        self::$maxPixels = max(1, $maxPixels);
    }

    public static function getMaxPixels(): int
    {
        return self::$maxPixels;
    }

    public static function supportsSourceMime(string $mimeType): bool
    {
        return in_array(MimeMap::normalize($mimeType), self::SUPPORTED_SOURCE_MIME_TYPES, true);
    }

    public static function supportsTargetMime(string $mimeType): bool
    {
        return in_array(MimeMap::normalize($mimeType), self::SUPPORTED_TARGET_MIME_TYPES, true);
    }

    public static function supportsConversion(string $sourceMimeType, string $targetMimeType): bool
    {
        return self::supportsSourceMime($sourceMimeType) && self::supportsTargetMime($targetMimeType);
    }

    public function setTargetFormat(string $mimeType): self
    {
        $this->targetMime = MimeMap::normalize($mimeType);
        return $this;
    }

    /**
     * @param int $quality 0-100 (для PNG преобразуется в compression level 0-9)
     */
    public function setQuality(int $quality): self
    {
        $this->quality = max(0, min(100, $quality));
        return $this;
    }

    /**
     * Выполняет конвертацию.
     *
     * @param string $targetPath Путь к выходному файлу
     * @return bool true при успехе, false при ошибке
     */
    public function convert(string $targetPath): bool
    {
        if (!extension_loaded('gd')) {
            return false;
        }

        $sourceImage = $this->loadSource();
        if ($sourceImage === false) {
            return false;
        }

        $this->prepareAlpha($sourceImage);

        $result = $this->saveTarget($sourceImage, $targetPath);

        imagedestroy($sourceImage);
        return $result;
    }

    private function loadSource(): \GdImage|false
    {
        if (!is_file($this->sourcePath)) {
            return false;
        }

        $imageInfo = @getimagesize($this->sourcePath);
        if ($imageInfo === false) {
            return false;
        }

        $width = (int)$imageInfo[0];
        $height = (int)$imageInfo[1];
        if ($width <= 0 || $height <= 0 || ($width * $height) > self::$maxPixels) {
            return false;
        }

        $detected = @mime_content_type($this->sourcePath);
        $sourceMime = $detected !== false ? MimeMap::normalize($detected) : '';

        return match ($sourceMime) {
            'image/jpeg' => imagecreatefromjpeg($this->sourcePath),
            'image/png'  => imagecreatefrompng($this->sourcePath),
            'image/gif'  => imagecreatefromgif($this->sourcePath),
            'image/webp' => imagecreatefromwebp($this->sourcePath),
            'image/bmp'  => imagecreatefrombmp($this->sourcePath),
            default      => false,
        };
    }

    /**
     * Для PNG/GIF: сохраняем альфа-канал при выводе.
     */
    private function prepareAlpha(\GdImage $image): void
    {
        if (in_array($this->targetMime, ['image/png', 'image/gif'], true)) {
            imagealphablending($image, false);
            imagesavealpha($image, true);
        }
    }

    private function saveTarget(\GdImage $image, string $targetPath): bool
    {
        return match ($this->targetMime) {
            'image/jpeg' => imagejpeg($image, $targetPath, $this->quality),
            'image/png'  => imagepng($image, $targetPath, $this->pngCompression()),
            'image/gif'  => imagegif($image, $targetPath),
            'image/webp' => imagewebp($image, $targetPath, $this->quality),
            default      => false,
        };
    }

    /**
     * Конвертирует quality (0-100) в уровень сжатия PNG (0-9).
     * quality 100 → compression 0 (максимум качества)
     * quality 0   → compression 9 (максимум сжатия)
     */
    private function pngCompression(): int
    {
        return max(0, min(9, round(9 * (100 - $this->quality) / 100)));
    }
}
