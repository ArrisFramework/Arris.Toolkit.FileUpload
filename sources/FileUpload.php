<?php

namespace Arris\Toolkit;

use Arris\Toolkit\FileUpload\ConversionRequest;
use Arris\Toolkit\FileUpload\ConversionResult;
use Arris\Toolkit\FileUpload\ConversionStatus;
use Arris\Toolkit\FileUpload\ErrorCode;
use Arris\Toolkit\FileUpload\ErrorMessages;
use Arris\Toolkit\FileUpload\Helper;
use Arris\Toolkit\FileUpload\ImageConvertor;
use Arris\Toolkit\FileUpload\MimeMap;
use Arris\Toolkit\FileUpload\TempWorkspace;
use InvalidArgumentException;

class FileUpload
{
    const validOptions = [
        'targetPath',
        'allowedMimeTypes',
        'maxFileSize',
        'minFileSize',
        'filenameGenerator',
        'throwExceptions',
        'validators',
        'targetMimeType',
        'targetImageQuality',
        'locale',
        'conversionCallback',
        'deferredConversionMimeTypes',
        'preserveTempFile',
        'useTempWorkspace',
    ];

    private array $file = [];
    private ?string $targetPath = null;
    private array $allowedMimeTypes = [];
    private ?int $maxFileSize = null;
    private ?int $minFileSize = null;
    private array $customValidators = [];
    private mixed $filenameGenerator = null;
    private array $errorStack = [];
    private bool $throwExceptions = false;
    private ?int $fileIndex = null;
    private bool $validated = false;
    private bool $validationFailed = false;
    private bool $isProcessed = false;
    private ?FileUploadResult $processedResult = null;
    private ?TempWorkspace $tempWorkspace = null;
    private bool $preserveTempFile = false;
    private bool $useTempWorkspace = false;

    /**
     * Кэш результата uploaded(): используется в process() как дескриптор
     * исходного файла для генератора имени и как источник метаданных.
     */
    private ?FileUploadResult $uploadedResult = null;

    /**
     * Ленивый кэш mime_content_type(): убирает повторный детект
     * в validate(), uploaded() и ensureUploadedResult().
     */
    private ?string $detectedMimeType = null;

    // Поля для конфигурации по умолчанию
    private static array $defaultConfig = [];

    /**
     * Коллбэк конвертации (кастомный метод)
     * @var mixed|null
     */
    private mixed $conversionCallback = null;

    /**
     * MIME-типы, для которых конверсия откладывается (файл сохраняется как есть).
     * @var array<int, string>
     */
    private array $deferredConversionMimeTypes = [];

    /**
     * Целевой MIME-тип для конверсии
     * @var string|null
     */
    private ?string $targetMimeType = null;

    /**
     * Целевой compression quality
     * 0..100 JPEG/WEBP
     * 0..10 PNG
     * @var int
     */
    private int $targetImageQuality = 90;

    private bool $forceConversion = false;

    private string $locale = 'ru';

    /**
     * @param array|null $file Массив файла из $_FILES или null
     * @param int|null $index Индекс файла для множественных загрузок
     * @param array $config Конфигурация
     */
    public function __construct(?array $file = null, ?int $index = null, array $config = [])
    {
        if ($file !== null) {
            $this->file = $this->extractFileFromArray($file, $index);
            $this->fileIndex = $index;
        }

        // Применяем конфигурацию по умолчанию
        $this->applyConfig(array_merge(self::$defaultConfig, $config));
    }

    /**
     * Извлекает конкретный файл из массива множественных файлов
     */
    private function extractFileFromArray(array $fileArray, ?int $index): array
    {
        // Проверяем, является ли это массивом множественных файлов
        if (isset($fileArray['name']) && is_array($fileArray['name'])) {
            // Это множественная загрузка
            if ($index === null) {
                // Если индекс не указан, берем первый файл
                $keys = array_keys($fileArray['name']);
                $index = $keys[0] ?? null;
            }

            if ($index !== null && isset($fileArray['name'][$index])) {
                return [
                    'name' => $fileArray['name'][$index],
                    'type' => $fileArray['type'][$index] ?? '',
                    'tmp_name' => $fileArray['tmp_name'][$index] ?? '',
                    'error' => $fileArray['error'][$index] ?? UPLOAD_ERR_NO_FILE,
                    'size' => $fileArray['size'][$index] ?? 0,
                    'full_path' => $fileArray['full_path'][$index] ?? $fileArray['name'][$index],
                ];
            }

            return [];
        }

        // Это одиночный файл
        return $fileArray;
    }

    /**
     * Устанавливает дефолтный конфиг
     * @param array $config
     * @return void
     */
    public static function setDefaultConfig(array $config): void
    {
        foreach ($config as $key => $value) {
            self::applyOption($key, $value);
        }
    }

    /**
     * Добавляет опцию к дефолтному конфигу
     *
     * @param string $name
     * @param mixed $value
     * @return void
     */
    public static function applyOption(string $name, mixed $value): void
    {
        match($name) {
            'targetPath'        =>  self::$defaultConfig['targetPath'] = self::normalizeTargetPath((string)$value),
            'allowedMimeTypes'  =>  self::$defaultConfig['allowedMimeTypes'] = is_array($value) ? $value : [],
            'maxFileSize'       =>  self::$defaultConfig['maxFileSize'] = self::normalizeMaxFileSize($value),
            'minFileSize'       =>  self::$defaultConfig['minFileSize'] = $value,
            'filenameGenerator' =>  self::$defaultConfig['filenameGenerator'] = is_callable($value) ? $value : null,
            'throwExceptions'   =>  self::$defaultConfig['throwExceptions'] = (bool)$value,
            'validators'        =>  self::$defaultConfig['validators'] = is_array($value) ? $value : [],
            'targetMimeType'    =>  self::$defaultConfig['targetMimeType'] = $value,
            'targetImageQuality'=>  self::$defaultConfig['targetImageQuality'] = self::normalizeQuality($value),
            'locale'            =>  self::$defaultConfig['locale'] = (string)$value,
            'conversionCallback'=>  self::$defaultConfig['conversionCallback'] = is_callable($value) ? $value : null,
            'deferredConversionMimeTypes' => self::$defaultConfig['deferredConversionMimeTypes'] =
                is_array($value) ? array_values(array_map(
                    static fn($mime): string => MimeMap::normalize((string)$mime),
                    $value
                )) : [],
            'preserveTempFile' => self::$defaultConfig['preserveTempFile'] = (bool)$value,
            'useTempWorkspace' => self::$defaultConfig['useTempWorkspace'] = (bool)$value,
            default => throw new InvalidArgumentException("Unknown option: {$name}")
        };
    }

