<?php

namespace Arris\Toolkit\FileUpload;

/**
 * Компактная карта MIME-типов и расширений.
 *
 * Не заменяет полноценную библиотеку MIME-типов (например,
 * karelwintersky/arris.toolkit.mimetypes), а покрывает основные типы,
 * с которыми работает библиотека загрузки.
 */
final class MimeMap
{
    private const ALIASES = [
        'image/jpg'       => 'image/jpeg',
        'image/pjpeg'     => 'image/jpeg',
        'image/x-png'     => 'image/png',
        'image/x-bmp'     => 'image/bmp',
        'image/x-ms-bmp'  => 'image/bmp',
    ];

    private const EXTENSIONS = [
        'image/jpeg'               => 'jpg',
        'image/png'                => 'png',
        'image/gif'                => 'gif',
        'image/webp'               => 'webp',
        'image/bmp'                => 'bmp',
        'image/heic'               => 'heic',
        'image/heif'               => 'heif',
        'image/avif'               => 'avif',
        'image/tiff'               => 'tif',
        'video/mp4'                => 'mp4',
        'video/webm'               => 'webm',
        'video/quicktime'          => 'mov',
        'video/ogg'                => 'ogv',
        'application/pdf'          => 'pdf',
        'application/zip'          => 'zip',
        'application/json'         => 'json',
        'text/plain'               => 'txt',
        'text/csv'                 => 'csv',
        'application/octet-stream' => 'dat',
    ];

    /**
     * Приводит MIME-тип к каноническому виду (нижний регистр, без параметров,
     * с раскрытием известных алиасов).
     */
    public static function normalize(string $mime): string
    {
        $mime = strtolower(trim($mime));
        $mime = trim(explode(';', $mime, 2)[0]);

        return self::ALIASES[$mime] ?? $mime;
    }

    /**
     * Возвращает расширение по MIME-типу. Для неизвестного типа — 'dat'.
     */
    public static function extensionFor(?string $mime): string
    {
        if ($mime === null || trim($mime) === '') {
            return 'dat';
        }

        return self::EXTENSIONS[self::normalize($mime)] ?? 'dat';
    }

    /**
     * Проверяет и нормализует расширение файла (без точки, нижний регистр).
     * Возвращает пустую строку для недопустимого расширения.
     */
    public static function sanitizeExtension(string $extension): string
    {
        $extension = strtolower(ltrim(trim($extension), '.'));

        return preg_match('/^[a-z0-9]{1,16}$/', $extension) ? $extension : '';
    }

    public static function isImage(string $mime): bool
    {
        return str_starts_with(self::normalize($mime), 'image/');
    }
}
