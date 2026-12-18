<?php

namespace Arris\Toolkit\Tests;

use PHPUnit\Framework\TestCase;

class HttpUploadIntegrationTest extends TestCase
{
    private static $serverProcess = null;
    private static array $serverPipes = [];
    private static int $port = 0;
    private static string $targetDir = '';
    private static string $serverLog = '';
    private static ?string $skipReason = null;

    public static function setUpBeforeClass(): void
    {
        if (!extension_loaded('gd')) {
            self::$skipReason = 'GD extension required';
            return;
        }
        if (!extension_loaded('curl')) {
            self::$skipReason = 'curl extension required';
            return;
        }

        $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($sock === false) {
            self::$skipReason = 'Cannot allocate local TCP port: ' . $errstr;
            return;
        }
        $name = stream_socket_get_name($sock, false);
        fclose($sock);
        self::$port = (int)substr((string)strrchr((string)$name, ':'), 1);

        self::$targetDir = sys_get_temp_dir() . '/fileupload_http_target_' . uniqid();
        if (!mkdir(self::$targetDir, 0755, true)) {
            self::$skipReason = 'Cannot create target directory';
            return;
        }

        self::$serverLog = sys_get_temp_dir() . '/fileupload_http_server_' . uniqid() . '.log';
        $router = __DIR__ . '/fixtures/upload_server.php';
        $env = array_merge(getenv(), ['FILEUPLOAD_TEST_TARGET_DIR' => self::$targetDir]);

        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', self::$serverLog, 'a'],
            2 => ['file', self::$serverLog, 'a'],
        ];