    public static function fromFile(array $file, ?int $index = null): self
    {
        return new self($file, $index);
    }

    private function applyConfig(array $config): void
    {
        if (isset($config['targetPath'])) {
            $this->setTargetPath($config['targetPath']);
        }

        if (isset($config['allowedMimeTypes']) && is_array($config['allowedMimeTypes'])) {
            $this->allowMimeTypes($config['allowedMimeTypes']);
        }

        if (isset($config['maxFileSize'])) {
            $this->setMaxFileSize(self::normalizeMaxFileSize($config['maxFileSize']));
        }

        if (isset($config['minFileSize'])) {
            $this->setMinFileSize($config['minFileSize']);
        }

        if (isset($config['filenameGenerator']) && is_callable($config['filenameGenerator'])) {
            $this->setFilenameGenerator($config['filenameGenerator']);
        }

        if (isset($config['throwExceptions'])) {
            $this->throwExceptions($config['throwExceptions']);
        }

        if (isset($config['validators']) && is_array($config['validators'])) {
            foreach ($config['validators'] as $validator) {
                if (is_callable($validator)) {
                    $this->addValidator($validator);
                }
            }
        }

        if (isset($config['targetMimeType'])) {
            $this->setTargetMimeType($config['targetMimeType']);
        }

        if (isset($config['targetImageQuality'])) {
            $this->targetImageQuality = self::normalizeQuality($config['targetImageQuality']);
        }

        if (isset($config['locale'])) {
            $this->locale = (string)$config['locale'];
        }

        if (isset($config['conversionCallback']) && is_callable($config['conversionCallback'])) {
            $this->setConversionCallback($config['conversionCallback']);
        }

        if (isset($config['deferredConversionMimeTypes']) && is_array($config['deferredConversionMimeTypes'])) {
            $this->setDeferredConversionMimeTypes($config['deferredConversionMimeTypes']);
        }

        if (isset($config['preserveTempFile'])) {
            $this->preserveTempFile((bool)$config['preserveTempFile']);
        }

        if (isset($config['useTempWorkspace'])) {
            $this->useTempWorkspace((bool)$config['useTempWorkspace']);
        }
    }

    // ─── Error stack helpers ──────────────────────────────────────────────

    /**
     * Добавляет ошибку в стек (хранение по кодам).
     */
    private function pushError(ErrorCode $code, array $params = []): void
    {
        $this->errorStack[] = ['code' => $code, 'params' => $params];
    }

    /**
     * Резолвит стек ошибок в массив человекочитаемых строк.
     */
    private function resolveErrors(): array
    {
        ErrorMessages::setLocale($this->locale);

        return array_map(
            fn(array $entry) => ErrorMessages::resolve($entry['code'], $entry['params'] ?? []),
            $this->errorStack
        );
    }

    /**
     * Маппит PHP UPLOAD_ERR_* код в ErrorCode.
     */
    private static function mapUploadErrorCode(int $errorCode): ErrorCode
    {
        return match($errorCode) {
            UPLOAD_ERR_INI_SIZE  => ErrorCode::UPLOAD_ERR_INI_SIZE,
            UPLOAD_ERR_FORM_SIZE => ErrorCode::UPLOAD_ERR_FORM_SIZE,
            UPLOAD_ERR_PARTIAL   => ErrorCode::UPLOAD_ERR_PARTIAL,
            UPLOAD_ERR_NO_FILE   => ErrorCode::UPLOAD_ERR_NO_FILE,
            UPLOAD_ERR_NO_TMP_DIR => ErrorCode::UPLOAD_ERR_NO_TMP_DIR,
            UPLOAD_ERR_CANT_WRITE => ErrorCode::UPLOAD_ERR_CANT_WRITE,
            UPLOAD_ERR_EXTENSION => ErrorCode::UPLOAD_ERR_EXTENSION,
            default              => ErrorCode::NOT_UPLOADED,
        };
    }

    // ─── Upload stages ───────────────────────────────────────────────────

    /**
     * Alias
     * @return FileUploadResult
     */
    public function is_uploaded(): FileUploadResult
    {
        return $this->uploaded();
    }

