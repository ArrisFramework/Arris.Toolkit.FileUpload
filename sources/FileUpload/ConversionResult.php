<?php

namespace Arris\Toolkit\FileUpload;

use Arris\Toolkit\FileUploadResult;

/**
 * Результат работы конвертера.
 *
 * При успехе содержит новый MIME и расширение; при ошибке/отложенной
 * конвертации — исходные MIME и расширение и код причины в $errorCode.
 */
final readonly class ConversionResult
{
    public function __construct(
        public string $mimeType,
        public string $extension,
        public ?ErrorCode $errorCode = null,
    ) {}

    public static function applied(string $mimeType, string $extension): self
    {
        return new self($mimeType, $extension);
    }

    public static function deferred(FileUploadResult $source): self
    {
        return new self(
            $source->mimeType ?? 'application/octet-stream',
            $source->extension ?? MimeMap::extensionFor($source->mimeType),
            ErrorCode::CONVERSION_DEFERRED
        );
    }

    public static function failed(FileUploadResult $source, ErrorCode $code = ErrorCode::CONVERSION_FAILED): self
    {
        return new self(
            $source->mimeType ?? 'application/octet-stream',
            $source->extension ?? MimeMap::extensionFor($source->mimeType),
            $code
        );
    }

    public function isSuccess(): bool
    {
        return $this->errorCode === null;
    }

    public function isDeferred(): bool
    {
        return $this->errorCode === ErrorCode::CONVERSION_DEFERRED;
    }
}
