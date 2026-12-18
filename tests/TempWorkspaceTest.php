<?php

namespace Arris\Toolkit\Tests;

use Arris\Toolkit\FileUpload\TempWorkspace;
use PHPUnit\Framework\TestCase;

class TempWorkspaceTest extends TestCase
{
    private string $baseDir;

    protected function setUp(): void
    {
        $this->baseDir = sys_get_temp_dir() . '/fileupload_ws_test_' . uniqid();
        mkdir($this->baseDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->baseDir);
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

    public function testCreatesRestrictedDirectoryAndMovesFile(): void
    {
        $source = $this->baseDir . '/source.jpg';
        file_put_contents($source, 'image-bytes');

        $workspace = new TempWorkspace($this->baseDir);
        $dir = $workspace->directory();

        $this->assertDirectoryExists($dir);
        $this->assertSame(0700, fileperms($dir) & 0777);

        $path = $workspace->moveUploadedFile($source, '.JPG');

        $this->assertStringStartsWith($dir . DIRECTORY_SEPARATOR, $path);
        $this->assertStringEndsWith('.jpg', $path);
        $this->assertFileExists($path);
        $this->assertSame('image-bytes', file_get_contents($path));
        $this->assertFileDoesNotExist($source);
        $this->assertSame($path, $workspace->sourcePath());

        $workspace->delete();
        $this->assertDirectoryDoesNotExist($dir);
        $this->assertNull($workspace->sourcePath());
    }

    public function testAutoDeletesDirectoryOnDestruct(): void
    {
        $source = $this->baseDir . '/source.bin';
        file_put_contents($source, 'data');

        $workspace = new TempWorkspace($this->baseDir);
        $dir = $workspace->directory();
        $workspace->moveUploadedFile($source, 'bin');
        $this->assertDirectoryExists($dir);

        unset($workspace);

        $this->assertDirectoryDoesNotExist($dir);
    }

    public function testPreserveKeepsDirectoryAfterDestruct(): void
    {
        $source = $this->baseDir . '/source.bin';
        file_put_contents($source, 'data');

        $workspace = new TempWorkspace($this->baseDir);
        $dir = $workspace->directory();
        $path = $workspace->moveUploadedFile($source, 'bin');

        $workspace->preserve(true);
        $this->assertTrue($workspace->isPreserved());
        unset($workspace);

        $this->assertDirectoryExists($dir);
        $this->assertFileExists($path);

        $this->removeTree($dir);
        $this->assertDirectoryDoesNotExist($dir);
    }

    public function testMoveMissingFileThrows(): void
    {
        $workspace = new TempWorkspace($this->baseDir);

        $this->expectException(\RuntimeException::class);
        $workspace->moveUploadedFile($this->baseDir . '/missing.jpg', 'jpg');
    }
}