    /**
     * Проверяет, был ли файл успешно загружен во временный каталог.
     * Выполняет полную валидацию: MIME, размер, кастомные валидаторы.
     * Возвращает FileUploadResult с stage='uploaded'.
     */
    public function uploaded(): FileUploadResult
    {
        $this->cleanup();
        $this->errorStack = [];
        $this->uploadedResult = null;
        $this->validated = false;
        $this->validationFailed = false;

        if (empty($this->file)) {
            $this->pushError(ErrorCode::FILE_NOT_SET);
            $resolved = $this->resolveErrors();
            return $this->uploadedResult = new FileUploadResult(
                isSuccess: false,
                stage: FileUploadResult::STAGE_UPLOADED,
                lastError: end($resolved) ?: null,
                errors: $resolved
            );
        }

        $error = (int)($this->file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            $this->pushError(self::mapUploadErrorCode($error));
            $resolved = $this->resolveErrors();
            return $this->uploadedResult = new FileUploadResult(
                isSuccess: false,
                stage: FileUploadResult::STAGE_UPLOADED,
                originalName: $this->file['name'] ?? null,
                lastError: end($resolved) ?: null,
                errors: $resolved
            );
        }

        if (!isset($this->file['tmp_name']) || !is_uploaded_file($this->file['tmp_name'])) {
            $this->pushError(ErrorCode::NOT_UPLOADED);
            $resolved = $this->resolveErrors();
            return $this->uploadedResult = new FileUploadResult(
                isSuccess: false,
                stage: FileUploadResult::STAGE_UPLOADED,
                originalName: $this->file['name'] ?? null,
                lastError: end($resolved) ?: null,
                errors: $resolved
            );
        }

        // Полная валидация: MIME, размер, кастомные валидаторы
        if (!$this->validate()) {
            $resolved = $this->resolveErrors();
            return $this->uploadedResult = new FileUploadResult(
                isSuccess: false,
                stage: FileUploadResult::STAGE_UPLOADED,
                originalName: $this->file['name'] ?? null,
                lastError: end($resolved) ?: null,
                errors: $resolved
            );
        }

        $this->validated = true;

        $mimeType = $this->detectMimeType();
        [$width, $height] = $this->getImageDimensions($this->file['tmp_name'], (string)$mimeType);

        return $this->uploadedResult = new FileUploadResult(
            isSuccess: true,
            stage: FileUploadResult::STAGE_UPLOADED,
            originalName: $this->file['name'] ?? null,
            mimeType: $mimeType,
            size: $this->getActualFileSize(),
            width: $width,
            height: $height,
            tmpName: $this->file['tmp_name'] ?? null,
            relativePath: $this->file['full_path'] ?? ($this->file['name'] ?? null),
            extension: $mimeType !== null ? MimeMap::extensionFor($mimeType) : null
        );
    }

    // ─── Fluent setters ──────────────────────────────────────────────────

    private static function normalizeTargetPath(string $path): string
    {
        $path = trim($path);
        if ($path === '') {
            throw new InvalidArgumentException('targetPath must not be empty');
        }

        return rtrim($path, '/') . '/';
    }