        self::$serverProcess = @proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, $router],
            $descriptors,
            self::$serverPipes,
            dirname(__DIR__),
            $env
        );

        if (!is_resource(self::$serverProcess)) {
            self::$skipReason = 'Cannot start php -S server';
            self::cleanupTargetDir();
            return;
        }

        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $fp = @fsockopen('127.0.0.1', self::$port, $e, $s, 0.1);
            if ($fp !== false) {
                fclose($fp);
                return;
            }
            usleep(50_000);
        }

        self::$skipReason = 'php -S server did not start: ' . @file_get_contents(self::$serverLog);
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$serverProcess)) {
            @proc_terminate(self::$serverProcess);
            @proc_close(self::$serverProcess);
        }
        self::$serverProcess = null;

        self::cleanupTargetDir();

        if (self::$targetDir !== '' && is_dir(self::$targetDir)) {
            @rmdir(self::$targetDir);
        }
        if (self::$serverLog !== '') {
            @unlink(self::$serverLog);
        }
    }

    protected function setUp(): void
    {
        if (self::$skipReason !== null) {
            $this->markTestSkipped(self::$skipReason);
        }
        self::cleanupTargetDir();
    }

    private static function cleanupTargetDir(): void
    {
        if (self::$targetDir === '' || !is_dir(self::$targetDir)) {
            return;
        }
        foreach (scandir(self::$targetDir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = self::$targetDir . '/' . $entry;
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    private function createImageFile(string $format, string $extension): string
    {
        $path = sys_get_temp_dir() . '/fileupload_http_source_' . uniqid() . '.' . $extension;
        $image = imagecreatetruecolor(16, 12);

        if ($format === 'jpeg') {
            imagejpeg($image, $path, 90);
        } elseif ($format === 'webp') {
            if (!function_exists('imagewebp')) {
                imagedestroy($image);
                $this->markTestSkipped('GD WebP support required');
            }
            imagewebp($image, $path, 90);
        } elseif ($format === 'png') {
            imagepng($image, $path);
        } else {
            imagedestroy($image);
            $this->fail('Unknown format: ' . $format);
        }

        imagedestroy($image);
        return $path;
    }

    private function upload(string $scenario, string $sourcePath, string $clientName, string $clientMime): array
    {
        $curl = curl_init('http://127.0.0.1:' . self::$port . '/');
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_POSTFIELDS => [
                'scenario' => $scenario,
                'file' => new \CURLFile($sourcePath, $clientMime, $clientName),
            ],
        ]);

        $body = curl_exec($curl);
        $error = curl_error($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        if ($body === false) {
            $this->fail('HTTP request failed: ' . $error);
        }
        if ($status !== 200) {
            $this->fail('HTTP status ' . $status . ': ' . $body);
        }

        $decoded = json_decode($body, true);
        $this->assertIsArray($decoded, 'Unexpected response: ' . $body);

        return $decoded;
    }

    private function assertNoTempFilesLeft(): void
    {
        $tempFiles = glob(self::$targetDir . '/.upload_*.tmp') ?: [];
        $this->assertSame([], $tempFiles, 'Conversion temp files must be cleaned up');
    }

    public function testJpegNamedWebpWithoutConversionIsSavedAsJpg(): void
    {
        $source = $this->createImageFile('jpeg', 'jpg');
        try {
            $data = $this->upload('same_jpeg', $source, 'photo.webp', 'image/webp');
        } finally {
            @unlink($source);
        }

        $this->assertTrue($data['isSuccess'], json_encode($data['errors']));
        $this->assertSame('image/jpeg', $data['mimeType']);
        $this->assertSame('jpg', $data['extension']);
        $this->assertStringEndsWith('.jpg', $data['savedName']);
        $this->assertSame('not_requested', $data['conversionStatus']);
        $this->assertNull($data['conversionErrorCode']);
        $this->assertFileExists($data['fullPath']);
        $this->assertSame('image/jpeg', mime_content_type($data['fullPath']));
        $this->assertNoTempFilesLeft();
    }

    public function testJpegNamedWebpIsConvertedToPng(): void
    {
        $source = $this->createImageFile('jpeg', 'jpg');
        try {
            $data = $this->upload('convert_png', $source, 'photo.webp', 'image/webp');
        } finally {
            @unlink($source);
        }

        $this->assertTrue($data['isSuccess'], json_encode($data['errors']));
        $this->assertSame('image/png', $data['mimeType']);
        $this->assertSame('png', $data['extension']);
        $this->assertStringEndsWith('.png', $data['savedName']);
        $this->assertSame('applied', $data['conversionStatus']);
        $this->assertNull($data['conversionErrorCode']);
        $this->assertSame([], $data['errors']);
        $this->assertFileExists($data['fullPath']);
        $this->assertSame('image/png', mime_content_type($data['fullPath']));
        $this->assertNoTempFilesLeft();
    }

    public function testWebpNamedJpegIsConvertedToJpg(): void
    {
        $source = $this->createImageFile('webp', 'webp');
        try {
            $data = $this->upload('convert_jpeg', $source, 'photo.jpeg', 'image/jpeg');
        } finally {
            @unlink($source);
        }

        $this->assertTrue($data['isSuccess'], json_encode($data['errors']));
        $this->assertSame('image/jpeg', $data['mimeType']);
        $this->assertSame('jpg', $data['extension']);
        $this->assertStringEndsWith('.jpg', $data['savedName']);
        $this->assertSame('applied', $data['conversionStatus']);
        $this->assertSame('image/jpeg', mime_content_type($data['fullPath']));
        $this->assertNoTempFilesLeft();
    }

    public function testDeferredListKeepsOriginalFile(): void
    {
        $source = $this->createImageFile('jpeg', 'jpg');
        try {
            $data = $this->upload('defer_list', $source, 'photo.webp', 'image/webp');
        } finally {
            @unlink($source);
        }

        $this->assertTrue($data['isSuccess'], json_encode($data['errors']));
        $this->assertSame('image/jpeg', $data['mimeType']);
        $this->assertSame('jpg', $data['extension']);
        $this->assertStringEndsWith('.jpg', $data['savedName']);
        $this->assertSame('deferred', $data['conversionStatus']);
        $this->assertSame('conversion_deferred', $data['conversionErrorCode']);
        $this->assertSame([], $data['errors']);
        $this->assertFileExists($data['fullPath']);
        $this->assertSame('image/jpeg', mime_content_type($data['fullPath']));
        $this->assertNoTempFilesLeft();
    }

    public function testDeferredCallbackKeepsOriginalFile(): void
    {
        $source = $this->createImageFile('jpeg', 'jpg');
        try {
            $data = $this->upload('defer_callback', $source, 'photo.jpg', 'image/jpeg');
        } finally {
            @unlink($source);
        }

        $this->assertTrue($data['isSuccess'], json_encode($data['errors']));
        $this->assertSame('image/jpeg', $data['mimeType']);
        $this->assertSame('jpg', $data['extension']);
        $this->assertSame('deferred', $data['conversionStatus']);
        $this->assertSame('conversion_deferred', $data['conversionErrorCode']);
        $this->assertSame([], $data['errors']);
        $this->assertFileExists($data['fullPath']);
        $this->assertSame('image/jpeg', mime_content_type($data['fullPath']));
        $this->assertNoTempFilesLeft();
    }

    public function testFailedCallbackKeepsOriginalFileAsSoftError(): void
    {
        $source = $this->createImageFile('jpeg', 'jpg');
        try {
            $data = $this->upload('fail_callback', $source, 'photo.jpg', 'image/jpeg');
        } finally {
            @unlink($source);
        }

        $this->assertTrue($data['isSuccess'], json_encode($data['errors']));
        $this->assertSame('image/jpeg', $data['mimeType']);
        $this->assertSame('jpg', $data['extension']);
        $this->assertSame('failed', $data['conversionStatus']);
        $this->assertSame('conversion_failed', $data['conversionErrorCode']);
        $this->assertSame([], $data['errors']);
        $this->assertFileExists($data['fullPath']);
        $this->assertSame('image/jpeg', mime_content_type($data['fullPath']));
        $this->assertNoTempFilesLeft();
    }

    public function testUnsupportedTargetIsSoftErrorAndKeepsOriginal(): void
    {
        $source = $this->createImageFile('jpeg', 'jpg');
        try {
            $data = $this->upload('unsupported_target', $source, 'photo.jpg', 'image/jpeg');
        } finally {
            @unlink($source);
        }

        $this->assertTrue($data['isSuccess'], json_encode($data['errors']));
        $this->assertSame('image/jpeg', $data['mimeType']);
        $this->assertSame('jpg', $data['extension']);
        $this->assertSame('failed', $data['conversionStatus']);
        $this->assertSame('conversion_unsupported', $data['conversionErrorCode']);
        $this->assertSame([], $data['errors']);
        $this->assertFileExists($data['fullPath']);
        $this->assertNoTempFilesLeft();
    }

    public function testValidateThenProcessDoesNotRunValidatorsTwice(): void
    {
        $source = $this->createImageFile('jpeg', 'jpg');
        try {
            $data = $this->upload('validate_then_process', $source, 'photo.jpg', 'image/jpeg');
        } finally {
            @unlink($source);
        }

        $this->assertSame(1, $data['validatorCalls']);
        $this->assertTrue($data['result']['isSuccess'], json_encode($data['result']['errors']));
        $this->assertSame('image/png', $data['result']['mimeType']);
        $this->assertSame('applied', $data['result']['conversionStatus']);
        $this->assertNoTempFilesLeft();
    }

    public function testValidatorExceptionDoesNotEscapeUploaded(): void
    {
        $source = $this->createImageFile('jpeg', 'jpg');
        try {
            $data = $this->upload('validator_throw', $source, 'photo.jpg', 'image/jpeg');
        } finally {
            @unlink($source);
        }

        $this->assertFalse($data['isSuccess']);
        $this->assertNotEmpty($data['errors']);
        $this->assertStringContainsString('validator boom', implode(' | ', $data['errors']));
    }

    public function testCustomConverterApplied(): void
    {
        $source = $this->createImageFile('jpeg', 'jpg');
        try {
            $data = $this->upload('custom_convert', $source, 'photo.jpg', 'image/jpeg');
        } finally {
            @unlink($source);
        }

        $this->assertTrue($data['isSuccess'], json_encode($data['errors']));
        $this->assertSame('image/png', $data['mimeType']);
        $this->assertSame('png', $data['extension']);
        $this->assertSame('applied', $data['conversionStatus']);
        $this->assertNull($data['conversionErrorCode']);
        $this->assertSame('image/png', mime_content_type($data['fullPath']));
        $this->assertNoTempFilesLeft();
    }

    public function testCustomGeneratorCollisionDoesNotOverwriteExistingFile(): void
    {
        $sourceA = $this->createImageFile('jpeg', 'jpg');
        $sourceB = $this->createImageFile('jpeg', 'jpg');

        try {
            $first = $this->upload('fixed_generator', $sourceA, 'a.jpg', 'image/jpeg');
            $this->assertTrue($first['isSuccess'], json_encode($first['errors']));
            $hashBefore = md5_file($first['fullPath']);

            $second = $this->upload('fixed_generator', $sourceB, 'b.jpg', 'image/jpeg');
            $this->assertFalse($second['isSuccess']);
            $this->assertStringContainsString('Не удалось переместить загруженный файл', implode(' | ', $second['errors']));
            $this->assertFileExists($first['fullPath']);
            $this->assertSame($hashBefore, md5_file($first['fullPath']));
            $this->assertNoTempFilesLeft();
        } finally {
            @unlink($sourceA);
            @unlink($sourceB);
        }
    }

    public function testUploadAndValidatorUseActualFileSizeFromDisk(): void
    {
        $source = $this->createImageFile('jpeg', 'jpg');
        $actualSize = filesize($source);
        try {
            $data = $this->upload('fake_client_size', $source, 'photo.jpg', 'image/jpeg');
        } finally {
            @unlink($source);
        }

        $this->assertTrue($data['uploaded']['isSuccess'], json_encode($data['uploaded']['errors']));
        $this->assertGreaterThan(1, $data['uploaded']['size']);
        $this->assertGreaterThan(1, $data['validatorSawSize']);
        $this->assertTrue($data['processed']['isSuccess'], json_encode($data['processed']['errors']));
        $this->assertSame($actualSize, $data['processed']['size']);
    }

    public function testProcessAfterFailedUploadedDoesNotRerunValidators(): void
    {
        $source = $this->createImageFile('jpeg', 'jpg');
        try {
            $data = $this->upload('validator_fail_then_process', $source, 'photo.jpg', 'image/jpeg');
        } finally {
            @unlink($source);
        }

        $this->assertSame(1, $data['validatorCalls']);
        $this->assertFalse($data['uploaded']['isSuccess']);
        $this->assertFalse($data['processed']['isSuccess']);
        $this->assertStringContainsString('validator-failed', implode(' | ', $data['processed']['errors']));
    }

    public function testProcessAfterFailedValidateDoesNotRerunValidators(): void
    {
        $source = $this->createImageFile('jpeg', 'jpg');
        try {
            $data = $this->upload('validate_fail_then_process', $source, 'photo.jpg', 'image/jpeg');
        } finally {
            @unlink($source);
        }

        $this->assertSame(1, $data['validatorCalls']);
        $this->assertFalse($data['valid']);
        $this->assertFalse($data['processed']['isSuccess']);
        $this->assertStringContainsString('validator-failed', implode(' | ', $data['processed']['errors']));
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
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

    public function testProcessCopyCreatesAdditionalFileFromWorkspace(): void
    {
        $source = $this->createImageFile('jpeg', 'jpg');
        try {
            $data = $this->upload('process_copy', $source, 'photo.jpg', 'image/jpeg');
        } finally {
            @unlink($source);
        }

        $this->assertTrue($data['primary']['isSuccess'], json_encode($data['primary']['errors']));
        $this->assertTrue($data['copy']['isSuccess'], json_encode($data['copy']['errors']));
        $this->assertTrue($data['isProcessed']);
        $this->assertSame('image/png', $data['primary']['mimeType']);
        $this->assertSame('image/jpeg', $data['copy']['mimeType']);
        $this->assertSame('thumb.jpg', $data['copy']['savedName']);
        $this->assertFileExists($data['primary']['fullPath']);
        $this->assertFileExists($data['copy']['fullPath']);
        $this->assertNoTempFilesLeft();
    }

    public function testTempWorkspaceAutoDeletedAfterRequest(): void
    {
        $source = $this->createImageFile('jpeg', 'jpg');
        try {
            $data = $this->upload('temp_path_auto', $source, 'photo.jpg', 'image/jpeg');
        } finally {
            @unlink($source);
        }

        $this->assertTrue($data['result']['isSuccess'], json_encode($data['result']['errors']));
        $this->assertNotEmpty($data['tempPath']);
        $workspaceDir = dirname($data['tempPath']);

        $deadline = microtime(true) + 1.0;
        while (is_dir($workspaceDir) && microtime(true) < $deadline) {
            usleep(20_000);
        }

        $this->assertDirectoryDoesNotExist($workspaceDir);
        $this->assertNoTempFilesLeft();
    }

    public function testPreserveTempFileSurvivesRequestUntilCleanup(): void
    {
        $source = $this->createImageFile('jpeg', 'jpg');
        try {
            $data = $this->upload('temp_path_preserve', $source, 'photo.jpg', 'image/jpeg');
        } finally {
            @unlink($source);
        }

        $this->assertTrue($data['result']['isSuccess'], json_encode($data['result']['errors']));
        $this->assertNotEmpty($data['tempPath']);
        $workspaceDir = dirname($data['tempPath']);

        $this->assertDirectoryExists($workspaceDir);
        $this->assertFileExists($data['tempPath']);

        $this->removeTree($workspaceDir);
        $this->assertDirectoryDoesNotExist($workspaceDir);
        $this->assertNoTempFilesLeft();
    }
}
