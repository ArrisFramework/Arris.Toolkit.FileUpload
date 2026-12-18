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
        $mime = MimeMap::normalize($mimeType);

        return in_array($mime, self::SUPPORTED_SOURCE_MIME_TYPES, true)
            && self::sourceFunctionAvailable($mime);
    }

    public static function supportsTargetMime(string $mimeType): bool
    {
        $mime = MimeMap::normalize($mimeType);

        return in_array($mime, self::SUPPORTED_TARGET_MIME_TYPES, true)
            && self::targetFunctionAvailable($mime);
    }

    private static function sourceFunctionAvailable(string $mime): bool
    {
        return match ($mime) {
            'image/jpeg' => function_exists('imagecreatefromjpeg'),
            'image/png'  => function_exists('imagecreatefrompng'),
            'image/gif'  => function_exists('imagecreatefromgif'),
            'image/webp' => function_exists('imagecreatefromwebp'),
            'image/bmp'  => function_exists('imagecreatefrombmp'),
            default      => false,
        };
    }

    private static function targetFunctionAvailable(string $mime): bool
    {
        return match ($mime) {
            'image/jpeg' => function_exists('imagejpeg'),
            'image/png'  => function_exists('imagepng'),
            'image/gif'  => function_exists('imagegif'),
            'image/webp' => function_exists('imagewebp'),
            default      => false,
        };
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
            'image/jpeg' => function_exists('imagecreatefromjpeg') ? @imagecreatefromjpeg($this->sourcePath) : false,
            'image/png'  => function_exists('imagecreatefrompng') ? @imagecreatefrompng($this->sourcePath) : false,
            'image/gif'  => function_exists('imagecreatefromgif') ? @imagecreatefromgif($this->sourcePath) : false,
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($this->sourcePath) : false,
            'image/bmp'  => function_exists('imagecreatefrombmp') ? @imagecreatefrombmp($this->sourcePath) : false,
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
            'image/jpeg' => function_exists('imagejpeg') ? @imagejpeg($image, $targetPath, $this->quality) : false,
            'image/png'  => function_exists('imagepng') ? @imagepng($image, $targetPath, $this->pngCompression()) : false,
            'image/gif'  => function_exists('imagegif') ? @imagegif($image, $targetPath) : false,
            'image/webp' => function_exists('imagewebp') ? @imagewebp($image, $targetPath, $this->quality) : false,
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