    /**
     * Нормализует лимит размера файла в байтах.
     * 0 — без ограничения (PHP_INT_MAX); некорректное/отрицательное значение
     * заменяется на upload_max_filesize из php.ini.
     */
    private static function normalizeMaxFileSize(mixed $value): int
    {
        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric(trim($value)))) {
            $bytes = (int)$value;
            if ($bytes === 0) {
                return PHP_INT_MAX;
            }
            if ($bytes > 0) {
                return $bytes;
            }
        }

        $iniLimit = Helper::getIniValue('upload_max_filesize');

        return $iniLimit > 0 ? $iniLimit : PHP_INT_MAX;
    }

    /**
     * Нормализует качество конверсии в диапазон 0..100.
     */
    private static function normalizeQuality(mixed $value): int
    {
        if (!is_numeric($value)) {
            return 90;
        }

        return max(0, min(100, (int)$value));
    }

    public function setTargetPath(string $path): self
    {
        $this->targetPath = self::normalizeTargetPath($path);
        return $this;
    }

    public function allowMimeTypes(array $mimeTypes): self
    {
        $this->allowedMimeTypes = $mimeTypes;
        return $this;
    }

    public function setMaxFileSize(int $bytes): self
    {
        $this->maxFileSize = self::normalizeMaxFileSize($bytes);
        return $this;
    }

    public function setMinFileSize(int $bytes): self
    {
        $this->minFileSize = $bytes;
        return $this;
    }

    public function addValidator(callable $validator): self
    {
        $this->customValidators[] = $validator;
        return $this;
    }

    /**
     * Устанавливает генератор имени сохраняемого файла.
     *
     * Callable получает один аргумент — FileUploadResult стадии uploaded
     * (дескриптор исходного файла), и возвращает имя файла (без пути).
     *
     * @param callable(FileUploadResult): string $generator
     */
    public function setFilenameGenerator(callable $generator): self
    {
        $this->filenameGenerator = $generator;
        return $this;
    }

    public function throwExceptions(bool $throw = true): self
    {
        $this->throwExceptions = $throw;
        return $this;
    }

    public function setLocale(string $locale): self
    {
        $this->locale = $locale;
        return $this;
    }

    /**
     * Включает/отключает собственный рабочий temp-каталог для исходника.
     * По умолчанию выключен (поведение 0.4.10: исходник остаётся в PHP tmp).
     * Включает getTempPath(), cleanup(), preserveTempFile() и processCopy().
     */
    public function useTempWorkspace(bool $use = true): self
    {
        $this->useTempWorkspace = $use;
        if (!$use) {
            $this->cleanup();
        }
        return $this;
    }

    public function isTempWorkspaceEnabled(): bool
    {
        return $this->useTempWorkspace;
    }

    /**
     * Отключает/включает автоматическое удаление рабочего temp-каталога.
     * При true каталог сохраняется до явного cleanup().
     */
    public function preserveTempFile(bool $preserve = true): self
    {
        $this->preserveTempFile = $preserve;
        if ($this->tempWorkspace !== null) {
            $this->tempWorkspace->preserve($preserve);
        }
        return $this;
    }

    /**
     * Удаляет рабочий temp-каталог и исходную копию файла вручную.
     */
    public function cleanup(): void
    {
        if ($this->tempWorkspace !== null) {
            $this->tempWorkspace->delete();
            $this->tempWorkspace = null;
        }
    }

    /**
     * Явное освобождение temp-ресурсов инстанса (алиас cleanup()).
     */
    public function destroy(): void
    {
        $this->cleanup();
    }

    /**
     * Путь к рабочей копии исходного файла в temp-каталоге библиотеки
     * (или null, если файл ещё не перемещался/уже очищен).
     */
    public function getTempPath(): ?string
    {
        return $this->tempWorkspace?->sourcePath();
    }

    /**
     * Устанавливает кастомный конвертер. Он полностью заменяет встроенный
     * ImageConvertor (фолбэка нет).
     *
     * @param callable(ConversionRequest): ConversionResult $callback
     */
    public function setConversionCallback(callable $callback): self
    {
        $this->conversionCallback = $callback;
        return $this;
    }

    /**
     * Устанавливает список MIME-типов, для которых конверсия откладывается
     * (файл сохраняется в исходном формате с флагом deferred).
     *
     * @param array<int, string> $mimeTypes
     */
    public function setDeferredConversionMimeTypes(array $mimeTypes): self
    {
        $this->deferredConversionMimeTypes = array_values(array_map(
            static fn($mime): string => MimeMap::normalize((string)$mime),
            $mimeTypes
        ));
        return $this;
    }

    // ─── Validation ──────────────────────────────────────────────────────

    public function validate(): bool
    {
        $this->cleanup();
        $this->errorStack = [];
        $this->uploadedResult = null;
        $this->validated = false;
        $this->validationFailed = false;

        // ── Прекондишины: fail-fast (нет файла → нечего проверять) ──

        if (empty($this->file)) {
            $this->pushError(ErrorCode::FILE_NOT_SET);
            $this->validationFailed = true;
            return false;
        }

        $error = (int)($this->file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            $this->pushError(self::mapUploadErrorCode($error));
            $this->validationFailed = true;
            return false;
        }

        if (!isset($this->file['tmp_name']) || !is_uploaded_file($this->file['tmp_name'])) {
            $this->pushError(ErrorCode::NOT_UPLOADED);
            $this->validationFailed = true;
            return false;
        }

        $valid = true;

        // ── Встроенные валидаторы: collect-all ──

        if (!empty($this->allowedMimeTypes)) {
            $mimeType = $this->detectMimeType();
            $allowed = array_map(
                static fn(string $mime): string => MimeMap::normalize($mime),
                $this->allowedMimeTypes
            );
            if ($mimeType === null || !in_array($mimeType, $allowed, true)) {
                $this->pushError(ErrorCode::INVALID_MIME_TYPE, ['mime_type' => $mimeType]);
                $valid = false;
            }
        }

        $fileSize = $this->getActualFileSize() ?? 0;
        if ($this->minFileSize !== null && $fileSize < $this->minFileSize) {
            $this->pushError(ErrorCode::FILE_TOO_SMALL);
            $valid = false;
        }

        if ($this->maxFileSize !== null && $fileSize > $this->maxFileSize) {
            $this->pushError(ErrorCode::FILE_TOO_LARGE);
            $valid = false;
        }

        // Валидаторы получают копию массива файла с фактическим размером с диска.
        $validatorFile = $this->file;
        $validatorFile['size'] = $fileSize;

        foreach ($this->customValidators as $validator) {
            try {
                $result = $validator($validatorFile);
            } catch (\Throwable $e) {
                $this->pushError(ErrorCode::EXCEPTION, ['message' => $e->getMessage()]);
                $valid = false;
                continue;
            }

            if ($result !== true) {
                $params = is_string($result)
                    ? ['message' => $result]
                    : ['message' => 'Ошибка валидации файла'];
                $this->pushError(ErrorCode::VALIDATOR_FAILED, $params);
                $valid = false;
            }
        }

        $this->validated = $valid;
        $this->validationFailed = !$valid;

        return $valid;
    }

    // ─── Process ─────────────────────────────────────────────────────────

    /**
     * @throws FileUploadException
     */
    public function process(): FileUploadResult
    {
        if ($this->isProcessed && $this->processedResult !== null) {
            return $this->processedResult;
        }

        $hasCachedFailure = ($this->uploadedResult !== null && !$this->uploadedResult->isSuccess)
            || $this->validationFailed;

        if (!$hasCachedFailure) {
            $this->errorStack = [];
        }

        $caught = null;

        try {
            $result = $this->processInternal();
        } catch (\Throwable $e) {
            $caught = $e;
            $this->pushError(ErrorCode::EXCEPTION, ['message' => $e->getMessage()]);
            $result = $this->buildFailureResult();
        }

        if ($result->isSuccess) {
            $this->isProcessed = true;
            $this->processedResult = $result;
        }

        if (!$result->isSuccess && $this->throwExceptions) {
            throw new FileUploadException(
                $result->errors[0] ?? 'Ошибка загрузки файла',
                $result->errors,
                0,
                $caught
            );
        }

        return $result;
    }

    public function isProcessed(): bool
    {
        return $this->isProcessed;
    }

    /**
     * Alias для isProcessed() в стиле is_uploaded().
     */
    public function is_processed(): bool
    {
        return $this->isProcessed;
    }

    /**
     * Сохраняет дополнительную копию исходного файла (например, превью).
     * Не меняет основной результат process() и не выставляет isProcessed().
     *
     * @param string|null $filename Имя файла без пути; null — через текущий генератор
     * @param string|null $targetMimeType Целевой MIME; null — текущая настройка
     * @param int|null $quality Качество конверсии 0..100; null — текущая настройка
     * @param string|null $targetPath Каталог сохранения; null — текущий targetPath
     * @param bool|null $force Принудительная конверсия; null — текущая настройка
     *
     * @throws FileUploadException
     */
    public function processCopy(
        ?string $filename = null,
        ?string $targetMimeType = null,
        ?int $quality = null,
        ?string $targetPath = null,
        ?bool $force = null
    ): FileUploadResult {
        if (!$this->useTempWorkspace) {
            throw new \RuntimeException('processCopy() requires useTempWorkspace(true)');
        }

        $hasCachedFailure = ($this->uploadedResult !== null && !$this->uploadedResult->isSuccess)
            || $this->validationFailed;

        if (!$hasCachedFailure) {
            $this->errorStack = [];
        }

        $caught = null;

        try {
            $result = $this->processCopyInternal($filename, $targetMimeType, $quality, $targetPath, $force);
        } catch (\Throwable $e) {
            $caught = $e;
            $this->pushError(ErrorCode::EXCEPTION, ['message' => $e->getMessage()]);
            $result = $this->buildFailureResult();
        }

        if (!$result->isSuccess && $this->throwExceptions) {
            throw new FileUploadException(
                $result->errors[0] ?? 'Ошибка загрузки файла',
                $result->errors,
                0,
                $caught
            );
        }

        return $result;
    }

    private function processInternal(): FileUploadResult
    {
        $source = $this->ensureUploadedResult();

        if (!$source->isSuccess) {
            return $this->buildFailureResult();
        }

        if ($this->targetPath === null) {
            $this->pushError(ErrorCode::TARGET_PATH_NOT_SET);
            return $this->buildFailureResult();
        }

        if (!is_dir($this->targetPath)) {
            if (!@mkdir($this->targetPath, 0755, true) && !is_dir($this->targetPath)) {
                $this->pushError(ErrorCode::TARGET_DIR_CREATE_FAILED);
                return $this->buildFailureResult();
            }
        }

        $source = $this->prepareWorkspaceSource($source);
        if ($source === null) {
            return $this->buildFailureResult();
        }

        $savedFilename = $this->generateFilename($source, $this->targetPath);

        return $this->processOutput(
            source: $source,
            savedFilename: $savedFilename,
            targetPath: $this->targetPath,
            targetMimeType: $this->targetMimeType,
            quality: $this->targetImageQuality,
            force: $this->forceConversion,
            allowCollisionSuffix: $this->filenameGenerator === null
        );
    }

    private function processCopyInternal(
        ?string $filename,
        ?string $targetMimeType,
        ?int $quality,
        ?string $targetPath,
        ?bool $force
    ): FileUploadResult {
        $source = $this->ensureUploadedResult();

        if (!$source->isSuccess) {
            return $this->buildFailureResult();
        }

        $path = $targetPath ?? $this->targetPath;
        if ($path === null) {
            $this->pushError(ErrorCode::TARGET_PATH_NOT_SET);
            return $this->buildFailureResult();
        }

        try {
            $path = self::normalizeTargetPath($path);
        } catch (InvalidArgumentException) {
            $this->pushError(ErrorCode::TARGET_PATH_NOT_SET);
            return $this->buildFailureResult();
        }

        if (!is_dir($path)) {
            if (!@mkdir($path, 0755, true) && !is_dir($path)) {
                $this->pushError(ErrorCode::TARGET_DIR_CREATE_FAILED);
                return $this->buildFailureResult();
            }
        }

        $source = $this->prepareWorkspaceSource($source);
        if ($source === null) {
            return $this->buildFailureResult();
        }

        $allowCollisionSuffix = false;
        if ($filename === null) {
            $savedFilename = $this->generateFilename($source, $path);
            $allowCollisionSuffix = $this->filenameGenerator === null;
        } else {
            $savedFilename = $filename;
        }

        return $this->processOutput(
            source: $source,
            savedFilename: $savedFilename,
            targetPath: $path,
            targetMimeType: $targetMimeType ?? $this->targetMimeType,
            quality: $quality !== null ? self::normalizeQuality($quality) : $this->targetImageQuality,
            force: $force ?? $this->forceConversion,
            allowCollisionSuffix: $allowCollisionSuffix
        );
    }

    private function prepareWorkspaceSource(FileUploadResult $source): ?FileUploadResult
    {
        if (!$this->useTempWorkspace) {
            return $source;
        }

        if ($this->tempWorkspace !== null) {
            $workspacePath = $this->tempWorkspace->sourcePath();
            if ($workspacePath !== null && is_file($workspacePath)) {
                return $this->withSourceTmpName($source, $workspacePath);
            }
        }

        $tmpPath = $source->tmpName ?? ($this->file['tmp_name'] ?? null);
        if (!is_string($tmpPath) || $tmpPath === '' || !is_file($tmpPath)) {
            $this->pushError(ErrorCode::FILE_MOVE_FAILED);
            return null;
        }

        try {
            $workspace = new TempWorkspace();
        } catch (\Throwable $e) {
            $this->pushError(ErrorCode::EXCEPTION, ['message' => $e->getMessage()]);
            return null;
        }

        try {
            $extension = $source->extension ?: MimeMap::extensionFor($source->mimeType);
            $workspacePath = $workspace->moveUploadedFile($tmpPath, (string)$extension);
        } catch (\Throwable $e) {
            $workspace->delete();
            $this->pushError(ErrorCode::FILE_MOVE_FAILED);
            return null;
        }

        $workspace->preserve($this->preserveTempFile);
        $this->tempWorkspace = $workspace;

        $source = $this->withSourceTmpName($source, $workspacePath);
        $this->uploadedResult = $source;

        return $source;
    }

    private function withSourceTmpName(FileUploadResult $source, string $tmpName): FileUploadResult
    {
        if ($source->tmpName === $tmpName) {
            return $source;
        }

        $size = @filesize($tmpName);

        return new FileUploadResult(
            isSuccess: $source->isSuccess,
            stage: $source->stage,
            originalName: $source->originalName,
            savedName: $source->savedName,
            path: $source->path,
            fullPath: $source->fullPath,
            mimeType: $source->mimeType,
            size: $size === false ? $source->size : $size,
            lastError: $source->lastError,
            errors: $source->errors,
            radix: $source->radix,
            extension: $source->extension,
            width: $source->width,
            height: $source->height,
            tmpName: $tmpName,
            relativePath: $source->relativePath,
            conversionStatus: $source->conversionStatus,
            conversionErrorCode: $source->conversionErrorCode
        );
    }

    private function processOutput(
        FileUploadResult $source,
        string $savedFilename,
        string $targetPath,
        ?string $targetMimeType,
        int $quality,
        bool $force,
        bool $allowCollisionSuffix
    ): FileUploadResult {
        $sourcePath = $source->tmpName ?? ($this->file['tmp_name'] ?? null);
        $sourceMime = $source->mimeType;
        if ($sourceMime === null || $sourceMime === '') {
            $detected = is_string($sourcePath) ? @mime_content_type($sourcePath) : false;
            $sourceMime = $detected !== false ? MimeMap::normalize($detected) : 'application/octet-stream';
        } else {
            $sourceMime = MimeMap::normalize($sourceMime);
        }

        $targetMime = $targetMimeType !== null ? MimeMap::normalize($targetMimeType) : null;
        $conversionRequested = $targetMime !== null
            && ($force || $targetMime !== $sourceMime);

        $conversionStatus = ConversionStatus::NOT_REQUESTED;
        $conversionErrorCode = null;

        if ($conversionRequested && in_array($sourceMime, $this->deferredConversionMimeTypes, true)) {
            $conversionRequested = false;
            $conversionStatus = ConversionStatus::DEFERRED;
            $conversionErrorCode = ErrorCode::CONVERSION_DEFERRED;
        }

        if ($conversionRequested) {
            $tempPath = $this->createTempPath($targetPath);
            $conversionResult = $this->runConversion($source, $sourceMime, $targetMime, $tempPath, $quality, $force);

            if ($conversionResult->errorCode === null) {
                if (!is_file($tempPath)) {
                    @unlink($tempPath);
                    $conversionResult = ConversionResult::failed($source, ErrorCode::CONVERSION_FAILED);
                }
            }

            if ($conversionResult->errorCode === null) {
                $finalMime = MimeMap::normalize($conversionResult->mimeType);
                if ($finalMime === '') {
                    $finalMime = $sourceMime;
                }
                $finalExtension = $this->normalizeResultExtension($conversionResult->extension, $finalMime);
                $finalFilename = $this->replaceExtension($savedFilename, $finalExtension);

                $published = $this->publishFile($targetPath, $tempPath, $finalFilename, $allowCollisionSuffix);
                if ($published === null) {
                    @unlink($tempPath);
                    $this->pushError(ErrorCode::FILE_MOVE_FAILED);
                    return $this->buildFailureResult();
                }

                $savedFilename = $published;
                $conversionStatus = ConversionStatus::APPLIED;
                $conversionErrorCode = null;
            } else {
                @unlink($tempPath);

                $finalMime = $conversionResult->mimeType !== ''
                    ? MimeMap::normalize($conversionResult->mimeType)
                    : $sourceMime;
                $finalExtension = $this->normalizeResultExtension($conversionResult->extension, $finalMime);
                $finalFilename = $this->replaceExtension($savedFilename, $finalExtension);

                $stagedPath = $this->stageSourceFile($targetPath, $source);
                if ($stagedPath === null) {
                    $this->pushError(ErrorCode::FILE_MOVE_FAILED);
                    return $this->buildFailureResult();
                }

                $published = $this->publishFile($targetPath, $stagedPath, $finalFilename, $allowCollisionSuffix);
                if ($published === null) {
                    @unlink($stagedPath);
                    $this->pushError(ErrorCode::FILE_MOVE_FAILED);
                    return $this->buildFailureResult();
                }

                $savedFilename = $published;
                $conversionStatus = $conversionResult->errorCode === ErrorCode::CONVERSION_DEFERRED
                    ? ConversionStatus::DEFERRED
                    : ConversionStatus::FAILED;
                $conversionErrorCode = $conversionResult->errorCode;
            }
        } else {
            $finalMime = $sourceMime;

            $stagedPath = $this->stageSourceFile($targetPath, $source);
            if ($stagedPath === null) {
                $this->pushError(ErrorCode::FILE_MOVE_FAILED);
                return $this->buildFailureResult();
            }

            $published = $this->publishFile($targetPath, $stagedPath, $savedFilename, $allowCollisionSuffix);
            if ($published === null) {
                @unlink($stagedPath);
                $this->pushError(ErrorCode::FILE_MOVE_FAILED);
                return $this->buildFailureResult();
            }

            $savedFilename = $published;
        }

        $finalPath = $targetPath . $savedFilename;

        $fileInfo = pathinfo($savedFilename);
        $radix = $fileInfo['filename'] ?? $savedFilename;
        $extension = $fileInfo['extension'] ?? null;

        if ($conversionStatus === ConversionStatus::APPLIED) {
            [$width, $height] = $this->getImageDimensions($finalPath, $finalMime);
        } else {
            $width = $source->width;
            $height = $source->height;
        }

        $size = @filesize($finalPath);

        return new FileUploadResult(
            isSuccess: true,
            stage: FileUploadResult::STAGE_PROCESSED,
            originalName: $this->file['name'] ?? null,
            savedName: $savedFilename,
            path: $targetPath,
            fullPath: $finalPath,
            mimeType: $finalMime,
            size: $size === false ? null : $size,
            errors: [],
            radix: $radix,
            extension: $extension,
            width: $width,
            height: $height,
            conversionStatus: $conversionStatus,
            conversionErrorCode: $conversionErrorCode
        );
    }

    private function runConversion(
        FileUploadResult $source,
        string $sourceMime,
        string $targetMime,
        string $tempPath,
        int $quality,
        bool $force
    ): ConversionResult {
        $request = new ConversionRequest(
            source: $source,
            targetMimeType: $targetMime,
            quality: $quality,
            targetTempPath: $tempPath,
            force: $force
        );

        try {
            if ($this->conversionCallback !== null) {
                $result = ($this->conversionCallback)($request);
                if (!$result instanceof ConversionResult) {
                    return ConversionResult::failed($source, ErrorCode::CONVERSION_FAILED);
                }
                return $result;
            }

            return $this->convertWithBuiltin($source, $sourceMime, $targetMime, $tempPath, $quality);
        } catch (\Throwable $e) {
            return ConversionResult::failed($source, ErrorCode::CONVERSION_FAILED);
        }
    }

    private function convertWithBuiltin(
        FileUploadResult $source,
        string $sourceMime,
        string $targetMime,
        string $tempPath,
        int $quality
    ): ConversionResult {
        if (!extension_loaded('gd') || !ImageConvertor::supportsConversion($sourceMime, $targetMime)) {
            return ConversionResult::failed($source, ErrorCode::CONVERSION_UNSUPPORTED);
        }

        $sourcePath = $source->tmpName ?? ($this->file['tmp_name'] ?? null);
        if (!is_string($sourcePath) || $sourcePath === '' || !is_file($sourcePath)) {
            return ConversionResult::failed($source, ErrorCode::CONVERSION_FAILED);
        }

        $converted = (new ImageConvertor($sourcePath))
            ->setTargetFormat($targetMime)
            ->setQuality($quality)
            ->convert($tempPath);

        if (!$converted) {
            return ConversionResult::failed($source, ErrorCode::CONVERSION_FAILED);
        }

        return ConversionResult::applied($targetMime, MimeMap::extensionFor($targetMime));
    }

    private function createTempPath(string $targetPath): string
    {
        do {
            $path = $targetPath . '.upload_' . bin2hex(random_bytes(8)) . '.tmp';
        } while (file_exists($path));

        return $path;
    }

    /**
     * Копирует рабочую копию исходника в уникальный .upload_*.tmp
     * внутри целевого каталога (та же ФС, что и финальный файл).
     */
    private function stageSourceFile(string $targetPath, FileUploadResult $source): ?string
    {
        $stagedPath = $this->createTempPath($targetPath);

        if ($this->useTempWorkspace) {
            $sourcePath = $source->tmpName ?? ($this->file['tmp_name'] ?? '');

            if (!is_string($sourcePath) || $sourcePath === '' || !is_file($sourcePath)
                || !@copy($sourcePath, $stagedPath)) {
                @unlink($stagedPath);
                return null;
            }

            @chmod($stagedPath, 0600);
            return $stagedPath;
        }

        // Режим без рабочего temp-каталога (поведение 0.4.10).
        $tmpName = (string)($this->file['tmp_name'] ?? '');

        if ($tmpName === '' || !move_uploaded_file($tmpName, $stagedPath)) {
            @unlink($stagedPath);
            return null;
        }

        return $stagedPath;
    }

    /**
     * Атомарно публикует подготовленный временный файл под финальным именем.
     *
     * Использует link() (атомарно и без перезаписи существующего файла).
     * При коллизии для дефолтного генератора подбирается суффикс _N,
     * для кастомного генератора возвращается null (файл не перезаписывается).
     */
    private function publishFile(
        string $targetPath,
        string $stagedPath,
        string $filename,
        bool $allowCollisionSuffix
    ): ?string {
        if ($filename === '' || !is_file($stagedPath)) {
            return null;
        }

        $info = pathinfo($filename);
        $base = $info['filename'] ?? $filename;
        $extension = isset($info['extension']) && $info['extension'] !== '' ? '.' . $info['extension'] : '';

        $candidate = $filename;
        $counter = 1;

        for ($attempt = 0; $attempt < 10000; $attempt++) {
            $finalPath = $targetPath . $candidate;

            if (@link($stagedPath, $finalPath)) {
                @unlink($stagedPath);
                return $candidate;
            }

            clearstatcache(true, $finalPath);
            if (file_exists($finalPath)) {
                if (!$allowCollisionSuffix) {
                    return null;
                }
                $candidate = $base . '_' . $counter . $extension;
                $counter++;
                continue;
            }

            // ФС не поддерживает hardlink или link() недоступен — атомарный rename.
            if (@rename($stagedPath, $finalPath)) {
                return $candidate;
            }

            return null;
        }

        return null;
    }

    private function normalizeResultExtension(string $extension, string $mimeType): string
    {
        $extension = MimeMap::sanitizeExtension($extension);
        if ($extension === '') {
            $extension = MimeMap::extensionFor($mimeType);
        }
        if ($extension === 'jpeg') {
            $extension = 'jpg';
        }

        return $extension !== '' ? $extension : 'bin';
    }

    private function replaceExtension(string $filename, string $extension): string
    {
        $info = pathinfo($filename);
        $base = $info['filename'] ?? $filename;
        if ($base === '') {
            $base = $filename;
        }

        return $base . '.' . $extension;
    }

    // ─── Accessors ───────────────────────────────────────────────────────

    /**
     * Возвращает ошибки в виде человекочитаемых строк (через транслятор).
     */
    public function getErrors(): array
    {
        return $this->resolveErrors();
    }

    /**
     * Возвращает сырой стек ошибок (коды + параметры).
     *
     * @return array<array{code: ErrorCode, params: array}>
     */
    public function getErrorStack(): array
    {
        return $this->errorStack;
    }

    public function getFile(): array
    {
        return $this->file;
    }

    public function getFileIndex(): ?int
    {
        return $this->fileIndex;
    }

    /**
     * Создает новый экземпляр с другим файлом
     */
    public function withFile(array $file, ?int $index = null): self
    {
        $newInstance = clone $this;
        $newInstance->file = $this->extractFileFromArray($file, $index);
        $newInstance->fileIndex = $index;
        $newInstance->errorStack = [];
        $newInstance->validated = false;
        $newInstance->validationFailed = false;
        $newInstance->isProcessed = false;
        $newInstance->processedResult = null;
        $newInstance->uploadedResult = null;
        $newInstance->detectedMimeType = null;
        // Рабочий каталог принадлежит исходному инстансу; клон начинает с чистого состояния.
        $newInstance->tempWorkspace = null;
        return $newInstance;
    }

    /**
     * Устанавливает целевой MIME-тип для конверсии
     *
     * @param string $mimeType
     * @param int $compression_quality
     * @param bool $force Принудительная конвертация даже при совпадении MIME-типов
     * @return $this
     */
    public function setTargetMimeType(string $mimeType, int $compression_quality = 90, bool $force = false): self
    {
        $this->targetMimeType = $mimeType;
        $this->targetImageQuality = max(0, min($compression_quality, 100));
        $this->forceConversion = $force;
        return $this;
    }

    // ─── Private helpers ─────────────────────────────────────────────────

    private function buildFailureResult(): FileUploadResult
    {
        $resolved = $this->resolveErrors();

        return new FileUploadResult(
            isSuccess: false,
            stage: FileUploadResult::STAGE_PROCESSED,
            originalName: $this->file['name'] ?? null,
            lastError: end($resolved) ?: null,
            errors: $resolved
        );
    }

    /**
     * Возвращает дескриптор исходного файла (FileUploadResult стадии uploaded).
     *
     * Если uploaded() не вызывался — выполняет полный цикл валидации
     * (uploaded()), либо, если файл уже провалидирован (validate()),
     * собирает дескриптор минуя повторные проверки. Результат кэшируется
     * и переиспользуется внутри process().
     */
    private function ensureUploadedResult(): FileUploadResult
    {
        if ($this->uploadedResult !== null) {
            return $this->uploadedResult;
        }

        if ($this->validated) {
            $mimeType = $this->detectMimeType();
            [$width, $height] = $this->getImageDimensions($this->file['tmp_name'], (string)$mimeType);

            return $this->uploadedResult = new FileUploadResult(
                isSuccess: true,
                stage: FileUploadResult::STAGE_UPLOADED,
                originalName: $this->file['name'] ?? null,
                mimeType: $mimeType,
                size: $this->getActualFileSize(),
                extension: $mimeType !== null ? MimeMap::extensionFor($mimeType) : null,
                width: $width,
                height: $height,
                tmpName: $this->file['tmp_name'] ?? null,
                relativePath: $this->file['full_path'] ?? ($this->file['name'] ?? null)
            );
        }

        if ($this->validationFailed) {
            $resolved = $this->resolveErrors();
            return new FileUploadResult(
                isSuccess: false,
                stage: FileUploadResult::STAGE_UPLOADED,
                originalName: $this->file['name'] ?? null,
                lastError: end($resolved) ?: null,
                errors: $resolved
            );
        }

        return $this->uploadedResult = $this->uploaded();
    }

    /**
     * Возвращает фактический размер файла с диска (или значение из массива,
     * если filesize недоступен).
     */
    private function getActualFileSize(): ?int
    {
        $tmpName = $this->file['tmp_name'] ?? null;
        if (is_string($tmpName) && $tmpName !== '') {
            $actual = @filesize($tmpName);
            if ($actual !== false) {
                return $actual;
            }
        }

        if (isset($this->file['size']) && is_numeric($this->file['size'])) {
            return (int)$this->file['size'];
        }

        return null;
    }

    /**
     * Ленивый детект MIME-типа временного файла через mime_content_type(),
     * с кэшем на время жизни инстанса.
     */
    private function detectMimeType(): ?string
    {
        if ($this->detectedMimeType !== null) {
            return $this->detectedMimeType;
        }

        if (empty($this->file['tmp_name'])) {
            return null;
        }

        $detected = @mime_content_type($this->file['tmp_name']);

        return $this->detectedMimeType = $detected ? MimeMap::normalize($detected) : null;
    }

    private function generateFilename(FileUploadResult $source, ?string $targetPath = null): string
    {
        if ($this->filenameGenerator !== null) {
            return ($this->filenameGenerator)($source);
        }

        $effectiveTargetPath = $targetPath ?? $this->targetPath;

        $extension = $source->extension ?? null;

        if ($extension === null || $extension === '') {
            if ($source->mimeType !== null) {
                $extension = MimeMap::extensionFor($source->mimeType);
            } else {
                $relativePath = $source->relativePath ?: $source->originalName ?: '';
                $extension = MimeMap::sanitizeExtension((string)pathinfo($relativePath, PATHINFO_EXTENSION));
            }
        }

        $extension = MimeMap::sanitizeExtension((string)$extension);
        if ($extension === '') {
            $extension = 'bin';
        }
        if ($extension === 'jpeg') {
            $extension = 'jpg';
        }

        $uuid = uniqid(more_entropy: true);
        $dt = date('Y_m_d_');
        $filename = $dt . '_' . $uuid . '.' . $extension;

        $counter = 1;
        while ($effectiveTargetPath !== null && file_exists($effectiveTargetPath . $filename)) {
            $filename = $dt . '_' . $uuid . '_' . $counter . '.' . $extension;
            $counter++;
        }

        return $filename;
    }

    private function getImageDimensions(string $filepath, string $mimeType): array
    {
        if (str_starts_with($mimeType, 'image/')) {
            $imageInfo = @getimagesize($filepath);
            if ($imageInfo !== false) {
                return [$imageInfo[0], $imageInfo[1]];
            }
        }
        return [null, null];
    }

}
