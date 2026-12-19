<?php

namespace Arris\Toolkit\FileUpload;

use RuntimeException;

/**
 * Внутренний рабочий каталог для загруженного файла.
 *
 * Создаёт уникальный каталог 0700 в системной temp-директории, переносит туда
 * исходник один раз и удаляет каталог при уничтожении объекта/завершении
 * запроса, если не включён режим preserve().
 */
final class TempWorkspace
{
    /** @var array<string, array{path: string, preserve: bool}> */
    private static array $registry = [];
    private static bool $shutdownRegistered = false;

    private string $id;
    private string $directory;
    private ?string $sourcePath = null;
    private bool $preserved = false;
    private bool $deleted = false;

    public function __construct(?string $baseDirectory = null)
    {
        $base = $baseDirectory ?? sys_get_temp_dir();
        $base = rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        $directory = '';
        $id = '';

        try {
            for ($attempt = 0; $attempt < 100; $attempt++) {
                $token = bin2hex(random_bytes(12));
                $candidate = $base . 'arris_upload_' . $token;
                if (!file_exists($candidate)) {
                    $directory = $candidate;
                    $id = $token;
                    break;
                }
            }

            if ($directory === '' || (!@mkdir($directory, 0700, true) && !is_dir($directory))) {
                throw new RuntimeException('Не удалось создать временный каталог для загрузки');
            }

            @chmod($directory, 0700);

            $this->id = $id;
            $this->directory = $directory;
            self::$registry[$this->id] = ['path' => $directory, 'preserve' => false];
            self::registerShutdown();
        } catch (\Throwable $e) {
            if ($id !== '') {
                unset(self::$registry[$id]);
            }
            if ($directory !== '' && is_dir($directory)) {
                self::removeDirectory($directory);
            }
            if ($e instanceof RuntimeException) {
                throw $e;
            }
            throw new RuntimeException('Не удалось создать временный каталог для загрузки', 0, $e);
        }
    }

    public function directory(): string
    {
        return $this->directory;
    }

    public function sourcePath(): ?string
    {
        return $this->sourcePath;
    }

    /**
     * Переносит загруженный файл в рабочий каталог под безопасным именем.
     *
     * Для настоящей HTTP-загрузки используется move_uploaded_file(). Если файл
     * уже прошёл проверку is_uploaded_file() на этапе validate()/uploaded()
     * (например, в CLI-тестах с принудительно выставленным validated), но
     * move_uploaded_file() недоступен, допускается rename()/copy().
     */
    public function moveUploadedFile(string $uploadedPath, string $extension = 'bin'): string
    {
        if ($this->deleted) {
            throw new RuntimeException('Временный каталог уже удалён');
        }

        if (!is_file($uploadedPath)) {
            throw new RuntimeException('Загруженный файл не найден');
        }

        $extension = MimeMap::sanitizeExtension($extension);
        if ($extension === '') {
            $extension = 'bin';
        }

        $destination = $this->directory . DIRECTORY_SEPARATOR
            . 'source_' . bin2hex(random_bytes(8)) . '.' . $extension;

        if (is_uploaded_file($uploadedPath)) {
            if (!@move_uploaded_file($uploadedPath, $destination)) {
                throw new RuntimeException('Не удалось переместить загруженный файл во временный каталог');
            }
        } else {
            if (!@rename($uploadedPath, $destination)) {
                if (!@copy($uploadedPath, $destination)) {
                    throw new RuntimeException('Не удалось переместить загруженный файл во временный каталог');
                }
                @unlink($uploadedPath);
            }
        }

        @chmod($destination, 0600);
        $this->sourcePath = $destination;

        return $destination;
    }

    public function preserve(bool $preserve = true): void
    {
        $this->preserved = $preserve;
        if (isset(self::$registry[$this->id])) {
            self::$registry[$this->id]['preserve'] = $preserve;
        }
    }

    public function isPreserved(): bool
    {
        return $this->preserved;
    }

    /**
     * Удаляет рабочий каталог со всем содержимым.
     */
    public function delete(): void
    {
        if ($this->deleted) {
            return;
        }

        self::removeDirectory($this->directory);
        unset(self::$registry[$this->id]);
        $this->sourcePath = null;
        $this->deleted = true;
    }

    public function __destruct()
    {
        if ($this->deleted) {
            return;
        }

        if ($this->preserved) {
            // Сохранённый каталог больше не обслуживается shutdown-хуком.
            unset(self::$registry[$this->id]);
            return;
        }

        $this->delete();
    }

    private static function registerShutdown(): void
    {
        if (self::$shutdownRegistered) {
            return;
        }
        self::$shutdownRegistered = true;

        register_shutdown_function(static function (): void {
            foreach (self::$registry as $entry) {
                if (!empty($entry['preserve'])) {
                    continue;
                }
                self::removeDirectory($entry['path']);
            }
            self::$registry = [];
        });
    }

    private static function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $entries = @scandir($directory);
        if ($entries !== false) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $path = $directory . DIRECTORY_SEPARATOR . $entry;
                if (is_link($path) || is_file($path)) {
                    @unlink($path);
                } elseif (is_dir($path)) {
                    self::removeDirectory($path);
                }
            }
        }

        @rmdir($directory);
    }
}
