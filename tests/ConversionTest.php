<?php

namespace Arris\Toolkit\Tests;

use Arris\Toolkit\FileUpload;
use Arris\Toolkit\FileUpload\ConversionRequest;
use Arris\Toolkit\FileUpload\ConversionResult;
use Arris\Toolkit\FileUpload\ConversionStatus;
use Arris\Toolkit\FileUpload\ErrorCode;
use Arris\Toolkit\FileUpload\ImageConvertor;
use Arris\Toolkit\FileUpload\MimeMap;
use Arris\Toolkit\FileUploadResult;
use PHPUnit\Framework\TestCase;

class ConversionTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('GD extension required');
        }

        $this->tempDir = sys_get_temp_dir() . '/fileupload_conversion_test_' . uniqid();
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        if (!isset($this->tempDir) || !is_dir($this->tempDir)) {
            return;
        }

        foreach (glob($this->tempDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tempDir);
    }

    private function createJpegFile(string $name = 'photo.webp'): array
    {
        $path = $this->tempDir . '/source_' . uniqid();
        $image = imagecreatetruecolor(10, 8);
        imagejpeg($image, $path, 90);
        imagedestroy($image);

        $file = [
            'name' => $name,
            'type' => 'image/webp', // нарочно неверный MIME от браузера
            'tmp_name' => $path,
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($path),
        ];

        return [$file, $path];
    }

    private function markValidated(FileUpload $upload): void
    {
        $reflection = new \ReflectionClass($upload);
        $prop = $reflection->getProperty('validated');
        $prop->setAccessible(true);
        $prop->setValue($upload, true);
    }

    public function testBuiltinConversionUsesContentMimeAndTargetExtension(): void
    {
        [$file, $sourcePath] = $this->createJpegFile('photo.webp');

        $upload = FileUpload::fromFile($file);
        $upload->setTargetPath($this->tempDir . '/out')
            ->setTargetMimeType('image/png', 90);
        $this->markValidated($upload);

        $result = $upload->process();

        $this->assertTrue($result->isSuccess, implode('; ', $result->errors));
        $this->assertSame('image/png', $result->mimeType);
        $this->assertSame('png', $result->extension);
        $this->assertSame(ConversionStatus::APPLIED, $result->conversionStatus);
        $this->assertNull($result->conversionErrorCode);
        $this->assertStringEndsWith('.png', $result->savedName);
        $this->assertFileExists($result->fullPath);
        $this->assertSame('image/png', mime_content_type($result->fullPath));

        @unlink($sourcePath);
    }

    public function testCustomConverterIsCalledInsteadOfBuiltin(): void
    {
        [$file, $sourcePath] = $this->createJpegFile('photo.jpg');

        $captured = null;
        $calls = 0;

        $upload = FileUpload::fromFile($file);
        $upload->setTargetPath($this->tempDir . '/out')
            ->setTargetMimeType('image/webp', 80)
            ->setConversionCallback(function (ConversionRequest $request) use (&$captured, &$calls): ConversionResult {
                $calls++;
                $captured = $request;

                $ok = (new ImageConvertor($request->source->tmpName))
                    ->setTargetFormat($request->targetMimeType)
                    ->setQuality($request->quality)
                    ->convert($request->targetTempPath);

                return $ok
                    ? ConversionResult::applied($request->targetMimeType, MimeMap::extensionFor($request->targetMimeType))
                    : ConversionResult::failed($request->source, ErrorCode::CONVERSION_FAILED);
            });
        $this->markValidated($upload);

        $result = $upload->process();

        $this->assertSame(1, $calls);
        $this->assertInstanceOf(ConversionRequest::class, $captured);
        $this->assertSame('image/jpeg', $captured->source->mimeType);
        $this->assertSame('image/webp', $captured->targetMimeType);
        $this->assertSame(80, $captured->quality);
        $this->assertTrue($result->isSuccess, implode('; ', $result->errors));
        $this->assertSame('image/webp', $result->mimeType);
        $this->assertSame('webp', $result->extension);
        $this->assertSame(ConversionStatus::APPLIED, $result->conversionStatus);
        $this->assertSame('image/webp', mime_content_type($result->fullPath));

        @unlink($sourcePath);
    }

    public function testConverterNotCalledWhenNoConversionNeeded(): void
    {
        [$file, $sourcePath] = $this->createJpegFile('photo.webp');

        $calls = 0;
        $upload = FileUpload::fromFile($file);
        $upload->setTargetPath($this->tempDir . '/out')
            ->setTargetMimeType('image/jpeg', 90)
            ->setConversionCallback(function (ConversionRequest $request) use (&$calls): ConversionResult {
                $calls++;
                return ConversionResult::applied('image/jpeg', 'jpg');
            });
        $this->markValidated($upload);

        $result = $upload->process();

        // В CLI move_uploaded_file() не может сработать для обычного temp-файла
        $this->assertFalse($result->isSuccess);
        $this->assertSame(0, $calls);
        $this->assertContains('Не удалось переместить загруженный файл', $result->errors);

        @unlink($sourcePath);
    }

    public function testCustomConverterExceptionProducesSoftConversionFailure(): void
    {
        [$file, $sourcePath] = $this->createJpegFile('photo.jpg');

        $upload = FileUpload::fromFile($file);
        $upload->setTargetPath($this->tempDir . '/out')
            ->setTargetMimeType('image/webp')
            ->setConversionCallback(function (ConversionRequest $request): ConversionResult {
                throw new \RuntimeException('boom');
            });
        $this->markValidated($upload);

        // В CLI move_uploaded_file() упадёт уже после soft-ошибки конвертера
        $result = $upload->process();

        $this->assertFalse($result->isSuccess);
        $this->assertContains('Не удалось переместить загруженный файл', $result->errors);
        // конвертер не должен был породить CONVERSION_FAILED в errors загрузки
        foreach ($result->errors as $error) {
            $this->assertStringNotContainsString('Не удалось конвертировать', $error);
        }

        @unlink($sourcePath);
    }

    public function testConversionResultHelpers(): void
    {
        $source = new FileUploadResult(
            isSuccess: true,
            stage: FileUploadResult::STAGE_UPLOADED,
            mimeType: 'image/heic',
            extension: 'heic',
        );

        $applied = ConversionResult::applied('image/jpeg', 'jpg');
        $this->assertTrue($applied->isSuccess());
        $this->assertSame('image/jpeg', $applied->mimeType);
        $this->assertSame('jpg', $applied->extension);

        $deferred = ConversionResult::deferred($source);
        $this->assertFalse($deferred->isSuccess());
        $this->assertTrue($deferred->isDeferred());
        $this->assertSame(ErrorCode::CONVERSION_DEFERRED, $deferred->errorCode);
        $this->assertSame('image/heic', $deferred->mimeType);
        $this->assertSame('heic', $deferred->extension);

        $failed = ConversionResult::failed($source, ErrorCode::CONVERSION_UNSUPPORTED);
        $this->assertFalse($failed->isSuccess());
        $this->assertFalse($failed->isDeferred());
        $this->assertSame(ErrorCode::CONVERSION_UNSUPPORTED, $failed->errorCode);
        $this->assertSame('image/heic', $failed->mimeType);
        $this->assertSame('heic', $failed->extension);
    }

    public function testDeferredConversionMimeTypesConfig(): void
    {
        $upload = FileUpload::fromFile([
            'name' => 'photo.heic',
            'type' => 'image/heic',
            'tmp_name' => '',
            'error' => UPLOAD_ERR_OK,
            'size' => 10,
        ]);

        $upload->setDeferredConversionMimeTypes(['IMAGE/HEIC', 'image/jpg']);

        $reflection = new \ReflectionClass($upload);
        $prop = $reflection->getProperty('deferredConversionMimeTypes');
        $prop->setAccessible(true);

        $this->assertSame(['image/heic', 'image/jpeg'], $prop->getValue($upload));
    }

    public function testProcessReturnsCachedResultWhenAlreadyProcessed(): void
    {
        [$file, $sourcePath] = $this->createJpegFile('photo.jpg');

        $upload = FileUpload::fromFile($file);
        $upload->setTargetPath($this->tempDir . '/out')
            ->setTargetMimeType('image/png', 90);
        $this->markValidated($upload);

        $first = $upload->process();
        $this->assertTrue($first->isSuccess, implode('; ', $first->errors));
        $this->assertTrue($upload->isProcessed());

        $second = $upload->process();

        $this->assertSame($first, $second);
        $this->assertCount(1, glob($this->tempDir . '/out/*') ?: []);

        @unlink($sourcePath);
    }

    public function testProcessRetryAfterTargetPathErrorClearsErrorStack(): void
    {
        [$file, $sourcePath] = $this->createJpegFile('photo.jpg');

        $upload = FileUpload::fromFile($file);
        $upload->setTargetMimeType('image/png', 90);
        $this->markValidated($upload);

        $failed = $upload->process();
        $this->assertFalse($failed->isSuccess);
        $this->assertSame(ErrorCode::TARGET_PATH_NOT_SET, $upload->getErrorStack()[0]['code'] ?? null);
        $this->assertFalse($upload->isProcessed());

        $upload->setTargetPath($this->tempDir . '/out_retry');
        $success = $upload->process();

        $this->assertTrue($success->isSuccess, implode('; ', $success->errors));
        $this->assertSame([], $success->errors);
        $this->assertSame([], $upload->getErrorStack());
        $this->assertSame([], $upload->getErrors());
        $this->assertFileExists($success->fullPath);
        $this->assertTrue($upload->isProcessed());

        @unlink($sourcePath);
    }

    public function testCustomGeneratorCollisionDoesNotOverwriteExistingFile(): void
    {
        [$file, $sourcePath] = $this->createJpegFile('photo.jpg');

        $outDir = $this->tempDir . '/out_collision';
        mkdir($outDir, 0755, true);
        file_put_contents($outDir . '/fixed.png', 'existing-content');

        $upload = FileUpload::fromFile($file);
        $upload->setTargetPath($outDir)
            ->setTargetMimeType('image/png', 90)
            ->setFilenameGenerator(static fn(): string => 'fixed.jpg');
        $this->markValidated($upload);

        $result = $upload->process();

        $this->assertFalse($result->isSuccess);
        $this->assertContains('Не удалось переместить загруженный файл', $result->errors);
        $this->assertSame('existing-content', file_get_contents($outDir . '/fixed.png'));
        $this->assertSame([], glob($outDir . '/.upload_*.tmp') ?: []);

        @unlink($sourcePath);
    }
}
