<?php

namespace Arris\Toolkit\Tests;

use Arris\Toolkit\FileUpload;
use Arris\Toolkit\FileUpload\ErrorCode;
use Arris\Toolkit\FileUpload\ErrorMessages;
use Arris\Toolkit\FileUpload\Helper;
use Arris\Toolkit\FileUploadException;
use Arris\Toolkit\FileUploadResult;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class FileUploadTest extends TestCase
{
    protected function setUp(): void
    {
        // Reset static state before each test via reflection
        $reflection = new \ReflectionClass(FileUpload::class);

        $configProp = $reflection->getProperty('defaultConfig');
        $configProp->setAccessible(true);
        $configProp->setValue(null, []);
    }

    public function testFromFileCreatesNewInstance(): void
    {
        $file = [
            'name' => 'test.jpg',
            'type' => 'image/jpeg',
            'tmp_name' => '/tmp/phpXXXXXX',
            'error' => UPLOAD_ERR_OK,
            'size' => 1024,
        ];

        $a = FileUpload::fromFile($file);
        $b = FileUpload::fromFile($file);

        $this->assertNotSame($a, $b);
        $this->assertSame($file['name'], $a->getFile()['name']);
    }

    public function testFromFileSyncMultipleFiles(): void
    {
        $files = [
            'name' => ['0' => 'a.jpg', '1' => 'b.png'],
            'type' => ['0' => 'image/jpeg', '1' => 'image/png'],
            'tmp_name' => ['0' => '/tmp/phpA', '1' => '/tmp/phpB'],
            'error' => ['0' => UPLOAD_ERR_OK, '1' => UPLOAD_ERR_OK],
            'size' => ['0' => 1000, '1' => 2000],
        ];

        $uploadA = FileUpload::fromFile($files, 0);
        $uploadB = FileUpload::fromFile($files, 1);

        $this->assertSame('a.jpg', $uploadA->getFile()['name']);
        $this->assertSame('b.png', $uploadB->getFile()['name']);
    }

    public function testSetDefaultConfig(): void
    {
        FileUpload::setDefaultConfig([
            'targetPath' => '/var/www/uploads',
            'allowedMimeTypes' => ['image/jpeg'],
            'maxFileSize' => 5 * 1024 * 1024,
            'throwExceptions' => true,
        ]);

        $upload = FileUpload::fromFile([
            'name' => 'test.jpg',
            'type' => 'image/jpeg',
            'tmp_name' => '',
            'error' => UPLOAD_ERR_NO_FILE,
            'size' => 0,
        ]);

        $reflection = new \ReflectionClass($upload);
        $prop = $reflection->getProperty('throwExceptions');
        $prop->setAccessible(true);

        $this->assertTrue($prop->getValue($upload));
    }

    public function testSetDefaultConfigInvalidOption(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown option: foobar');

        FileUpload::setDefaultConfig([
            'foobar' => 'value',
        ]);
    }

    public function testApplyOption(): void
    {
        FileUpload::applyOption('targetPath', '/var/www/photos');
        FileUpload::applyOption('maxFileSize', 1024);
        FileUpload::applyOption('throwExceptions', true);

        $upload = FileUpload::fromFile([
            'name' => 'test.jpg',
            'type' => 'image/jpeg',
            'tmp_name' => '',
            'error' => UPLOAD_ERR_NO_FILE,
            'size' => 0,
        ]);

        $reflection = new \ReflectionClass($upload);
        $prop = $reflection->getProperty('throwExceptions');
        $prop->setAccessible(true);

        $this->assertTrue($prop->getValue($upload));
    }

    public function testApplyOptionInvalid(): void
    {
        $this->expectException(InvalidArgumentException::class);

        FileUpload::applyOption('nonexistent', 'value');
    }

    public function testFluentInterface(): void
    {
        $upload = FileUpload::fromFile([
            'name' => 'test.jpg',
            'type' => 'image/jpeg',
            'tmp_name' => '',
            'error' => UPLOAD_ERR_OK,
            'size' => 100,
        ]);

        $result = $upload
            ->setTargetPath('/uploads')
            ->allowMimeTypes(['image/jpeg'])
            ->setMaxFileSize(1024)
            ->setFilenameGenerator(fn() => 'generated.jpg')
            ->throwExceptions(false);

        $this->assertSame($upload, $result);
    }

    public function testSetTargetPathTrailingSlash(): void
    {
        $upload = FileUpload::fromFile([
            'name' => 'test.jpg',
            'type' => 'image/jpeg',
            'tmp_name' => '',
            'error' => UPLOAD_ERR_OK,
            'size' => 100,
        ]);

        $upload->setTargetPath('/var/www/uploads');

        $reflection = new \ReflectionClass($upload);
        $prop = $reflection->getProperty('targetPath');
        $prop->setAccessible(true);

        $this->assertSame('/var/www/uploads/', $prop->getValue($upload));
    }

    public function testSetMaxFileSizeZero(): void
    {
        $upload = FileUpload::fromFile([
            'name' => 'test.jpg',
            'type' => 'image/jpeg',
            'tmp_name' => '',
            'error' => UPLOAD_ERR_OK,
            'size' => 100,
        ]);

        $upload->setMaxFileSize(0);

        $reflection = new \ReflectionClass($upload);
        $prop = $reflection->getProperty('maxFileSize');
        $prop->setAccessible(true);

        $this->assertSame(PHP_INT_MAX, $prop->getValue($upload));
    }

    public function testSetMinFileSizeDefaultNull(): void
    {
        $upload = FileUpload::fromFile([
            'name' => 'test.jpg',
            'type' => 'image/jpeg',
            'tmp_name' => '',
            'error' => UPLOAD_ERR_OK,
            'size' => 100,
        ]);

        $reflection = new \ReflectionClass($upload);
        $prop = $reflection->getProperty('minFileSize');
        $prop->setAccessible(true);

        $this->assertNull($prop->getValue($upload));
    }

    public function testSetMinFileSizeFluent(): void
    {
        $upload = FileUpload::fromFile([
            'name' => 'test.jpg',
            'type' => 'image/jpeg',
            'tmp_name' => '',
            'error' => UPLOAD_ERR_OK,
            'size' => 100,
        ]);

        $result = $upload->setMinFileSize(1024);

        $this->assertSame($upload, $result);

        $reflection = new \ReflectionClass($upload);
        $prop = $reflection->getProperty('minFileSize');
        $prop->setAccessible(true);

        $this->assertSame(1024, $prop->getValue($upload));
    }

    public function testApplyOptionMinFileSize(): void
    {
        FileUpload::applyOption('minFileSize', 2048);

        $reflection = new \ReflectionClass(FileUpload::class);
        $prop = $reflection->getProperty('defaultConfig');
        $prop->setAccessible(true);

        $this->assertSame(2048, $prop->getValue(null)['minFileSize']);
    }

    public function testUploadedReturnsFileUploadResult(): void
    {
        $upload = FileUpload::fromFile([
            'name' => 'test.jpg',
            'type' => 'image/jpeg',
            'tmp_name' => '',
            'error' => UPLOAD_ERR_NO_FILE,
            'size' => 0,
        ]);

        $result = $upload->uploaded();

        $this->assertInstanceOf(\Arris\Toolkit\FileUploadResult::class, $result);
        $this->assertFalse($result->isSuccess);
        $this->assertSame('uploaded', $result->stage);
    }

    public function testUploadedEmptyFile(): void
    {
        $upload = FileUpload::fromFile([]);

        $result = $upload->uploaded();

        $this->assertFalse($result->isSuccess);
        $this->assertSame('uploaded', $result->stage);
        $this->assertContains('Файл не задан', $result->errors);
    }

    public function testUploadedNoTmpName(): void
    {
        $upload = FileUpload::fromFile([
            'name' => 'test.jpg',
            'type' => 'image/jpeg',
            'tmp_name' => '/tmp/nonexistent',
            'error' => UPLOAD_ERR_OK,
            'size' => 100,
        ]);

        $result = $upload->uploaded();

        $this->assertFalse($result->isSuccess);
        $this->assertContains('Файл не был загружен', $result->errors);
    }

    public function testUploadedUploadError(): void
    {
        $upload = FileUpload::fromFile([
            'name' => 'big.zip',
            'type' => 'application/zip',
            'tmp_name' => '',
            'error' => UPLOAD_ERR_INI_SIZE,
            'size' => 0,
        ]);

        $result = $upload->uploaded();

        $this->assertFalse($result->isSuccess);
        $this->assertSame('uploaded', $result->stage);
        $this->assertNotEmpty($result->errors);
    }

    public function testIsUploadedAlias(): void
    {
        $upload = FileUpload::fromFile([
            'name' => 'test.jpg',
            'type' => 'image/jpeg',
            'tmp_name' => '',
            'error' => UPLOAD_ERR_NO_FILE,
            'size' => 0,
        ]);

        $a = $upload->uploaded();
        $b = $upload->is_uploaded();

        $this->assertSame($a->isSuccess, $b->isSuccess);
        $this->assertSame($a->errors, $b->errors);
    }

    public function testProcessWithoutTargetPath(): void
    {
        $upload = FileUpload::fromFile([
            'name' => 'test.jpg',
            'type' => 'image/jpeg',
            'tmp_name' => '',
            'error' => UPLOAD_ERR_OK,
            'size' => 100,
        ]);

        $result = $upload->process();

        $this->assertFalse($result->isSuccess);
        $this->assertSame('processed', $result->stage);
        $this->assertNotEmpty($result->errors);
    }

    public function testGetErrors(): void
    {
        $upload = FileUpload::fromFile([
            'name' => 'test.jpg',
            'type' => 'image/jpeg',
            'tmp_name' => '',
            'error' => UPLOAD_ERR_NO_FILE,
            'size' => 0,
        ]);

        $upload->process();

        $this->assertIsArray($upload->getErrors());
        $this->assertNotEmpty($upload->getErrors());
    }

    public function testGetFile(): void
    {
        $file = [
            'name' => 'test.jpg',
            'type' => 'image/jpeg',
            'tmp_name' => '/tmp/phpXXXXXX',
            'error' => UPLOAD_ERR_OK,
            'size' => 1024,
        ];

        $upload = FileUpload::fromFile($file, 0);

        $this->assertSame('test.jpg', $upload->getFile()['name']);
        $this->assertSame('image/jpeg', $upload->getFile()['type']);
    }

    public function testGetFileIndex(): void
    {
        $upload = FileUpload::fromFile([
            'name' => ['0' => 'a.jpg', '1' => 'b.png'],
            'type' => ['0' => 'image/jpeg', '1' => 'image/png'],
            'tmp_name' => ['0' => '/tmp/phpA', '1' => '/tmp/phpB'],
            'error' => ['0' => UPLOAD_ERR_OK, '1' => UPLOAD_ERR_OK],
            'size' => ['0' => 1000, '1' => 2000],
        ], 1);

        $this->assertSame(1, $upload->getFileIndex());
    }

    public function testWithFile(): void
    {
        $upload = FileUpload::fromFile([
            'name' => 'original.jpg',
            'type' => 'image/jpeg',
            'tmp_name' => '/tmp/phpA',
            'error' => UPLOAD_ERR_OK,
            'size' => 100,
        ]);

        $newUpload = $upload->withFile([
            'name' => 'replaced.png',
            'type' => 'image/png',
            'tmp_name' => '/tmp/phpB',
            'error' => UPLOAD_ERR_OK,
            'size' => 200,
        ]);

        $this->assertSame('replaced.png', $newUpload->getFile()['name']);
        $this->assertSame('original.jpg', $upload->getFile()['name']);
    }

    public function testThrowExceptionsTrue(): void
    {
        $upload = FileUpload::fromFile([
            'name' => 'test.jpg',
            'type' => 'image/jpeg',
            'tmp_name' => '',
            'error' => UPLOAD_ERR_OK,
            'size' => 100,
        ]);

        $upload->setTargetPath('/nonexistent/path')->throwExceptions(true);

        $this->expectException(FileUploadException::class);
        $upload->process();
    }

    public function testValidatedFlagDefaultFalse(): void
    {
        $upload = FileUpload::fromFile([
            'name' => 'test.jpg',
            'type' => 'image/jpeg',
            'tmp_name' => '',
            'error' => UPLOAD_ERR_OK,
            'size' => 100,
        ]);

        $reflection = new \ReflectionClass($upload);
        $prop = $reflection->getProperty('validated');
        $prop->setAccessible(true);

        $this->assertFalse($prop->getValue($upload));
    }

    public function testWithFileResetsValidatedFlag(): void
    {
        $upload = FileUpload::fromFile([
            'name' => 'test.jpg',
            'type' => 'image/jpeg',
            'tmp_name' => '',
            'error' => UPLOAD_ERR_OK,
            'size' => 100,
        ]);

        $reflection = new \ReflectionClass($upload);
        $prop = $reflection->getProperty('validated');
        $prop->setAccessible(true);

        // Simulate that uploaded() validated successfully
        $prop->setValue($upload, true);
        $this->assertTrue($prop->getValue($upload));

        // withFile() should reset
        $newUpload = $upload->withFile([
            'name' => 'other.png',
            'type' => 'image/png',
            'tmp_name' => '',
            'error' => UPLOAD_ERR_OK,
            'size' => 200,
        ]);

        $this->assertFalse($prop->getValue($newUpload));
    }

    public function testProcessSkipsValidationWhenAlreadyValidated(): void
    {
        // Создаём временный файл, чтобы mime_content_type() не падал
        $tmpFile = tempnam(sys_get_temp_dir(), 'upload_test_');
        file_put_contents($tmpFile, 'fake image data');

        $upload = FileUpload::fromFile([
            'name' => 'test.jpg',
            'type' => 'image/jpeg',
            'tmp_name' => $tmpFile,
            'error' => UPLOAD_ERR_OK,
            'size' => 100,
        ]);

        $targetDir = '/tmp/upload_test_dir_' . getmypid();
        $upload->setTargetPath($targetDir)->useTempWorkspace(true);

        $reflection = new \ReflectionClass($upload);
        $prop = $reflection->getProperty('validated');
        $prop->setAccessible(true);

        // Simulate that uploaded() already validated
        $prop->setValue($upload, true);

        // process() should skip validate() and go straight to file operations
        $result = $upload->process();

        $this->assertTrue($result->isSuccess, implode('; ', $result->errors));
        $this->assertSame([], $result->errors);
        $this->assertFileExists($result->fullPath);

        foreach ($result->errors as $error) {
            $this->assertStringNotContainsString('Файл не был загружен', $error);
            $this->assertStringNotContainsString('Недопустимый тип', $error);
            $this->assertStringNotContainsString('Файл слишком большой', $error);
        }

        $upload->cleanup();
        @unlink($result->fullPath);
        @unlink($tmpFile);
        @rmdir($targetDir);
    }

    public function testProcessRunsValidationWhenNotValidated(): void
    {
        // No allowedMimeTypes set → validate() should pass MIME check
        $upload = FileUpload::fromFile([
            'name' => 'test.jpg',
            'type' => 'image/jpeg',
            'tmp_name' => '',
            'error' => UPLOAD_ERR_OK,
            'size' => 100,
        ]);

        $upload->setTargetPath('/tmp');
        $result = $upload->process();

        $this->assertFalse($result->isSuccess);
        // Error should be about is_uploaded_file (basic check in validate), not about file move
        $this->assertContains('Файл не был загружен', $result->errors);
    }

    public function testUploadedReturnsRealMimeType(): void
    {
        // uploaded() should use mime_content_type() instead of browser-provided type
        // This can only be tested when is_uploaded_file() returns true (integration test)
        // Here we verify the method doesn't crash when basic checks fail
        $upload = FileUpload::fromFile([
            'name' => 'test.jpg',
            'type' => 'image/jpeg',
            'tmp_name' => '',
            'error' => UPLOAD_ERR_NO_FILE,
            'size' => 0,
        ]);

        $result = $upload->uploaded();

        $this->assertFalse($result->isSuccess);
        $this->assertSame('uploaded', $result->stage);
    }

    public function testGetErrorStackReturnsCodesAfterProcess(): void
    {
        $upload = FileUpload::fromFile([
            'name' => 'test.jpg',
            'type' => 'image/jpeg',
            'tmp_name' => '',
            'error' => UPLOAD_ERR_OK,
            'size' => 100,
        ]);

        $upload->process();

        $stack = $upload->getErrorStack();

        $this->assertIsArray($stack);
        $this->assertNotEmpty($stack);
        $this->assertArrayHasKey('code', $stack[0]);
        $this->assertInstanceOf(ErrorCode::class, $stack[0]['code']);
    }

    public function testGetErrorsResolvesViaTranslator(): void
    {
        ErrorMessages::setMessage(ErrorCode::FILE_NOT_SET, 'Нет файла!');

        $upload = FileUpload::fromFile([]);
        $upload->uploaded(); // заполняет errorStack

        $errors = $upload->getErrors();

        $this->assertContains('Нет файла!', $errors);

        ErrorMessages::reset();
    }

    public function testErrorStackEmptyByDefault(): void
    {
        $upload = FileUpload::fromFile([
            'name' => 'test.jpg',
            'type' => 'image/jpeg',
            'tmp_name' => '',
            'error' => UPLOAD_ERR_OK,
            'size' => 100,
        ]);

        $this->assertEmpty($upload->getErrorStack());
    }

    public function testFilenameGeneratorReceivesSourceResult(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'upload_test_');
        $image = imagecreatetruecolor(2, 2);
        imagejpeg($image, $tmpFile, 95);
        imagedestroy($image);

        $targetDir = '/tmp/upload_test_dir_' . getmypid();
        @mkdir($targetDir, 0755, true);

        $capturedSource = null;
        $generator = function (FileUploadResult $source) use (&$capturedSource): string {
            $capturedSource = $source;
            return 'generated_from_source.jpg';
        };

        $upload = FileUpload::fromFile([
            'name' => 'photo.png',
            'type' => 'image/png',
            'tmp_name' => $tmpFile,
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($tmpFile),
        ]);

        $upload->setTargetPath($targetDir)
            ->setFilenameGenerator($generator)
            ->useTempWorkspace(true);

        // Simulate already-validated state to exercise ensureUploadedResult()
        $reflection = new \ReflectionClass($upload);
        $validatedProp = $reflection->getProperty('validated');
        $validatedProp->setAccessible(true);
        $validatedProp->setValue($upload, true);

        $result = $upload->process();

        $this->assertTrue($result->isSuccess, implode('; ', $result->errors));

        // Генератор был вызван с дескриптором источника (tmpName — рабочая копия)
        $this->assertInstanceOf(FileUploadResult::class, $capturedSource);
        $this->assertTrue($capturedSource->isSuccess);
        $this->assertSame('uploaded', $capturedSource->stage);
        $this->assertSame('photo.png', $capturedSource->originalName);
        $this->assertSame('image/jpeg', $capturedSource->mimeType);
        $this->assertNotSame($tmpFile, $capturedSource->tmpName);
        $this->assertFileExists($capturedSource->tmpName);
        $this->assertSame('photo.png', $capturedSource->relativePath);
        $this->assertSame('jpg', $capturedSource->extension);
        $this->assertIsInt($capturedSource->width);
        $this->assertIsInt($capturedSource->height);
        $this->assertSame([], $result->errors);

        $upload->cleanup();
        @unlink($result->fullPath);
        @unlink($tmpFile);
        @rmdir($targetDir);
    }

    public function testSetTargetPathEmptyThrows(): void
    {
        $upload = FileUpload::fromFile([]);

        $this->expectException(InvalidArgumentException::class);
        $upload->setTargetPath('   ');
    }

    public function testDefaultFilenameGeneratorUsesContentMime(): void
    {
        $upload = FileUpload::fromFile([
            'name' => 'photo.webp',
            'type' => 'image/webp',
            'tmp_name' => '',
            'error' => UPLOAD_ERR_OK,
            'size' => 100,
        ]);
        $upload->setTargetPath('/tmp/upload_default_name_' . getmypid());

        $source = new FileUploadResult(
            isSuccess: true,
            stage: FileUploadResult::STAGE_UPLOADED,
            originalName: 'photo.webp',
            mimeType: 'image/jpeg',
            extension: 'jpg',
        );

        $reflection = new \ReflectionMethod($upload, 'generateFilename');
        $reflection->setAccessible(true);
        $filename = $reflection->invoke($upload, $source);

        $this->assertMatchesRegularExpression('/^\d{4}_\d{2}_\d{2}__[0-9a-f.]+\\.jpg$/i', $filename);
        $this->assertStringNotContainsString('photo', $filename);
    }

    public function testDefaultFilenameGeneratorFallsBackToSanitizedOriginalExtension(): void
    {
        $upload = FileUpload::fromFile([
            'name' => 'archive.TAR.GZ',
            'type' => 'application/octet-stream',
            'tmp_name' => '',
            'error' => UPLOAD_ERR_OK,
            'size' => 100,
        ]);

        $source = new FileUploadResult(
            isSuccess: true,
            stage: FileUploadResult::STAGE_UPLOADED,
            originalName: 'archive.TAR.GZ',
            relativePath: 'archive.TAR.GZ',
            mimeType: null,
            extension: null,
        );

        $reflection = new \ReflectionMethod($upload, 'generateFilename');
        $reflection->setAccessible(true);
        $filename = $reflection->invoke($upload, $source);

        $this->assertStringEndsWith('.gz', $filename);
    }

    public function testDefaultFilenameGeneratorUnknownMimeUsesBin(): void
    {
        $upload = FileUpload::fromFile([
            'name' => 'data.bin',
            'type' => 'application/octet-stream',
            'tmp_name' => '',
            'error' => UPLOAD_ERR_OK,
            'size' => 100,
        ]);

        $source = new FileUploadResult(
            isSuccess: true,
            stage: FileUploadResult::STAGE_UPLOADED,
            originalName: 'data.bin',
            mimeType: 'application/x-unknown',
            extension: 'bin',
        );

        $reflection = new \ReflectionMethod($upload, 'generateFilename');
        $reflection->setAccessible(true);
        $filename = $reflection->invoke($upload, $source);

        $this->assertStringEndsWith('.bin', $filename);
    }

    public function testWithFileResetsUploadCaches(): void
    {
        $upload = FileUpload::fromFile([
            'name' => 'test.jpg',
            'type' => 'image/jpeg',
            'tmp_name' => '/tmp/phpXXXXXX',
            'error' => UPLOAD_ERR_OK,
            'size' => 100,
        ]);

        $reflection = new \ReflectionClass($upload);
        $uploadedResultProp = $reflection->getProperty('uploadedResult');
        $uploadedResultProp->setAccessible(true);
        $detectedMimeProp = $reflection->getProperty('detectedMimeType');
        $detectedMimeProp->setAccessible(true);
        $isProcessedProp = $reflection->getProperty('isProcessed');
        $isProcessedProp->setAccessible(true);
        $processedResultProp = $reflection->getProperty('processedResult');
        $processedResultProp->setAccessible(true);

        // Populate caches via reflection (simulating a prior uploaded()/process() call)
        $uploadedResultProp->setValue($upload, new FileUploadResult(isSuccess: true, stage: FileUploadResult::STAGE_UPLOADED));
        $detectedMimeProp->setValue($upload, 'image/jpeg');
        $isProcessedProp->setValue($upload, true);
        $processedResultProp->setValue($upload, new FileUploadResult(isSuccess: true, stage: FileUploadResult::STAGE_PROCESSED));

        $newUpload = $upload->withFile([
            'name' => 'new.png',
            'type' => 'image/png',
            'tmp_name' => '/tmp/phpYYYYYY',
            'error' => UPLOAD_ERR_OK,
            'size' => 200,
        ]);

        $this->assertNull($uploadedResultProp->getValue($newUpload));
        $this->assertNull($detectedMimeProp->getValue($newUpload));
        $this->assertFalse($isProcessedProp->getValue($newUpload));
        $this->assertNull($processedResultProp->getValue($newUpload));
        $this->assertFalse($newUpload->isProcessed());
        // Original instance untouched
        $this->assertNotNull($uploadedResultProp->getValue($upload));
        $this->assertNotNull($detectedMimeProp->getValue($upload));
    }

    public function testUploadedMapsPhpUploadErrorCodeAndLastError(): void
    {
        $cases = [
            [UPLOAD_ERR_INI_SIZE, ErrorCode::UPLOAD_ERR_INI_SIZE],
            [UPLOAD_ERR_NO_FILE, ErrorCode::UPLOAD_ERR_NO_FILE],
            [UPLOAD_ERR_PARTIAL, ErrorCode::UPLOAD_ERR_PARTIAL],
        ];

        foreach ($cases as [$phpError, $expectedCode]) {
            $upload = FileUpload::fromFile([
                'name' => 'file.bin',
                'type' => 'application/octet-stream',
                'tmp_name' => '',
                'error' => $phpError,
                'size' => 0,
            ]);

            $result = $upload->uploaded();

            $this->assertFalse($result->isSuccess);
            $stack = $upload->getErrorStack();
            $this->assertSame($expectedCode, $stack[0]['code']);
            $this->assertNotNull($result->lastError);
            $this->assertSame($result->errors[0], $result->lastError);
        }

        $empty = FileUpload::fromFile([]);
        $emptyResult = $empty->uploaded();
        $this->assertSame(ErrorCode::FILE_NOT_SET, $empty->getErrorStack()[0]['code']);
        $this->assertSame($emptyResult->errors[0], $emptyResult->lastError);
    }

    public function testNegativeMaxFileSizeFallsBackToIniLimit(): void
    {
        $upload = FileUpload::fromFile([]);
        $upload->setMaxFileSize(-1);

        $reflection = new \ReflectionClass($upload);
        $prop = $reflection->getProperty('maxFileSize');
        $prop->setAccessible(true);

        $ini = Helper::getIniValue('upload_max_filesize');
        $expected = $ini > 0 ? $ini : PHP_INT_MAX;
        $this->assertSame($expected, $prop->getValue($upload));
    }

    public function testInvalidMaxFileSizeOptionFallsBackToIniLimit(): void
    {
        FileUpload::setDefaultConfig(['maxFileSize' => 'not-a-number']);
        $upload = FileUpload::fromFile([]);

        $reflection = new \ReflectionClass($upload);
        $prop = $reflection->getProperty('maxFileSize');
        $prop->setAccessible(true);

        $ini = Helper::getIniValue('upload_max_filesize');
        $expected = $ini > 0 ? $ini : PHP_INT_MAX;
        $this->assertSame($expected, $prop->getValue($upload));
    }

    public function testTargetImageQualityIsClampedFromConfig(): void
    {
        $file = [
            'name' => 'test.jpg',
            'type' => 'image/jpeg',
            'tmp_name' => '/tmp/phpXXXXXX',
            'error' => UPLOAD_ERR_OK,
            'size' => 100,
        ];

        $reflection = new \ReflectionClass(FileUpload::class);
        $prop = $reflection->getProperty('targetImageQuality');
        $prop->setAccessible(true);

        $high = new FileUpload($file, null, ['targetImageQuality' => 150]);
        $this->assertSame(100, $prop->getValue($high));

        $low = new FileUpload($file, null, ['targetImageQuality' => -10]);
        $this->assertSame(0, $prop->getValue($low));
    }

    public function testPreserveTempFileOptionFromDefaultConfigAndInstanceOverride(): void
    {
        $reflection = new \ReflectionClass(FileUpload::class);
        $prop = $reflection->getProperty('preserveTempFile');
        $prop->setAccessible(true);

        FileUpload::setDefaultConfig(['preserveTempFile' => true]);
        $fromDefault = FileUpload::fromFile([]);
        $this->assertTrue($prop->getValue($fromDefault));

        $overriddenInConfig = new FileUpload(null, null, ['preserveTempFile' => false]);
        $this->assertFalse($prop->getValue($overriddenInConfig));

        $overriddenBySetter = FileUpload::fromFile([])->preserveTempFile(false);
        $this->assertFalse($prop->getValue($overriddenBySetter));

        FileUpload::applyOption('preserveTempFile', false);
        $this->assertFalse($prop->getValue(FileUpload::fromFile([])));
    }

    public function testUseTempWorkspaceOptionDefaultsAndOverride(): void
    {
        $reflection = new \ReflectionClass(FileUpload::class);
        $prop = $reflection->getProperty('useTempWorkspace');
        $prop->setAccessible(true);

        $default = FileUpload::fromFile([]);
        $this->assertFalse($prop->getValue($default));
        $this->assertFalse($default->isTempWorkspaceEnabled());
        $this->assertNull($default->getTempPath());
        $default->cleanup(); // no-op без workspace
        $default->destroy();  // алиас cleanup()

        FileUpload::setDefaultConfig(['useTempWorkspace' => true]);
        $fromDefault = FileUpload::fromFile([]);
        $this->assertTrue($prop->getValue($fromDefault));
        $this->assertTrue($fromDefault->isTempWorkspaceEnabled());

        $overriddenInConfig = new FileUpload(null, null, ['useTempWorkspace' => false]);
        $this->assertFalse($prop->getValue($overriddenInConfig));

        $same = $default->useTempWorkspace(true);
        $this->assertSame($default, $same);
        $this->assertTrue($prop->getValue($default));

        $default->useTempWorkspace(false);
        $this->assertFalse($prop->getValue($default));

        FileUpload::applyOption('useTempWorkspace', false);
        $this->assertFalse($prop->getValue(FileUpload::fromFile([])));
    }

    public function testProcessCopyThrowsRuntimeExceptionWhenTempWorkspaceDisabled(): void
    {
        $upload = FileUpload::fromFile([]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('processCopy() requires useTempWorkspace(true)');
        $upload->processCopy('copy.jpg');
    }
}
