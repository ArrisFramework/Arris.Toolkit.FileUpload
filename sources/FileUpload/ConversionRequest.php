<?php

namespace Arris\Toolkit\FileUpload;

use Arris\Toolkit\FileUploadResult;

/**
 * Контекст запроса на конвертацию, передаваемый кастомному конвертеру.
 */
final readonly class ConversionRequest
{
    public function __construct(
        public FileUploadResult $source,
        public string $targetMimeType,
        public int $quality,
        public string $targetTempPath,
        public bool $force = false,
    ) {}
}
