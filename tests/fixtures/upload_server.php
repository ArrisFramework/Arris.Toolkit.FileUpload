<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Arris\Toolkit\FileUpload;
use Arris\Toolkit\FileUpload\ConversionRequest;
use Arris\Toolkit\FileUpload\ConversionResult;
use Arris\Toolkit\FileUpload\ErrorCode;
use Arris\Toolkit\FileUpload\ImageConvertor;
use Arris\Toolkit\FileUpload\MimeMap;

header('Content-Type: application/json; charset=utf-8');

$targetDir = getenv('FILEUPLOAD_TEST_TARGET_DIR');
if ($targetDir === false || $targetDir === '') {
    http_response_code(500);
    echo json_encode(['serverError' => 'FILEUPLOAD_TEST_TARGET_DIR is not set']);
    return;
}

if (empty($_FILES['file'])) {
    http_response_code(400);
    echo json_encode(['serverError' => 'no uploaded file']);
    return;
}

$scenario = $_POST['scenario'] ?? 'plain';

// Имитируем подменённый клиентом/тестом размер в $_FILES: библиотека должна
// брать фактический размер с диска.
if ($scenario === 'fake_client_size') {
    $_FILES['file']['size'] = 1;
}

$upload = FileUpload::fromFile($_FILES['file'])
    ->setTargetPath($targetDir)
    ->allowMimeTypes(['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'video/mp4', 'video/webm']);

switch ($scenario) {
    case 'same_jpeg':
        $upload->setTargetMimeType('image/jpeg', 90);
        break;

    case 'convert_png':
        $upload->setTargetMimeType('image/png', 90);
        break;

    case 'convert_jpeg':
        $upload->setTargetMimeType('image/jpeg', 90);
        break;

    case 'defer_list':
        $upload->setTargetMimeType('image/webp', 90)
            ->setDeferredConversionMimeTypes(['image/jpeg']);
        break;

    case 'defer_callback':
        $upload->setTargetMimeType('image/webp', 90)
            ->setConversionCallback(
                static fn(ConversionRequest $request): ConversionResult => ConversionResult::deferred($request->source)
            );
        break;

    case 'fail_callback':
        $upload->setTargetMimeType('image/webp', 90)
            ->setConversionCallback(
                static fn(ConversionRequest $request): ConversionResult => ConversionResult::failed(
                    $request->source,
                    ErrorCode::CONVERSION_FAILED
                )
            );
        break;

    case 'unsupported_target':
        $upload->setTargetMimeType('image/avif', 90);
        break;

    case 'custom_convert':
        $upload->setTargetMimeType('image/png', 90)
            ->setConversionCallback(
                static function (ConversionRequest $request): ConversionResult {
                    $ok = (new ImageConvertor($request->source->tmpName))
                        ->setTargetFormat($request->targetMimeType)
                        ->setQuality($request->quality)
                        ->convert($request->targetTempPath);

                    return $ok
                        ? ConversionResult::applied(
                            $request->targetMimeType,
                            MimeMap::extensionFor($request->targetMimeType)
                        )
                        : ConversionResult::failed($request->source, ErrorCode::CONVERSION_FAILED);
                }
            );
        break;

    case 'fixed_generator':
        $upload->setFilenameGenerator(static fn(): string => 'fixed_name.jpg');
        break;

    case 'process_copy':
        $upload->setTargetMimeType('image/png', 90)
            ->useTempWorkspace(true);
        $primary = $upload->process();
        $copy = $upload->processCopy('thumb.jpg', 'image/jpeg', 85);

        echo json_encode([
            'primary' => json_decode($primary->toJson(), true),
            'copy' => json_decode($copy->toJson(), true),
            'isProcessed' => $upload->isProcessed(),
        ]);
        return;

    case 'temp_path_auto':
        $upload->setTargetMimeType('image/png', 90)
            ->useTempWorkspace(true);
        $result = $upload->process();

        echo json_encode([
            'result' => json_decode($result->toJson(), true),
            'tempPath' => $upload->getTempPath(),
        ]);
        return;

    case 'temp_path_preserve':
        $upload->preserveTempFile()
            ->setTargetMimeType('image/png', 90)
            ->useTempWorkspace(true);
        $result = $upload->process();

        echo json_encode([
            'result' => json_decode($result->toJson(), true),
            'tempPath' => $upload->getTempPath(),
        ]);
        return;

    case 'fake_client_size':
        $validatorSawSize = null;
        $upload->addValidator(static function (array $file) use (&$validatorSawSize): bool {
            $validatorSawSize = $file['size'];
            return $file['size'] > 1;
        });

        $uploaded = $upload->uploaded();
        $processed = $upload->process();

        echo json_encode([
            'uploaded' => json_decode($uploaded->toJson(), true),
            'processed' => json_decode($processed->toJson(), true),
            'validatorSawSize' => $validatorSawSize,
        ]);
        return;

    case 'validator_fail_then_process':
        $validatorCalls = 0;
        $upload->addValidator(static function (array $file) use (&$validatorCalls): string {
            $validatorCalls++;
            return 'validator-failed';
        });

        $uploaded = $upload->uploaded();
        $processed = $upload->process();

        echo json_encode([
            'validatorCalls' => $validatorCalls,
            'uploaded' => json_decode($uploaded->toJson(), true),
            'processed' => json_decode($processed->toJson(), true),
        ]);
        return;

    case 'validate_fail_then_process':
        $validatorCalls = 0;
        $upload->addValidator(static function (array $file) use (&$validatorCalls): string {
            $validatorCalls++;
            return 'validator-failed';
        });

        $valid = $upload->validate();
        $processed = $upload->process();

        echo json_encode([
            'validatorCalls' => $validatorCalls,
            'valid' => $valid,
            'processed' => json_decode($processed->toJson(), true),
        ]);
        return;
}

if ($scenario === 'validate_then_process') {
    $validatorCalls = 0;
    $upload->setTargetMimeType('image/png', 90)
        ->addValidator(static function (array $file) use (&$validatorCalls): bool {
            $validatorCalls++;
            return true;
        });

    $upload->validate();
    $result = $upload->process();

    echo json_encode([
        'validatorCalls' => $validatorCalls,
        'result' => json_decode($result->toJson(), true),
    ]);
    return;
}

if ($scenario === 'validator_throw') {
    $upload->addValidator(static function (array $file): bool {
        throw new \RuntimeException('validator boom');
    });

    $result = $upload->uploaded();
    echo $result->toJson(true);
    return;
}

$result = $upload->process();

echo $result->toJson(true);
