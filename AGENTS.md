# AGENTS.md — Arris.Toolkit.FileUpload (karelwintersky/arris.php-file-upload)

## ⛔ GIT: НЕ ПУШИТЬ БЕЗ ЯВНОЙ КОМАНДЫ

- **НИКОГДА** не выполнять `git push` (включая `--force` и т.п.) — ни по своей инициативе, ни по просьбе «сделай коммит/релиз», ни после коммита/аменда. Пуш делает только пользователь сам.
- Если пользователь сказал «сделай коммит» — сделать `git commit`. Если сказал «сделай коммит amend» / «поправь сообщение коммита» — сделать `git commit --amend`. Без прямой команды на коммит/аменд — не коммитить.
- **НИКОГДА** не выполнять `git checkout -- <файл>`, `git restore`, `git reset`, `git clean` и любые другие команды, перезаписывающие файлы из git/кэша без явной команды пользователя.
- Всегда проверять фактическое состояние файлов и репозитория на диске, а не полагаться на свой кэш/предыдущий вывод.

Technical reference for the agent. Work with this package without digging through the repository files.

## Overview

- Repository: `/var/www.arris/Arris.Toolkit.FileUpload/`
- Package: `karelwintersky/arris.php-file-upload`, latest version `0.99.0` pre-release (from git commit messages; no `version` field in composer.json, **no git tags**).
- Purpose: HTTP file upload library with two-phase API (`uploaded()` → `process()`), built-in + custom validation, content-MIME-driven default filenames, GD image conversion with pluggable converter / deferred conversion, a backed-enum error-code system with an i18n translator, and an `ffprobe` media metadata wrapper.
- MIT license, `type: library`, PHP `^8.2`. Extensions: ext-fileinfo (required); ext-gd is `suggest` (needed for built-in conversion; tests skip if absent).

## composer.json (facts)

- `autoload` PSR-4: **single mapping** `Arris\Toolkit\ → sources/`. There is NO separate `Arris\Toolkit\FileUpload\` mapping — the `sources/FileUpload/` subdirectory resolves through the same prefix.
- `require`: `php ^8.2`, `ext-fileinfo`
- `require-dev`: `phpunit/phpunit ^10.5` (installed: 10.5.64)
- `suggest`: `ext-gd` (built-in image conversion + conversion tests), `karelwintersky/arris.toolkit.mimetypes` (extended MIME map for custom filename generators; package itself uses compact `MimeMap`, no dependency)
- `scripts`: `test` = `phpunit`, `test-coverage` = `phpunit --coverage-html coverage`
- No `repositories` block (no local path stubs in THIS repo).
- Not published to Packagist (published-variant install string exists in README only).

## Structure

```
sources/
  FileUpload.php                  # main class (Arris\Toolkit) — two-phase upload API
  FileUploadResult.php            # immutable readonly value-object of result
  FileUploadException.php         # custom exception (carries errors array)
  FileUpload/
    ConversionRequest.php         # readonly DTO passed to custom converter
    ConversionResult.php          # readonly DTO returned by converter
    ConversionStatus.php          # backed enum: not_requested|applied|deferred|failed
    ErrorCode.php                 # backed string enum, 20 cases (NOT FileUploadErrorCode)
    ErrorMessages.php             # i18n translator codes → strings (NOT FileUploadErrorMessages)
    Helper.php                    # static: size-string→bytes, php.ini limits (0 = unlimited)
    ImageConvertor.php            # GD converter, fluent API, pixel-limit guard
    MediaProbe.php                # ffprobe wrapper (proc_open, timeout), returns MediaProbeResult|false
    MediaProbeResult.php          # immutable readonly value-object of probe
    MimeMap.php                   # compact MIME canonicalization / MIME→extension map (unknown→bin)
    TempWorkspace.php             # owned temp dir 0700 for uploaded source; preserve/auto-cleanup
tests/
  FileUploadTest.php              # 44 tests (main class)
  ConversionTest.php              # 13 tests (conversion DTOs / custom converter / idempotency / retry / workspace / processCopy)
  HttpUploadIntegrationTest.php   # 17 tests (real HTTP upload via php -S; skips if no gd/curl)
  TempWorkspaceTest.php           # 4 tests (temp dir lifecycle/preserve)
  MimeMapTest.php                 # 5 tests
  FileUploadErrorMessagesTest.php # 15 tests (translator + i18n)
  FileUploadHelperTest.php        # 14 tests
  FileUploadResultTest.php        # 9 tests
  FileUploadExceptionTest.php     # 4 tests
  ImageConvertorTest.php          # 12 tests (skips if ext-gd missing)
  MediaProbeTest.php              # 9 tests (skips ffprobe-dependent if ffprobe missing)
  fixtures/upload_server.php      # router for HttpUploadIntegrationTest
TODO_OWN_TEMP_DIRECTORY.md        # task doc for owned temp directory (implemented in 0.4.11)
demo/
  index.php                       # web demo (front + backend in one file)
  uploads/                        # target dir for uploaded files
