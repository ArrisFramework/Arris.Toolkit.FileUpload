<?php

namespace Arris\Toolkit\Tests;

use Arris\Toolkit\FileUpload\MimeMap;
use PHPUnit\Framework\TestCase;

class MimeMapTest extends TestCase
{
    public function testNormalizeAliases(): void
    {
        $this->assertSame('image/jpeg', MimeMap::normalize('image/jpg'));
        $this->assertSame('image/jpeg', MimeMap::normalize('IMAGE/JPEG; charset=binary'));
        $this->assertSame('image/png', MimeMap::normalize('image/x-png'));
        $this->assertSame('image/bmp', MimeMap::normalize('image/x-ms-bmp'));
        $this->assertSame('image/webp', MimeMap::normalize(' image/webp '));
    }

    public function testExtensionForKnownTypes(): void
    {
        $this->assertSame('jpg', MimeMap::extensionFor('image/jpeg'));
        $this->assertSame('jpg', MimeMap::extensionFor('image/jpg'));
        $this->assertSame('png', MimeMap::extensionFor('image/png'));
        $this->assertSame('gif', MimeMap::extensionFor('image/gif'));
        $this->assertSame('webp', MimeMap::extensionFor('image/webp'));
        $this->assertSame('bmp', MimeMap::extensionFor('image/x-ms-bmp'));
        $this->assertSame('heic', MimeMap::extensionFor('image/heic'));
        $this->assertSame('mp4', MimeMap::extensionFor('video/mp4'));
        $this->assertSame('webm', MimeMap::extensionFor('video/webm'));
        $this->assertSame('pdf', MimeMap::extensionFor('application/pdf'));
    }

    public function testExtensionForUnknownReturnsBin(): void
    {
        $this->assertSame('bin', MimeMap::extensionFor(null));
        $this->assertSame('bin', MimeMap::extensionFor(''));
        $this->assertSame('bin', MimeMap::extensionFor('application/octet-stream'));
        $this->assertSame('bin', MimeMap::extensionFor('application/x-unknown'));
    }

    public function testSanitizeExtension(): void
    {
        $this->assertSame('jpg', MimeMap::sanitizeExtension('.JPG'));
        $this->assertSame('tar', MimeMap::sanitizeExtension('tar'));
        $this->assertSame('', MimeMap::sanitizeExtension('../php'));
        $this->assertSame('', MimeMap::sanitizeExtension('php/..'));
        $this->assertSame('', MimeMap::sanitizeExtension(''));
        $this->assertSame('', MimeMap::sanitizeExtension('toolongextension12345'));
    }

    public function testIsImage(): void
    {
        $this->assertTrue(MimeMap::isImage('image/jpeg'));
        $this->assertTrue(MimeMap::isImage('image/jpg'));
        $this->assertFalse(MimeMap::isImage('video/mp4'));
    }
}
