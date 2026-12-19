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

        $this->removeTree($this->tempDir);
    }

    private function removeTree(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                $this->removeTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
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
            ->useTempWorkspace(true)
            ->setConversionCallback(function (ConversionRequest $request) use (&$calls): ConversionResult {
                $calls++;
                return ConversionResult::applied('image/jpeg', 'jpg');
            });
        $this->markValidated($upload);

        $result = $upload->process();

        $this->assertTrue($result->isSuccess, implode('; ', $result->errors));
        $this->assertSame(0, $calls);
        $this->assertSame('image/jpeg', $result->mimeType);
        $this->assertSame('jpg', $result->extension);
        $this->assertSame(ConversionStatus::NOT_REQUESTED, $result->conversionStatus);
        $this->assertFileExists($result->fullPath);

        $upload->cleanup();
        @unlink($sourcePath);
    }

    public function testCustomConverterExceptionProducesSoftConversionFailure(): void
    {
        [$file, $sourcePath] = $this->createJpegFile('photo.jpg');

        $upload = FileUpload::fromFile($file);
        $upload->setTargetPath($this->tempDir . '/out')
            ->setTargetMimeType('image/webp')
            ->useTempWorkspace(true)
            ->setConversionCallback(function (ConversionRequest $request): ConversionResult {
                throw new \RuntimeException('boom');
            });
        $this->markValidated($upload);

        $result = $upload->process();

        $this->assertTrue($result->isSuccess, implode('; ', $result->errors));
        $this->assertSame(ConversionStatus::FAILED, $result->conversionStatus);
        $this->assertSame(ErrorCode::CONVERSION_FAILED, $result->conversionErrorCode);
        $this->assertSame('image/jpeg', $result->mimeType);
        $this->assertSame('jpg', $result->extension);
        $this->assertFileExists($result->fullPath);
        // конвертер не должен был породить CONVERSION_FAILED в errors загрузки
        foreach ($result->errors as $error) {
            $this->assertStringNotContainsString('Не удалось конвертировать', $error);
        }

        $upload->cleanup();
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

        $upload->cleanup();
        @unlink($sourcePath);
    }

    public function testTempWorkspaceAutoCleanupAndGetTempPath(): void
    {
        [$file, $sourcePath] = $this->createJpegFile('photo.jpg');

        $upload = FileUpload::fromFile($file);
        $upload->setTargetPath($this->tempDir . '/out_ws')
            ->setTargetMimeType('image/png', 90)
            ->useTempWorkspace(true);
        $this->markValidated($upload);

        $this->assertNull($upload->getTempPath());

        $result = $upload->process();

        $this->assertTrue($result->isSuccess, implode('; ', $result->errors));
        $tempPath = $upload->getTempPath();
        $this->assertNotNull($tempPath);
        $this->assertFileExists($tempPath);
        $workspaceDir = dirname($tempPath);
        $this->assertStringContainsString('arris_upload_', $workspaceDir);

        unset($upload);

        $this->assertDirectoryDoesNotExist($workspaceDir);
        @unlink($sourcePath);
    }

    public function testCleanupDeletesPreservedWorkspace(): void
    {
        [$file, $sourcePath] = $this->createJpegFile('photo.jpg');

        $upload = FileUpload::fromFile($file);
        $upload->setTargetPath($this->tempDir . '/out_cleanup')
            ->setTargetMimeType('image/png', 90)
            ->useTempWorkspace(true)
            ->preserveTempFile();

        $this->markValidated($upload);
        $result = $upload->process();

        $this->assertTrue($result->isSuccess, implode('; ', $result->errors));
        $tempPath = $upload->getTempPath();
        $this->assertNotNull($tempPath);
        $workspaceDir = dirname($tempPath);
        $this->assertDirectoryExists($workspaceDir);

        $upload->cleanup();

        $this->assertDirectoryDoesNotExist($workspaceDir);
        $this->assertNull($upload->getTempPath());
        $this->assertFileExists($result->fullPath);
        @unlink($sourcePath);
    }

    public function testPreserveTempFileSurvivesDestruct(): void
    {
        [$file, $sourcePath] = $this->createJpegFile('photo.jpg');

        $upload = FileUpload::fromFile($file);
        $upload->setTargetPath($this->tempDir . '/out_preserve')
            ->setTargetMimeType('image/png', 90)
            ->useTempWorkspace(true)
            ->preserveTempFile();

        $this->markValidated($upload);
        $result = $upload->process();

        $this->assertTrue($result->isSuccess, implode('; ', $result->errors));
        $tempPath = $upload->getTempPath();
        $this->assertNotNull($tempPath);
        $workspaceDir = dirname($tempPath);

        unset($upload);

        $this->assertDirectoryExists($workspaceDir);
        $this->assertFileExists($tempPath);

        $this->removeTree($workspaceDir);
        @unlink($sourcePath);
    }

    public function testProcessCopyCreatesAdditionalOutputsFromWorkspace(): void
    {
        [$file, $sourcePath] = $this->createJpegFile('photo.jpg');

        $upload = FileUpload::fromFile($file);
        $upload->setTargetPath($this->tempDir . '/out_copy')
            ->setTargetMimeType('image/png', 90)
            ->useTempWorkspace(true);
        $this->markValidated($upload);

        $primary = $upload->process();
        $this->assertTrue($primary->isSuccess, implode('; ', $primary->errors));
        $this->assertTrue($upload->isProcessed());
        $tempPath = $upload->getTempPath();
        $this->assertNotNull($tempPath);
        $workspaceDir = dirname($tempPath);

        $copyJpg = $upload->processCopy('thumb.jpg', 'image/jpeg', 85);
        $this->assertTrue($copyJpg->isSuccess, implode('; ', $copyJpg->errors));
        $this->assertSame('thumb.jpg', $copyJpg->savedName);
        $this->assertSame('image/jpeg', $copyJpg->mimeType);
        $this->assertSame(ConversionStatus::NOT_REQUESTED, $copyJpg->conversionStatus);
        $this->assertFileExists($copyJpg->fullPath);

        $copyWebp = $upload->processCopy('thumb.webp', 'image/webp', 70);
        $this->assertTrue($copyWebp->isSuccess, implode('; ', $copyWebp->errors));
        $this->assertSame('thumb.webp', $copyWebp->savedName);
        $this->assertSame('image/webp', $copyWebp->mimeType);
        $this->assertSame(ConversionStatus::APPLIED, $copyWebp->conversionStatus);
        $this->assertFileExists($copyWebp->fullPath);
        $this->assertSame('image/webp', mime_content_type($copyWebp->fullPath));

        $otherDirResult = $upload->processCopy('other.jpg', 'image/jpeg', 85, $this->tempDir . '/out_copy_2');
        $this->assertTrue($otherDirResult->isSuccess, implode('; ', $otherDirResult->errors));
        $this->assertSame($this->tempDir . '/out_copy_2/', $otherDirResult->path);
        $this->assertFileExists($otherDirResult->fullPath);

        $collision = $upload->processCopy('thumb.jpg', 'image/jpeg', 85);
        $this->assertFalse($collision->isSuccess);
        $this->assertContains('Не удалось переместить загруженный файл', $collision->errors);
        $this->assertFileExists($copyJpg->fullPath);

        $again = $upload->process();
        $this->assertSame($primary, $again);
        $this->assertTrue($upload->isProcessed());
        $this->assertFileExists($tempPath);

        $upload->cleanup();
        $this->assertDirectoryDoesNotExist($workspaceDir);
        @unlink($sourcePath);
    }
}