phpunit.xml                       # bootstrap=vendor/autoload.php, testsuite tests/
```

## Key classes and API

### `Arris\Toolkit\FileUpload` (main entry)

Two-phase flow:
- `uploaded(): FileUploadResult` — checks PHP upload error FIRST (`UPLOAD_ERR_*` mapped to matching `ErrorCode`), then `is_uploaded_file()`, then full validation (MIME normalized via `MimeMap`, actual `filesize(tmp_name)`, custom validators receive a copy of the file array with `size` = actual disk size). Caches every outcome (success/failure) in `$uploadedResult`; fills `lastError` on failures; success sets `$validated = true`. Returns stage=`uploaded`, fills `mimeType` (normalized)/`size` (actual `filesize`)/`width`/`height`/`tmpName`/`relativePath`/`extension` (from actual MIME via `MimeMap`). Starts with `cleanup()` (old workspace deleted).
- `process(): FileUploadResult` — idempotent: if `$isProcessed` set, returns cached `$processedResult`; resets `errorStack` on each fresh attempt (except replaying a cached failed `uploaded()`/`validate()`). Obtains source via private `ensureUploadedResult()` (replays cached `uploaded()` result including failure; if only `validate()` ran — success descriptor or cached failure; otherwise runs `uploaded()`), checks/creates `targetPath`, if `useTempWorkspace=true` lazily moves source into `TempWorkspace` via `prepareWorkspaceSource()` (from then `uploadedResult->tmpName` = workspace copy; generator/converter receive workspace path), otherwise returns source unchanged (legacy 0.4.10 mode; no TempWorkspace), generates filename, resolves conversion (default converter / custom callback / deferred list), stages output to `.upload_<random>.tmp` in target dir (copy from workspace when enabled; `move_uploaded_file` from PHP tmp when disabled), publishes atomically with `link()` (fallback `rename()`) without overwrite via `publishFile($targetPath, ...)`. Default generator gets `_N` suffix; custom generator returns `FILE_MOVE_FAILED` on existing name (never overwrites). Sets `$isProcessed=true` + caches result on success. Returns stage=`processed`. Default `useTempWorkspace=false`.
- `processCopy(?string $filename = null, ?string $targetMimeType = null, ?int $quality = null, ?string $targetPath = null, ?bool $force = null): FileUploadResult` — additional output/preview from same workspace source; requires `useTempWorkspace=true`, otherwise throws `RuntimeException('processCopy() requires useTempWorkspace(true)')` before any processing (regardless of `throwExceptions`); does not set `$isProcessed` or mutate instance config/primary result; `filename=null` uses current generator, explicit filename used as-is with no suffix (collision → `FILE_MOVE_FAILED`); quality clamped; local `targetPath` normalized/created; honors `throwExceptions` on failure.
- `useTempWorkspace(bool $use = true): self` — option `useTempWorkspace` (default false) set via `setDefaultConfig()`/`applyOption()`/constructor config/per-instance fluent setter (returns `$this` for chaining); `false` keeps source in PHP tmp (legacy `stageSourceFile()` uses `move_uploaded_file()`), `cleanup()` no-op, `getTempPath()` null, `processCopy()` throws; `isTempWorkspaceEnabled(): bool`.
- `preserveTempFile(bool $preserve = true): self` — option `preserveTempFile` (default false) settable via `setDefaultConfig()`/`applyOption()` and per-instance setter/config; effective only when `useTempWorkspace=true`; disables auto-delete of workspace, manual delete via `cleanup()`.
- `cleanup(): void` / `destroy(): void` (explicit alias) — deletes workspace + source copy, nulls `getTempPath()`; `getTempPath(): ?string` — path to workspace source or null before first processing/after cleanup.
- `is_uploaded(): FileUploadResult` — alias of `uploaded()`.
- `isProcessed(): bool` / `is_processed(): bool` — processed success flag; `withFile()` resets caches, `validated`/`validationFailed`, `$isProcessed`/`$processedResult`, detaches workspace (original keeps its own).

Conversion behavior (`process()`):
- request when `targetMimeType` differs from normalized source MIME (or `force=true`); same MIME & !force → no converter call (`conversionStatus=not_requested`; extension still comes from content MIME via default generator).
- source MIME in `deferredConversionMimeTypes` → no converter call, original saved, upload success, `conversionStatus=deferred`, `conversionErrorCode=CONVERSION_DEFERRED`.
- custom `conversionCallback` **replaces** built-in `ImageConvertor` completely (no fallback). Called with `ConversionRequest(source, targetMimeType, quality, targetTempPath, force)` and must return `ConversionResult(mimeType, extension, ?ErrorCode)`. `ConversionResult::applied()` = success; `::deferred($source)` = original mime/ext + `CONVERSION_DEFERRED`; `::failed($source, $code)` = original mime/ext + code.
- built-in supports source JPEG/PNG/GIF/WebP/BMP → target JPEG/PNG/GIF/WebP (GD); unsupported pair → `ConversionResult::failed(..., CONVERSION_UNSUPPORTED)`.
- any conversion error/defer is a **soft** error: original uploaded file is saved under returned old mime/extension; upload result `isSuccess=true`, `errors=[]`, status/code exposed in `conversionStatus` / `conversionErrorCode`. Converter exceptions are caught and become `failed` with `CONVERSION_FAILED`; no fallback.
- conversion reads `source->tmpName` into unique temp file in `targetPath` (`.upload_<random>.tmp`), publishes via `publishFile($targetPath, ...)` (`link()` atomic no-overwrite, fallback `rename()`); on deferred/failed or no-conversion path `stageSourceFile()` copies workspace source (if `useTempWorkspace=true`) or `move_uploaded_file()`s PHP tmp (if false) to a staged `.upload_<random>.tmp` and publishes the same way. Conversion failure/defer is a soft upload error.
- `ConversionRequest.quality` is clamped 0..100 in FileUpload config/setter/processCopy and in `ImageConvertor::setQuality()`; `ConversionRequest.force` comes from per-call/instance setting.

`filenameGenerator` is a callable receiving ONE argument — the source `FileUploadResult` (stage `uploaded`). Full mechanics — see «filenameGenerator — механизм» below.

Static:
- `fromFile(array $file, ?int $index = null): self`
- `setDefaultConfig(array $config): void`
- `applyOption(string $name, mixed $value): void` — throws `InvalidArgumentException` on unknown option.

Fluent setters (return `self`): `setTargetPath(string)` (empty/whitespace throws `InvalidArgumentException`), `allowMimeTypes(array)`, `setMaxFileSize(int)` (0 → PHP_INT_MAX; negative/invalid → `upload_max_filesize` from php.ini, or PHP_INT_MAX if ini=0), `setMinFileSize(int)`, `addValidator(callable)`, `setFilenameGenerator(callable)`, `throwExceptions(bool)`, `setLocale(string)`, `setTargetMimeType(string $mime, int $quality = 90, bool $force = false)`, `setConversionCallback(callable)`, `setDeferredConversionMimeTypes(array)`, `preserveTempFile(bool $preserve = true)`, `useTempWorkspace(bool $use = true)`.

Validation: `validate(): bool`. Preconditions fail-fast (no file → `FILE_NOT_SET`, PHP upload error → `UPLOAD_ERR_*` first, then not uploaded → `NOT_UPLOADED`), then collect-all (MIME normalized → min size → max size → custom validators). Sets `$validated = true` on success, `$validationFailed = true` on failure; `process()` after failed `validate()`/`uploaded()` does not rerun validators. Custom validator receives a copy of `$_FILES` entry with `size` replaced by actual disk size; returns `true` / `false` / `string`; exceptions are caught into `ErrorCode::EXCEPTION` and fail validation (no exception escapes `validate()`/`uploaded()`). Size uses actual `filesize(tmp_name)` when available.

Accessors: `getErrors(): array` (resolved strings), `getErrorStack(): array` (raw `['code'=>ErrorCode,'params'=>[...]]`), `getFile(): array`, `getFileIndex(): ?int`, `getTempPath(): ?string`, `isProcessed(): bool`, `is_processed(): bool`, `cleanup(): void`, `destroy(): void` (alias), `withFile(array, ?int): self` (clone, resets `validated`/`validationFailed`/`errorStack`/`uploadedResult`/`detectedMimeType`/`isProcessed`/`processedResult`, detaches workspace).

Options (`validOptions` / `applyOption` / `setDefaultConfig`): `targetPath`, `allowedMimeTypes`, `maxFileSize` (normalized/fallback), `minFileSize`, `filenameGenerator`, `throwExceptions`, `validators`, `targetMimeType`, `targetImageQuality` (clamped 0..100), `locale`, `conversionCallback`, `deferredConversionMimeTypes`, `preserveTempFile` (bool, default false; instance value overrides default; only with `useTempWorkspace=true`), `useTempWorkspace` (bool, default false; instance value overrides default). Default locale is `'ru'`. `setDefaultConfig` is additive (calls once at startup). README: configuration section + full options table are near the top (right after Installation) and explain that `setDefaultConfig()` applies to all subsequent instances in the process.

`process()` catches `\Throwable` around internal processing (not around final throw), builds failure result without throwing inside catch; if `throwExceptions=true`, throws one `FileUploadException` at exit with resolved errors and previous exception (no double wrap/duplicate EXCEPTION entry). In silent mode returns failed `FileUploadResult`.

### `filenameGenerator` — механизм

**Сигнатура (breaking change 2026-09-18)**: `fn(FileUploadResult $source): string`, раньше было `fn(string $originalName, array $file): string`. `$source` — дескриптор исходного файла стадии `uploaded`:

- `mimeType` — детектирован из `tmp_name` (не из `$_FILES[*]['type']` — тот приходит от браузера и недоверяем), одноразовый ленивый `detectMimeType()` с кэшем на инстанс.
- `tmpName` — `$_FILES[*]['tmp_name']`.
- `relativePath` — `$_FILES[*]['full_path']`; для одиночной загрузки PHP даёт полное имя файла, а библиотека фолбэчит на `originalName`; при загрузке целой папки — относительный путь.
- `originalName`, `width`, `height`, `size` — как в `uploaded()`.

**Где вызывается**: в `process()` строго до `move_uploaded_file()` и до конверсии. Источник дескриптора — `ensureUploadedResult()`: 1) кэш `$uploadedResult` (включая неуспешный, чтобы не перезапускать валидаторы) → 2) если `$validated` (был только успешный `validate()` без `uploaded()`) — дескриптор собирается из файла без повторной валидации (mime из кэша детекта, размерности — `getImageDimensions`, размер с диска) → 3) если `$validationFailed` — возвращает failure без повторной валидации → 4) иначе запускается `uploaded()`. Успешный результат кэшируется.

**Конверсия**: итоговое имя перестраивается по `mimeType`/`extension` из `ConversionResult` (база имени сохраняется, расширение заменяется); генератору не нужно знать целевой формат.

**Дефолт без генератора**: `date('Y_m_d_') . '_' . uniqid(more_entropy: true) . '.ext'`, где `ext` берётся из `$source->extension` / `$source->mimeType` через `MimeMap` (jpeg→jpg, webp, png, heic, mp4, webm, …; неизвестный MIME и `application/octet-stream` → `bin`); при `mimeType=null` — санитизированное расширение из `relativePath ?: originalName`, иначе `bin`; коллизия → суффикс `_N` (и в `generateFilename()`, и атомарно в `publishFile()`). Кастомный генератор при коллизии получает `FILE_MOVE_FAILED`, существующий файл не перезаписывается.

**Правила употребления**:
- возвращать только имя файла, без `targetPath`;
- значение НЕ санитизируется — нормализация имени (от `../`, `/`, спецсимволов) — ответственность генератора;
- в генераторе не перечитывать файл (`mime_content_type`, `getimagesize`) — все данные уже в `$source`;
- типовой кейс «расширение по содержимому, фолбэк на имя» — см. README (раздел «Генератор имени файла») и `demo/index.php`.
- `$source->extension` заполняется с `uploaded()` через `MimeMap` по фактическому MIME; можно использовать в генераторе и в `ConversionResult::deferred/failed`.

### `Arris\Toolkit\FileUploadResult`

Readonly value-object, promoted constructor params (in order):
`isSuccess: bool, stage, originalName, savedName, path, fullPath, mimeType, size: ?int, lastError, errors: array, radix, extension, width: ?int, height: ?int, tmpName: ?string, relativePath: ?string, conversionStatus: ?ConversionStatus, conversionErrorCode: ?ErrorCode` (all nullable where not bool/array). `tmpName` = `$_FILES['tmp_name']`, `relativePath` = `$_FILES['full_path']` (falls back to `originalName`) — filled on `uploaded`; `extension` = canonical extension from MIME; `conversionStatus` = `ConversionStatus::NOT_REQUESTED|APPLIED|DEFERRED|FAILED` on processed results. Constants `STAGE_UPLOADED = 'uploaded'`, `STAGE_PROCESSED = 'processed'`.

Methods: `toJson(bool $pretty = false): string` (flags `JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE`), `toArray(): array` (enums serialized as `?->value`), `__toString(): string` (JSON).

### Conversion DTOs (`Arris\Toolkit\FileUpload\*`)

- `ConversionRequest` (readonly): `FileUploadResult $source`, `string $targetMimeType`, `int $quality`, `string $targetTempPath`, `bool $force = false`.
- `ConversionResult` (readonly): `string $mimeType`, `string $extension`, `?ErrorCode $errorCode = null`; factories `applied(mime, ext)`, `deferred(FileUploadResult $source)`, `failed(FileUploadResult $source, ErrorCode $code = CONVERSION_FAILED)`; methods `isSuccess()`, `isDeferred()`.
- `ConversionStatus` (backed enum): `NOT_REQUESTED`, `APPLIED`, `DEFERRED`, `FAILED`.
- `MimeMap` (final static): `normalize(string): string` (aliases jpg/pjpeg→jpeg, x-png→png, x-bmp/x-ms-bmp→bmp), `extensionFor(?string): string` (unknown/null/`application/octet-stream`→`bin`), `sanitizeExtension(string): string`, `isImage(string): bool`.

### `Arris\Toolkit\FileUploadException extends \Exception`

`__construct(string $message = "", array $errors = [], int $code = 0, ?Throwable $previous = null)`, `getErrors(): array`.

### `Arris\Toolkit\FileUpload\ErrorCode` (enum, string-backed, 20 cases)

`FILE_NOT_SET`, `NOT_UPLOADED`, `UPLOAD_ERR_INI_SIZE`, `UPLOAD_ERR_FORM_SIZE`, `UPLOAD_ERR_PARTIAL`, `UPLOAD_ERR_NO_FILE`, `UPLOAD_ERR_NO_TMP_DIR`, `UPLOAD_ERR_CANT_WRITE`, `UPLOAD_ERR_EXTENSION`, `INVALID_MIME_TYPE`, `FILE_TOO_SMALL`, `FILE_TOO_LARGE`, `VALIDATOR_FAILED`, `TARGET_PATH_NOT_SET`, `TARGET_DIR_CREATE_FAILED`, `FILE_MOVE_FAILED`, `CONVERSION_FAILED`, `CONVERSION_DEFERRED`, `CONVERSION_UNSUPPORTED`, `EXCEPTION`. PHP `UPLOAD_ERR_*` → enum via private `mapUploadErrorCode()`.

### `Arris\Toolkit\FileUpload\ErrorMessages` (static translator)

Static state: `$locale` (default `'ru'`) + `$overrides`. Built-in locales: `ru`, `en` (+ fallback `'_'`). Params in templates: `{mime_type}`, `{message}`.

- `resolve(ErrorCode $code, array $params = []): string` — lookup order: override → current locale → `'_'` → `$code->value`
- `setLocale(string)`, `getLocale(): string`, `setMessage(ErrorCode, string)`, `setMessages(array)`, `reset(): void` (back to `ru`, clear overrides)

### `Arris\Toolkit\FileUpload\Helper` (static)

- `returnBytes(string|int|float $val): int` — `"64M"`, `"1G"`, `"1024K"`, floats → bytes; invalid → 0
- `getIniValue(string $key): int` — php.ini directive as bytes
- `getUploadLimits(string $applicationMaxSize = '64M'): array` — keys `POST_MAX_SIZE`, `UPLOAD_MAX_SIZE`, `CONFIG_MAX_SIZE` (raw values), `REAL_MAX_SIZE` (min of effective limits; `0` in php.ini treated as unlimited/PHP_INT_MAX), `IS_WRONG_SIZE`

### `Arris\Toolkit\FileUpload\ImageConvertor`

Constructor takes `string $sourcePath`. Fluent: `setTargetFormat(string $mime): self` (normalized via `MimeMap`), `setQuality(int $q 0-100): self` (PNG → compression level 0-9), `convert(string $targetPath): bool`. Static: `supportsSourceMime(string): bool`, `supportsTargetMime(string): bool`, `supportsConversion(string, string): bool`, `setMaxPixels(int)`, `getMaxPixels()` (default 40_000_000; checked via `getimagesize()` before decoding as decompression-bomb guard).

Supported source MIME (via `mime_content_type`, normalized): `image/jpeg`, `image/png`, `image/gif`, `image/webp`, `image/bmp` (includes `image/jpg`/`image/x-ms-bmp` aliases). Target: `image/jpeg`, `image/png`, `image/gif`, `image/webp`. Alpha channel preserved for PNG/GIF output. Every decode/encode call is guarded by `function_exists()` and `@` warnings suppressed; `supportsSourceMime()`/`supportsTargetMime()` also check runtime function availability. Returns `false` (not exceptions) if GD missing/without needed function, source not a file, pixel limit exceeded, or unsupported format. Limitations documented in README «Возможные ошибки»: animated GIF only first frame, EXIF orientation not applied, 40M pixel default can take ~160 MB memory and hit `memory_limit` as fatal.

### `Arris\Toolkit\FileUpload\TempWorkspace`

Internal owned temp directory: unique `sys_get_temp_dir()/arris_upload_<random>` with mode `0700`, static shutdown registry. Methods: `directory(): string`, `sourcePath(): ?string`, `moveUploadedFile(string $uploadedPath, string $extension = 'bin'): string` (uses `move_uploaded_file()` for real uploads; fallback `rename()`/`copy()` for already-validated non-uploaded sources such as CLI tests; stores as `source_<random>.<sanitized-ext>`, chmod 0600), `preserve(bool $preserve = true): void` (`isPreserved(): bool`), `delete(): void`. Auto-deletes in `__destruct()` and via `register_shutdown_function()` unless preserved; preserved directory persists until manual `delete()` (`FileUpload::cleanup()`).

### `Arris\Toolkit\FileUpload\MediaProbe` + `MediaProbeResult`

`MediaProbe::probe(string $filepath, float $timeout = 10.0): MediaProbeResult|false` — runs `ffprobe -v quiet -print_format json -show_format -show_streams <realpath>` via `proc_open` with argument array (`bypass_shell`, no shell/escapeshellarg needed), absolute path via `realpath()` (prevents leading-dash option injection), timeout with `proc_terminate`, output cap 10 MB. Returns `false` on missing file / non-zero exit / malformed JSON / timeout (catches `JsonException`, never throws). Checks `function_exists('proc_open')` first (disabled proc_open → false). Requires `ffprobe` binary in PATH; documented in README «Возможные ошибки».

`MediaProbeResult` readonly props: `duration: ?float`, `size: ?int`, `bitrate: ?int`, `format: ?string`, `width/height: ?int`, `videoCodec/videoBitrate/pixelFormat: ?string/?int/?string`, `fps: ?float`, `audioCodec/audioBitrate/sampleRate/channels/channelLayout`. FPS parsed from fraction string (`"30000/1001"`), rounded to 2 decimals.

## Global functions

None. No `autoload.files`; everything is class-based.

## Tests

```bash
composer install
vendor/bin/phpunit                      # or: make test, or: composer test
vendor/bin/phpunit --testdox
```

Current status: **146 tests, 666 assertions — all pass** (PHPUnit 10.5.64, PHP 8.2.30; also verified on PHP 8.4.28 with GD+ffprobe in Docker: same suite). Per file: FileUpload 44, Conversion 13, HttpUploadIntegration 17, TempWorkspace 4, MimeMap 5, FileUploadErrorMessages 15, FileUploadHelper 14, FileUploadResult 9, FileUploadException 4, ImageConvertor 12, MediaProbe 9. ImageConvertor/HTTP tests skip if ext-gd missing; HTTP tests also skip without ext-curl; MediaProbe ffprobe tests skip if ffprobe missing. `HttpUploadIntegrationTest` spawns `php -S` on a local port with `tests/fixtures/upload_server.php` and uploads real files via curl (tests full `process()` success/deferred/failed/mismatch paths, fixed-generator collision, actual size, no revalidation after failed uploaded/validate, processCopy, temp auto-cleanup/preserve).

## Wiring into a project

- Published: `composer require karelwintersky/arris.php-file-upload`
- Local (dev of the Arris ecosystem): add a path repository pointing at `/var/www.arris/Arris.Toolkit.FileUpload/` in the consumer's `composer.json`. A sibling consumer exists: `/var/www.arris/Arris.Entity.File.Upload-0/`.

## Status / TODO / integrations

- Companion Arris packages: `karelwintersky/arris.entity.file` (`/var/www.arris/Arris.Entity.File/`), `karelwintersky/arris.php-file-download` (`/var/www.arris/Arris.Toolkit.FileDownload/`), optional `karelwintersky/arris.toolkit.mimetypes` (`/var/www.arris/Arris.Toolkit.MimeTypes/`, in composer `suggest` for custom generators). The full package→directory map lives in the global `~/.config/opencode/AGENTS.md`.
- **PHP-FPM only for now (documented limitation / TODO for long-running workers):** `FileUpload::$defaultConfig` (static, mutated by `setDefaultConfig()`/`applyOption()`) and `ErrorMessages::$locale`/`$overrides` (static, locale mutated in `resolveErrors()`; overrides not locale-scoped) are process-global. On PHP-FPM this is per-request safe. For Octane/Swoole/RoadRunner/queues, need per-instance config/translator (or explicit reset between requests), pass locale explicitly to `ErrorMessages::resolve()`, and avoid runtime mutations of global defaults.
- HEIC and video conversion are intentionally not built-in: use `setConversionCallback()` with a `ConversionRequest → ConversionResult` custom converter (replaces built-in entirely) and/or `setDeferredConversionMimeTypes([...])` to save original with `conversionStatus=deferred` / `CONVERSION_DEFERRED` and convert later (e.g. cron). Built-in unsupported pairs return soft `conversionStatus=failed` / `CONVERSION_UNSUPPORTED` with original saved; upload itself still succeeds.
- README was updated for 0.4.3–0.4.10 (default generator, MimeTypes `suggest`, conversion DTOs/deferred, MediaProbe false/timeout, ErrorCode names, ImageConvertor API, idempotent process/isProcessed, custom generator collision error, actual disk size in result/validators, maxFileSize fallback, `ext-gd` suggest, «Возможные ошибки»). Trust the source on remaining minor drift.

---

## History (changelog)

### 0.99.0 — pre-release candidate for 1.0.0

- Hardened `TempWorkspace::__construct()`: random token is generated before directory creation and reused as registry id; `mkdir/chmod/registry/registerShutdown` wrapped in try/catch that removes created dir + unregisters id if any Throwable happens (fixes theoretical leak if random_bytes threw after mkdir).
- Added `FileUpload::destroy(): void` explicit alias of `cleanup()` (README/AGENTS updated); `FileUploadResult` has no resources and no destroy method.
- README: added «Статус версии 0.99.0 (pre-release)» documenting pre-1.0 status and consciously accepted constraints: default `allowedMimeTypes` empty / `maxFileSize` unset, unsanitized custom `filenameGenerator`, `useTempWorkspace=false` default/processCopy RuntimeException/getTempPath null/cleanup no-op/preserve inactive, `preserveTempFile=true` manual cleanup + SIGKILL caveat, process-global static state (`setDefaultConfig`, `ErrorMessages`, `ImageConvertor::$maxPixels`) and non-FPM guidance (amPHP/Octane/Swoole/RoadRunner/queues; `FileUploadResult` needs no destroy); «Ограничения» updated with amPHP/non-FPM wording. No code/API changes beyond TempWorkspace constructor hardening; tests unchanged 146 tests / 666 assertions (verified PHP 8.2.30/8.3.31/8.4.28 full suite with GD+curl+ffprobe).

### 0.4.12 — opt-in temp workspace + docs restructure

- Temp workspace is now opt-in via option `useTempWorkspace` (bool, default `false`): added to `validOptions`/`applyOption()`/`setDefaultConfig()`/constructor config + chainable fluent setter `useTempWorkspace(bool $use = true): self` and `isTempWorkspaceEnabled(): bool`; instance value overrides global. Disabling calls `cleanup()`.
- With `useTempWorkspace=false` (default): legacy 0.4.10 behavior restored — `prepareWorkspaceSource()` returns source unchanged, no `TempWorkspace` created, `stageSourceFile()` uses `move_uploaded_file()` from PHP tmp for non-conversion/deferred/failed paths (conversion applied reads PHP tmp directly), `getTempPath()` returns null, `cleanup()` no-op, `preserveTempFile()` has no effect.
- With `useTempWorkspace=true`: 0.4.11 behavior (workspace, getTempPath, cleanup, preserveTempFile, processCopy).
- `processCopy()` when `useTempWorkspace=false` now always throws `RuntimeException('processCopy() requires useTempWorkspace(true)')` before processing/validation (regardless of `throwExceptions`).
- README restructured: `Конфигурация` + full options table moved right after `Установка` (before Quick Start), explicitly states `setDefaultConfig()` applies to all subsequent instances in process, additive, PHP-FPM vs long-running; removed duplicate late configuration/options sections; temp lifecycle clearly scoped to `useTempWorkspace=true` with legacy behavior described; docs for useTempWorkspace/preserveTempFile updated; preview examples use `useTempWorkspace(true)`.
- Tests: 144/654 → 146/666 (+FileUploadTest 44): useTempWorkspace default/config/override/fluent chaining/getTempPath/cleanup, processCopy RuntimeException when disabled; existing workspace tests explicitly enable useTempWorkspace(true); HTTP default tests exercise legacy mode and temp scenarios enable workspace.

### 0.4.11 — own temp workspace, preserveTempFile/cleanup, processCopy

- Added internal `TempWorkspace` (no dependency): unique `sys_get_temp_dir()/arris_upload_*` dir mode 0700; moves uploaded source once into safe `source_<random>.<ext>` (move_uploaded_file for real uploads; rename/copy fallback for already-validated CLI sources); auto-deletes via `__destruct()` + static `register_shutdown_function()` unless preserved; `preserve()`/`isPreserved()`/`delete()`, recursive cleanup.
- `FileUpload` now lazily moves source into workspace in `prepareWorkspaceSource()` before first `process()`/`processCopy()`; `uploadedResult->tmpName` (generator/converter source) becomes workspace path; `getTempPath()` returns it; `uploaded()`/`validate()` start with `cleanup()`; `withFile()` detaches workspace from clone; `cleanup()` deletes workspace manually.
- `preserveTempFile(bool $preserve = true)` fluent setter + option `preserveTempFile` in `validOptions`/`setDefaultConfig()`/`applyOption()`/constructor config (default false, instance overrides global); disables auto-delete; deletion only via `cleanup()`.
- Added `processCopy(?filename, ?targetMimeType, ?quality, ?targetPath, ?force): FileUploadResult`: additional files/previews from same workspace source, does not set `isProcessed` or mutate primary result/config; explicit filename uses exact name (collision `FILE_MOVE_FAILED` no overwrite), null filename uses current generator; per-call quality clamped and targetPath normalized; shares `processOutput()` pipeline with `publishFile($targetPath, ...)` (fixed custom targetPath publication), full `throwExceptions` handling.
- Refactored `processInternal()` into source preparation + shared `processOutput()`; conversion reads workspace source; non-conversion/deferred/failed outputs copy workspace source to staged `.upload_*.tmp`; `stageUploadedFile()` replaced by `stageSourceFile()`; `generateFilename()` accepts optional targetPath for collision checks; `runConversion()`/`convertWithBuiltin()` take quality/force per call.
- Docs: README sections on working temp dir, `preserveTempFile()`/`cleanup()`, `getTempPath()`, `processCopy()` previews, updated options/possible errors (`preserveTempFile` cleanup responsibility, SIGKILL/fatal caveat); `TODO_OWN_TEMP_DIRECTORY.md` marked implemented; AGENTS updated.
- Tests: 132/568 → 144/654 (+ConversionTest 13, FileUploadTest 42, HTTP 17, TempWorkspaceTest 4): temp dir mode/lifecycle/destruct/delete/missing file, auto-cleanup + getTempPath, preserve survives destruct/request, cleanup deletes preserved workspace, processCopy primary+extra outputs/custom targetPath/collision/idempotency, preserve option default config/override/applyOption, HTTP processCopy + temp auto/preserve scenarios.

### 0.4.10 — production-readiness fixes

- `uploaded()`/`validate()`: PHP upload error (`$file['error']`) is now checked BEFORE `is_uploaded_file()`, so `UPLOAD_ERR_INI_SIZE`/`NO_FILE`/etc. map to matching `UPLOAD_ERR_*` `ErrorCode` (previously always `NOT_UPLOADED`); `lastError` filled on all failure branches (`FILE_NOT_SET`/`NOT_UPLOADED` included).
- `FileUploadResult->size` on `uploaded` and `ensureUploadedResult()` now uses real `filesize(tmp_name)`; custom validators receive a copy of the file array with `size` replaced by actual disk size.
- `uploaded()` caches failure results; `validate()` tracks `$validationFailed`; `process()` after failed `uploaded()`/`validate()` no longer reruns validators.
- `process()` resets `errorStack` per fresh attempt (no stale errors after retry success), idempotent via `$isProcessed` + `$processedResult`: second call returns cached result; plus `isProcessed()` / `is_processed()`; `withFile()` resets new state. README documents multiple preview output patterns.
- Atomic publication: uploaded tmp staged via `move_uploaded_file()` to `.upload_<random>.tmp` in target dir, then `publishFile()` uses `link()` (atomic, no overwrite) with `rename()` fallback; default generator gets `_N` suffix on collision, custom generator collision returns `FILE_MOVE_FAILED` without overwriting (README updated).
- Config: `maxFileSize` negative/invalid falls back to php.ini `upload_max_filesize` (0 stays unlimited; ini=0 → PHP_INT_MAX); `targetImageQuality` clamped 0..100 in config/options and `ImageConvertor`; `allowedMimeTypes` guarded in config.
- `ImageConvertor`: all GD decode/encode calls guarded by `function_exists()` + `@` (WebP/BMP builds), `supportsSourceMime()`/`supportsTargetMime()` check runtime function availability; `MediaProbe::probe()` guards `function_exists('proc_open')`. README documents GIF first-frame, EXIF orientation, pixel-limit memory fatal risk, proc_open/ffprobe errors in new «Возможные ошибки» section.
- `composer.json`: `ext-gd` moved from `require` to `suggest`.
- Tests: 119/501 → 132/568 (+FileUpload 41, Conversion 9, HTTP 14, ImageConvertor 12): error mapping/lastError, actual size + validator size (HTTP fixture fake client size), failure caching/no revalidation (HTTP), isProcessed idempotency, retry errorStack clear, custom generator collision no-overwrite (unit + HTTP fixed generator), maxFileSize fallback, quality clamp, GD invalid-image warning suppression.

### 0.4.9 — unknown MIME fallback `bin` (was `dat`)

- Changed unknown/empty/null MIME fallback from `dat` to `bin` everywhere: `MimeMap::EXTENSIONS['application/octet-stream']` and `extensionFor()` fallback, `FileUpload::normalizeResultExtension()` / default `generateFilename()` fallback literals. Aligns behavior with `MimeTypes::fromType('application/octet-stream') === 'bin'` and the optional-MimeTypes README snippet.
- README: all `dat` mentions → `bin`; fixed broken `MimeTypes` snippet (fallback `MimeTypes::fromType() ?: MimeMap::extensionFor()` + final `bin`/`jpeg` guards), fixed typo in generator rules.
- Tests updated (`MimeMapTest`, `FileUploadTest` unknown MIME test renamed to `...UsesBin`); count unchanged 119 tests / 501 assertions.
- Note: user had uncommitted README edits before this commit (line wrapping, heading "Свой генератор имён", broken MimeTypes snippet); preserved intent and fixed the snippet/typo in this commit.

### 0.4.8 — README rewrite

- README rewritten in plain language: actual two-stage behavior, safe default filename generator + optional MimeTypes snippet, validation, conversion (built-in/custom callback/deferred list, soft conversion errors/statuses), error system, result fields, options, helper classes, FPM static-state limitation.
- Fixed stale/misleading README statements (gd requirements, `uploaded()` failure fields, duplicated/old generator examples, missing imports, wrong `MediaProbeResult` fields, typo).
- Code unchanged; tests still 119/501.

### 0.4.3 — safe default filename generator + MimeMap

- Added `MimeMap` (compact MIME normalization/extension map; unknown/`application/octet-stream` → `dat`, aliases jpg/pjpeg/x-png/x-bmp/x-ms-bmp; в 0.4.9 fallback заменён на `bin`).
- Default `generateFilename()` now uses `date('Y_m_d_') . '_' . uniqid(more_entropy: true) . '.' . ext` with ext from actual MIME (`$source->extension`/`MimeMap`), not client filename; fallback sanitized original extension only if MIME is null; collision suffix `_N`. Custom `filenameGenerator` still takes `FileUploadResult $source`.
- `uploaded()`/`ensureUploadedResult()` populate `FileUploadResult->extension` from detected MIME; `detectMimeType()` normalizes MIME via `MimeMap`; `allowedMimeTypes` comparison normalized.
- `composer.json` `suggest` adds `karelwintersky/arris.toolkit.mimetypes`; README documents optional MimeTypes usage + built-in default.
- Tests: +MimeMapTest (5) +3 default generator tests; 97 tests / 351 assertions.

### 0.4.4 — Conversion DTOs, custom converter, deferred conversion, safe pipeline

- Added `ConversionRequest` (readonly: source `FileUploadResult`, targetMimeType, quality, targetTempPath, force), `ConversionResult` (mimeType, extension, ?ErrorCode; `applied`/`deferred`/`failed`; `isSuccess`/`isDeferred`), `ConversionStatus` enum (`not_requested|applied|deferred|failed`).
- `ErrorCode` + `CONVERSION_DEFERRED`, `CONVERSION_UNSUPPORTED` (+ ru/en ErrorMessages); `FileUploadResult` + `conversionStatus: ?ConversionStatus`, `conversionErrorCode: ?ErrorCode` (in `toArray`/`toJson` as values); `toJson` uses `JSON_INVALID_UTF8_SUBSTITUTE`.
- `FileUpload`: public conversion API wired: `applyOption`/`applyConfig`/`validOptions` + `setConversionCallback(callable)` + `setDeferredConversionMimeTypes(array)`; callback replaces built-in with NO fallback and receives `ConversionRequest`; exceptions/non-`ConversionResult` become soft `CONVERSION_FAILED`.
- Rewrote `process()`: reads source `tmp_name` directly; converts into unique temp in targetPath (`.upload_<random>.tmp`), atomic `rename()` on success; on deferred/failed deletes temp and saves original via `move_uploaded_file()` under returned old mime/extension; upload `isSuccess=true`, `errors=[]`, status/code in result; built-in unsupported pair → `CONVERSION_UNSUPPORTED`; video/HEIC deferred via list/callback or soft-failed.
- Fixed `validate()`: sets `$validated=true` on success/reset on failure (previously dead branch + double custom validators on validate()+process()); actual `filesize(tmp_name)` used; custom validator `Throwable` caught into `ErrorCode::EXCEPTION`; `uploaded()` resets validated; `process()` throws `FileUploadException` only at exit (no double-wrap of its own exception), preserves previous exception.
- `ImageConvertor`: static `supportsSourceMime/supportsTargetMime/supportsConversion`, canonical MIME normalization (`image/bmp`/aliases), target matching canonical.
- Tests: +ConversionTest (6); 103 tests / 397 assertions.

### 0.4.5 — MediaProbe hardening

- Replaced shell `exec()` with `proc_open()` argument array (`bypass_shell`), `realpath()` absolute path (prevents leading-dash option injection), timeout (default 10s, `probe($filepath, $timeout)`), output cap 10 MB, `proc_terminate` on timeout/overflow, malformed JSON returns `false` (catches `JsonException`; class no longer throws), handles missing ffprobe.
- Tests: +2 MediaProbe tests (leading-dash filename, invalid timeout); 9 MediaProbe tests.

### 0.4.6 — hardening fixes

- `ImageConvertor` pixel limit guard (`setMaxPixels`/`getMaxPixels`, default 40M) via `getimagesize()` before `imagecreatefrom*`; test added.
- `FileUpload::setTargetPath()`/`applyOption('targetPath')`: rejects empty/whitespace path via `InvalidArgumentException` (previously produced `/`); test added.
- `Helper::getUploadLimits()`: `0` in php.ini treated as unlimited (`PHP_INT_MAX`) when computing `REAL_MAX_SIZE`/`IS_WRONG_SIZE`.
- `FileUploadResult`: `JSON_INVALID_UTF8_SUBSTITUTE` in `toJson`; tests for conversion fields/invalid UTF-8.
- Tests: 107 tests / 405 assertions.

### 0.4.7 — HTTP integration tests + docs

- Added `tests/HttpUploadIntegrationTest.php` (10 tests) + `tests/fixtures/upload_server.php`: spawns `php -S` on local free port, uploads real files via curl; covers JPEG-named-.webp no-conversion→`.jpg`, JPEG-named-.webp→PNG conversion, WebP-named-.jpeg→JPG, deferred list, deferred callback, failed callback soft error, unsupported target soft error, custom converter applied, validate()+process() validator single call, validator exception not escaping `uploaded()`.
- Removed unused private `changeExtension()` (replaced by result-extension rename).
- README updated: default generator, MimeTypes suggest, conversion DTO/deferred API, ErrorCode names, ImageConvertor actual API + max pixels, MediaProbe timeout/false, new FileUploadResult/options fields.
- Full suite: 119 tests / 501 assertions (PHP 8.2.30; verified PHP 8.4.28 in Docker).

### Generator rework + source descriptor (2026-09-18)

**Breaking change**: `filenameGenerator` signature changed from `fn(string $originalName, array $file): string` to `fn(FileUploadResult $source): string` — the generator now receives one `FileUploadResult` (stage `uploaded`) describing the source.

Motivation (bug in dch_pulsar_agent web form): a JPEG uploaded under a `.png` name was saved to disk with the client-filename extension `.png` while the DB recorded `image/jpeg`/`.jpg` (extension derived from content MIME), breaking file/DB consistency. The generator now has access to the real content MIME (`mimeType`, computed from `tmp_name`), the client path (`relativePath` = `$_FILES['full_path']`, fallback `originalName`) and the temp path (`tmpName`).

Implementation notes:
- `FileUploadResult` gained `tmpName: ?string` and `relativePath: ?string` (readonly, appended after `height`); included in `toArray()`/`toJson()`.
- `FileUpload` caches the successful `uploaded()` result (`$uploadedResult`); `process()` uses private `ensureUploadedResult()` — replays the cache, or if only `validate()` ran (no `uploaded()`), rebuilds the descriptor from the validated file, otherwise runs `uploaded()`. The cached result is passed to the generator. Critical: `process()` with an already-validated file still tries `move_uploaded_file()` (error must be `FILE_MOVE_FAILED`, not validation).
- MIME detection is lazy and cached per instance (`detectMimeType()`) — `mime_content_type()` runs at most once per file (was up to 3×). `getimagesize()` is not re-run on the non-conversion path of `process()` (reuses source dimensions).
- `withFile()` resets `uploadedResult` + `detectedMimeType` alongside `validated`/`errorStack`.
- Tests: +2 methods in `FileUploadTest` (`testFilenameGeneratorReceivesSourceResult`, `testWithFileResetsUploadCaches`), extended `FileUploadResultTest` for the new fields. 87/295 → 89/318.
- Consumers updated: dch_pulsar_agent `app/Controllers/MainController.php` (now derives extension from `$source->mimeType` via `MimeTypes::fromType()` with `pathinfo` fallback), library `demo/index.php`, `README.md`. Vendored copies in dch_pulsar and dch_pulsar_agent resynced.

### AGENTS.md rewrite (2026-08-07)

The previous AGENTS.md was an untracked draft (never committed; identical copy in `AGENTS.bak`) containing stale facts: wrong class names (`FileUploadErrorCode`/`FileUploadErrorMessages`), a non-existent two-entry PSR-4 map, a missing `Helper` class/test, and outdated test counts (73/249). Rewritten into this reference from a real test run (87 tests / 295 assertions) and source inspection.

### Package history (from git commits, 0.0.1 → 0.3.0)

`0.0.1` → `0.0.2` → `0.0.3` → `0.1.0` → `0.1.1` → `0.1.2` → `0.1.3` → `0.1.4` → `0.1.5` → `0.1.6` → `0.1.7` → `0.1.8` → `0.1.9` → `0.1.10` → `0.1.11` → `0.2.0` → `0.3.0` → `0.4.0` → `0.4.1` → `0.4.2` → `0.4.3` → `0.4.4` → `0.4.5` → `0.4.6` → `0.4.7` → `0.4.8` → `0.4.9` → `0.4.10` → `0.4.11` → `0.4.12` → `0.99.0` (HEAD). Initial commit is pre-0.0.1.
