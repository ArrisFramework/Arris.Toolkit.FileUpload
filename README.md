# FileUpload — загрузка файлов с валидацией и конвертацией

Библиотека для приёма загруженных файлов: проверка MIME и размера, безопасное имя на диске, конвертация изображений через GD или свой конвертер, отложенная конвертация для HEIC/видео, единая система кодов ошибок с переводами.

## Требования

- PHP 8.2+ (проверено на 8.2 и 8.4)
- `ext-fileinfo`
- опционально:
  - `ext-gd` — нужен для встроенной конвертации изображений (`ImageConvertor`); указан в `suggest`. Без GD (или без нужных GD-функций, например WebP) конвертация вернёт `false` / мягкую ошибку конверсии
  - `karelwintersky/arris.toolkit.mimetypes` — расширенная карта MIME для кастомных генераторов имён (указан в `suggest`)
  - `ffprobe` (из ffmpeg) — для `MediaProbe`

## Установка

```bash
composer require karelwintersky/arris.php-file-upload
```

## Быстрый старт

```php
use Arris\Toolkit\FileUpload;

$upload = FileUpload::fromFile($_FILES['photo'])
    ->setTargetPath('/var/www/uploads/')
    ->allowMimeTypes(['image/jpeg', 'image/png', 'image/webp'])
    ->setMaxFileSize(5 * 1024 * 1024)
    ->setTargetMimeType('image/webp', 85);

$result = $upload->process();

if ($result->isSuccess) {
    echo $result->fullPath; // /var/www/uploads/2026_12_18__a1b2c3d4.webp
} else {
    echo implode(', ', $result->errors);
}
```

Пример выше примет JPEG, PNG или WebP (независимо от расширения в имени файла) и сохранит его в WebP. 
Если исходный файл уже WebP, перекодирования не будет, но расширение на диске всё равно будет правильным — `.webp`.

## Два этапа загрузки

### `uploaded()` — проверка файла

Проверяет, что файл действительно пришёл через HTTP (`is_uploaded_file()`), что нет ошибки загрузки PHP и что файл прошёл валидацию: 
MIME, размер, кастомные валидаторы. Возвращает `FileUploadResult` со стадией `uploaded`.

```php
$upload = FileUpload::fromFile($_FILES['photo']);

$check = $upload->uploaded();

if (!$check->isSuccess) {
    echo $check->errors[0];
}

// При успехе доступны:
$check->mimeType;      // фактический MIME по содержимому, например image/jpeg
$check->extension;     // расширение по MIME, например jpg
$check->size;          // размер в байтах
$check->tmpName;       // временный путь загруженного файла
$check->width;         // ширина, если это изображение
$check->height;        // высота, если это изображение
```

При ошибке заполнены `errors`/`lastError`; остальные поля могут быть `null`.

### `process()` — конвертация и сохранение

Если до этого уже вызывался `uploaded()`, повторной валидации не будет. Если вызывался только `validate()`, `process()` 
тоже не станет прогонять валидаторы второй раз (в том числе после неуспешной валидации). Если не вызывалось ничего — `process()` сам выполнит загрузку/валидацию.

`process()` идемпотентен: после успешного сохранения флаг `isProcessed()` (алиас `is_processed()`) становится `true`, а повторный вызов `process()` сразу возвращает тот же `FileUploadResult` и не создаёт новый файл.

```php
$result = $upload->process();

if ($result->isSuccess) {
    echo $result->savedName;         // 2026_12_18__a1b2c3d4.webp
    echo $result->fullPath;          // /var/www/uploads/2026_12_18__a1b2c3d4.webp
    echo $result->radix;             // 2026_12_18__a1b2c3d4
    echo $result->mimeType;          // image/webp — фактический MIME сохранённого файла
    echo $result->extension;         // webp
    echo $result->size;              // 102400
    echo $result->conversionStatus;  // ConversionStatus::APPLIED
}
```

### Рабочий temp-каталог, `preserveTempFile()` и `cleanup()`

Перед первой обработкой (`process()` или `processCopy()`) загруженный файл один раз переносится в собственный рабочий каталог библиотеки (`sys_get_temp_dir()/arris_upload_*`, права `0700`) под безопасным сгенерированным именем. Этот каталог становится исходником для всех операций над загрузкой; путь к нему можно получить через `$upload->getTempPath()` (до первой обработки — `null`).

По умолчанию каталог удаляется автоматически при уничтожении объекта/завершении запроса. Если файл нужно сохранить (например, для отложенной обработки после `process()`), включите `preserveTempFile()` — автоудаление отключается, а удаление выполняется только вручную через `cleanup()`:

```php
$upload->preserveTempFile(true); // или глобально: FileUpload::setDefaultConfig(['preserveTempFile' => true])

$result = $upload->process();
$tempPath = $upload->getTempPath();

// ... используем $tempPath ...

$upload->cleanup(); // удаляет рабочий каталог и файл
```

Опция `preserveTempFile` работает как через `setDefaultConfig()`/`applyOption()`, так и на конкретном загрузчике (`$upload->preserveTempFile()` или конфиг конструктора); значение инстанса переопределяет глобальное.

### `processCopy()` — дополнительные файлы/превью

`processCopy()` сохраняет дополнительную копию (или конвертирует её) из того же рабочего исходника, не меняя основной результат `process()` и не выставляя `isProcessed()`:

```php
$primary = $upload->process();
$thumb = $upload->processCopy('photo_thumb.jpg', 'image/jpeg', 80);
$webp  = $upload->processCopy('photo.webp', 'image/webp', 85);
```

Сигнатура:

```php
processCopy(
    ?string $filename = null,          // имя без пути; null — текущий генератор
    ?string $targetMimeType = null,    // null — текущая настройка
    ?int $quality = null,              // 0..100; null — текущая настройка
    ?string $targetPath = null,        // null — текущий targetPath
    ?bool $force = null                // null — текущая настройка
): FileUploadResult
```

Явно указанное имя копии не санитизируется; при совпадении с существующим файлом возвращается `FILE_MOVE_FAILED` без перезаписи. После завершения работы с копиями вызовите `cleanup()`, если не нужен сохранённый temp-каталог.

## Конфигурация

Настройки можно задать тремя способами: глобально через `setDefaultConfig()` / `applyOption()`, либо на конкретной загрузке через fluent-сеттеры. 
Глобальный конфиг удобно задавать один раз при старте приложения.

```php
use Arris\Toolkit\FileUpload;

FileUpload::setDefaultConfig([
    'targetPath'       => '/var/www/uploads/',
    'allowedMimeTypes' => ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'video/mp4', 'video/webm'],
    'maxFileSize'      => 10 * 1024 * 1024,
    'minFileSize'      => 1024,
    'throwExceptions'  => false,
]);
```

На инстансе:

```php
$upload = FileUpload::fromFile($_FILES['photo'])
    ->setTargetPath('/var/www/uploads/')
    ->allowMimeTypes(['image/jpeg', 'image/png'])
    ->setMaxFileSize(5 * 1024 * 1024)
    ->setMinFileSize(1024)
    ->setTargetMimeType('image/webp', 85)
    ->setLocale('en');
```

Отдельной опцией:

```php
FileUpload::applyOption('targetPath', '/var/www/photos/');
FileUpload::applyOption('targetMimeType', 'image/webp');
FileUpload::applyOption('targetImageQuality', 85);
FileUpload::applyOption('locale', 'en');
```

Все доступные опции перечислены в разделе [Доступные опции](#доступные-опции).

## Имя сохраняемого файла

### По умолчанию

Имя генерируется автоматически:

```
<YYYY_MM_DD>__<uniqid(more_entropy: true)>.<расширение по MIME>
```

Например: `2026_12_18__6a54ecb92ab665.66414808.jpg`.

Расширение берётся из **фактического содержимого** файла (`$source->mimeType`), а не из имени, которое прислал браузер:

- `image/jpeg`  → `jpg`
- `image/png`   → `png`
- `image/gif`   → `gif`
- `image/webp`  → `webp`
- `image/bmp`   → `bmp`
- `image/heic`  → `heic`
- `video/mp4`   → `mp4`
- `video/webm`  → `webm`
- неизвестный MIME и `application/octet-stream` → `bin`

Поэтому ситуация «загрузили JPEG с именем `photo.webp`» не приводит к файлу `.webp` с JPEG внутри. 
Если имя уже занято, добавляется суффикс `_1`, `_2`, … (для дефолтного генератора). Публикация файла выполняется атомарно без перезаписи существующего файла.

Имя, возвращённое кастомным генератором, используется как есть (библиотека его не санитизирует). Если файл с таким именем уже существует, загрузка завершится ошибкой `FILE_MOVE_FAILED` — существующий файл не перезаписывается.

### Свой генератор имён

Генератор получает один аргумент — `FileUploadResult` стадии `uploaded` с уже собранными метаданными — и возвращает имя файла без пути:

Пример кастомного генератора:
```php
use Arris\Toolkit\FileUploadResult;

$upload->setFilenameGenerator(function (FileUploadResult $source): string {
    return date('Y_m_d_') . uniqid(more_entropy: true) . ($source->extension ? '.' . $source->extension : '');
});
```

Что доступно в `$source`:

| Поле | Что это |
|------|---------|
| `mimeType` | Фактический MIME по содержимому файла (не из `$_FILES[*]['type']`) |
| `extension` | Расширение, уже вычисленное по MIME через `MimeMap` |
| `tmpName` | Временный путь загруженного файла (`tmp_name`) |
| `relativePath` | Путь, как его прислал клиент (`full_path`); для одиночной загрузки обычно совпадает с `originalName` |
| `originalName` | Исходное имя файла на клиенте |
| `size` | Размер в байтах |
| `width` / `height` | Размеры изображения (только для `image/*`) |

Генератор вызывается до перемещения файла и до конверсии. 

- возвращать только имя файла, без `targetPath`;
- возвращённое значение библиотека не санитизирует — если в нём может быть `../`, `/` или спецсимволы, нормализуйте имя сами;
- если включена конверсия, итоговое расширение всё равно будет заменено на `extension`/`mimeType` из `ConversionResult`;
- MIME уже определён, повторно вызывать `mime_content_type()` внутри генератора не нужно.

Если нужна более полная карта MIME-типов, можно поставить `karelwintersky/arris.toolkit.mimetypes` (указан в `suggest`).

#### Свой генератор с полной картой MIME (опциональный пакет `MimeTypes`)

Встроенный `MimeMap` уже покрывает основные форматы (jpeg/png/gif/webp/bmp/heic/mp4/webm/pdf и т.п.). Пример ниже нужен только если установлен `karelwintersky/arris.toolkit.mimetypes` и требуется его полная таблица. Это именно пример своего генератора — дефолтный генератор при этом полностью заменяется.

```php
use Arris\Toolkit\FileUpload;
use Arris\Toolkit\FileUpload\MimeMap;
use Arris\Toolkit\FileUploadResult;
use Arris\Toolkit\MimeTypes;

FileUpload::setDefaultConfig([
    'filenameGenerator' => function (FileUploadResult $source): string {
        $extension = $source->mimeType !== null
            ? MimeTypes::fromType($source->mimeType)
            : MimeMap::sanitizeExtension(
                (string)pathinfo($source->relativePath ?: $source->originalName ?: '', PATHINFO_EXTENSION)
            );

        if ($extension === '') {
            $extension = 'bin';
        }
        if ($extension === 'jpeg') {
            $extension = 'jpg';
        }

        return date('Y_m_d_') . '_' . uniqid(more_entropy: true) . '.' . $extension;
    },
]);
```

## Валидация

Встроенные проверки:

```php
$upload = FileUpload::fromFile($_FILES['photo'])
    ->allowMimeTypes(['image/jpeg', 'image/png'])
    ->setMaxFileSize(5 * 1024 * 1024)
    ->setMinFileSize(1024);
```

- `allowedMimeTypes` сравнивается с **фактическим** MIME файла (алиасы вроде `image/jpg` нормализуются в `image/jpeg`).
- Размер берётся из реального временного файла (`filesize(tmp_name)`), а не из переданного клиентом массива; это же значение попадает в `FileUploadResult->size`.
- `setMaxFileSize(0)` означает «без ограничения». Отрицательное или некорректное значение заменяется на `upload_max_filesize` из `php.ini` (если там `0` — без ограничения).

Кастомные валидаторы получают массив файла `$_FILES[...]`, в котором поле `size` уже заменено на фактический размер файла с диска, и возвращают:

- `true` — проверка пройдена;
- `false` — ошибка с сообщением по умолчанию «Ошибка валидации файла»;
- строку — ошибка с этим сообщением.

```php
$upload = FileUpload::fromFile($_FILES['document'])
    ->setTargetPath('/var/www/docs/')
    ->addValidator(function (array $file): bool|string {
        if ($file['size'] < 1024) {
            return 'Файл слишком маленький (минимум 1 KB)';
        }
        return true;
    })
    ->addValidator(function (array $file): bool|string {
        if (preg_match('/[^a-zA-Z0-9._-]/', $file['name'])) {
            return 'Имя файла содержит недопустимые символы';
        }
        return true;
    });
```

Проверки работают в режиме collect-all: сначала проверяются обязательные условия (файл задан, загружен через HTTP, нет ошибки PHP), затем собираются **все** ошибки MIME/размера/кастомных валидаторов. Если кастомный валидатор выбросит исключение, оно не «вылетит» наружу: ошибка попадёт в результат как `EXCEPTION`, а валидация завершится неудачей.

## Конверсия

Конверсия включается через `setTargetMimeType($mime, $quality = 90, $force = false)`.

- Если `targetMimeType` не задан — файл сохраняется как есть, но расширение всё равно приводится к фактическому MIME.
- Если фактический MIME уже совпадает с целевым и `force = false` — перекодирования нет, расширение остаётся правильным (например, JPEG с именем `photo.webp` при `targetMimeType = image/jpeg` сохранится как `.jpg`).
- `force = true` заставляет перекодировать даже в тот же формат (например, пережать JPEG).

```php
$upload = FileUpload::fromFile($_FILES['photo'])
    ->setTargetPath('/var/www/images/')
    ->allowMimeTypes(['image/jpeg', 'image/png', 'image/webp'])
    ->setTargetMimeType('image/webp', 85);

$result = $upload->process();
// при успехе: $result->extension === 'webp', $result->mimeType === 'image/webp'
```

### Встроенные форматы

| Исходный формат | В какой можно конвертировать |
|-----------------|------------------------------|
| JPEG | JPEG, PNG, GIF, WebP |
| PNG | JPEG, PNG, GIF, WebP |
| GIF | JPEG, PNG, GIF, WebP |
| WebP | JPEG, PNG, GIF, WebP |
| BMP | JPEG, PNG, GIF, WebP |

Встроенный конвертер работает через GD. HEIC, видео и прочие форматы в него не входят — для них используйте кастомный конвертер или отложенную конверсию.

### Свой конвертер

`setConversionCallback()` **полностью заменяет** встроенный конвертер: если ваш колбэк не справился, фолбэка на `ImageConvertor` не будет.

Колбэк получает `ConversionRequest`:

| Поле | Что это |
|------|---------|
| `source` | `FileUploadResult` исходного файла стадии `uploaded` (`tmpName`, `mimeType`, `extension`, `size`, `width`, `height`, …) |
| `targetMimeType` | Целевой MIME (нормализованный) |
| `quality` | Качество конвертации |
| `targetTempPath` | Уникальный временный путь в целевом каталоге — сюда нужно записать результат |
| `force` | Принудительная конвертация |

И возвращает `ConversionResult`:

- `ConversionResult::applied($mimeType, $extension)` — всё готово, файл записан в `targetTempPath`;
- `ConversionResult::deferred($request->source)` — конверсия отложена (файл будет сохранён как оригинал);
- `ConversionResult::failed($request->source, ErrorCode::CONVERSION_FAILED)` — ошибка конвертации (оригинал всё равно сохранится).

```php
use Arris\Toolkit\FileUpload\ConversionRequest;
use Arris\Toolkit\FileUpload\ConversionResult;
use Arris\Toolkit\FileUpload\ErrorCode;
use Arris\Toolkit\FileUpload\ImageConvertor;
use Arris\Toolkit\FileUpload\MimeMap;

$upload->setConversionCallback(function (ConversionRequest $request): ConversionResult {
    $source = $request->source;

    // HEIC и видео откладываем на потом (например, до крона)
    if (in_array($source->mimeType, ['image/heic', 'video/mp4', 'video/webm'], true)) {
        return ConversionResult::deferred($source);
    }

    // Обычные изображения конвертируем встроенным ImageConvertor
    if (in_array($source->mimeType, ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp'], true)) {
        $ok = (new ImageConvertor($source->tmpName))
            ->setTargetFormat($request->targetMimeType)
            ->setQuality($request->quality)
            ->convert($request->targetTempPath);

        return $ok
            ? ConversionResult::applied($request->targetMimeType, MimeMap::extensionFor($request->targetMimeType))
            : ConversionResult::failed($source, ErrorCode::CONVERSION_FAILED);
    }

    return ConversionResult::failed($source, ErrorCode::CONVERSION_UNSUPPORTED);
});
```

Если колбэк выбросит исключение или вернёт не `ConversionResult`, библиотека считает конверсию неуспешной (`CONVERSION_FAILED`), но загрузку не проваливает.

### Отложенная конверсия без своего конвертера

Если встроенный конвертер должен работать как обычно, а HEIC/видео нужно просто сохранить и обработать позже:

```php
$upload->setTargetMimeType('image/jpeg', 85)
    ->setDeferredConversionMimeTypes(['image/heic', 'video/mp4', 'video/webm']);
```

Для перечисленных исходных MIME конвертер не вызывается: файл сохраняется как оригинал с расширением по фактическому MIME (`.heic`, `.mp4`, `.webm`), а в результате выставляются статус и код причины.

### Ошибка конвертации — не ошибка загрузки

Если конвертация не удалась или отложена, загрузка всё равно считается успешной: оригинальный файл сохранён, `isSuccess = true`, `errors = []`. Причина находится в отдельных полях результата:

```php
$result->conversionStatus;     // ConversionStatus::APPLIED | DEFERRED | FAILED | NOT_REQUESTED
$result->conversionErrorCode;  // null | ErrorCode::CONVERSION_DEFERRED | CONVERSION_FAILED | CONVERSION_UNSUPPORTED
```

| Ситуация | `conversionStatus` | `conversionErrorCode` |
|----------|--------------------|-----------------------|
| Конверсия не требовалась | `NOT_REQUESTED` | `null` |
| Успешно сконвертировано | `APPLIED` | `null` |
| Отложено (`deferredConversionMimeTypes` или `ConversionResult::deferred()`) | `DEFERRED` | `CONVERSION_DEFERRED` |
| Ошибка конвертера или неподдерживаемая пара | `FAILED` | код, который вернул конвертер (`CONVERSION_FAILED`, `CONVERSION_UNSUPPORTED`, …) |

Конвертация пишет результат во временный файл `.upload_<random>.tmp` в целевом каталоге и только после успеха переименовывает его в финальный путь. При ошибке временный файл удаляется, частичный финальный файл не остаётся.

## Система ошибок

### Коды ошибок

Ошибки загрузки складываются в стек с типизированным кодом `ErrorCode` и параметрами:

```php
use Arris\Toolkit\FileUpload\ErrorCode;

$stack = $upload->getErrorStack();
// [
//     ['code' => ErrorCode::FILE_TOO_LARGE, 'params' => []],
//     ['code' => ErrorCode::VALIDATOR_FAILED, 'params' => ['message' => 'Файл повреждён']],
// ]

foreach ($stack as $entry) {
    echo $entry['code']->value; // например 'file_too_large'
}
```

Основные коды: `FILE_NOT_SET`, `NOT_UPLOADED`, `UPLOAD_ERR_*`, `INVALID_MIME_TYPE`, `FILE_TOO_SMALL`, `FILE_TOO_LARGE`, `VALIDATOR_FAILED`, `TARGET_PATH_NOT_SET`, `TARGET_DIR_CREATE_FAILED`, `FILE_MOVE_FAILED`, `CONVERSION_FAILED`, `CONVERSION_DEFERRED`, `CONVERSION_UNSUPPORTED`, `EXCEPTION`.

### Человекочитаемые сообщения

```php
$errors = $upload->getErrors();
// ['Файл слишком большой', 'Файл повреждён']
```

Сообщения можно переопределить:

```php
use Arris\Toolkit\FileUpload\ErrorCode;
use Arris\Toolkit\FileUpload\ErrorMessages;

// Одно сообщение
ErrorMessages::setMessage(ErrorCode::FILE_TOO_LARGE, 'Максимум 10 МБ!');

// Пакетно
ErrorMessages::setMessages([
    'file_too_large'    => 'Maximum 10 MB',
    'file_too_small'    => 'Minimum 1 KB',
    'invalid_mime_type' => 'Unsupported file type: {mime_type}',
    'validator_failed'  => '{message}',
]);
```

В шаблонах доступны параметры `{mime_type}` и `{message}`.

### Локализация

Встроенные локали: `ru` (по умолчанию) и `en`.

```php
// На инстансе
$upload->setLocale('en');

// Глобально в конфиге
FileUpload::setDefaultConfig(['locale' => 'en']);

// Или через applyOption
FileUpload::applyOption('locale', 'en');

// Для уже собранного результата
$errors = $upload->setLocale('ru')->getErrors();
```

### Тихий режим и исключения

По умолчанию `process()` не бросает исключений, а возвращает неуспешный `FileUploadResult`:

```php
$result = $upload->process();

if (!$result->isSuccess) {
    echo $result->lastError;
    print_r($result->errors);
}
```

Если включить `throwExceptions`:

```php
use Arris\Toolkit\FileUploadException;

FileUpload::applyOption('throwExceptions', true);

try {
    $result = $upload->process();
} catch (FileUploadException $e) {
    echo $e->getMessage();
    print_r($e->getErrors());
}
```

## Множественная загрузка

```php
$photoKeys = array_keys($_FILES['photos']['tmp_name']);

foreach ($photoKeys as $photoId) {
    $upload = FileUpload::fromFile($_FILES['photos'], $photoId);

    $check = $upload->uploaded();
    if (!$check->isSuccess) {
        continue;
    }

    $result = $upload->process();
    if ($result->isSuccess) {
        // $result->savedName, $result->fullPath, $result->mimeType, ...
    }
}
```

## Несколько файлов из одной загрузки (превью)

`process()` сохраняет **один** основной файл и после успеха помечает инстанс как обработанный (`isProcessed() === true`), поэтому повторный `process()` на том же инстансе вернёт тот же результат.

Исходник хранится в рабочем temp-каталоге до очистки, поэтому для дополнительных копий используйте `processCopy()`:

```php
$primary = $upload->process();

if ($primary->isSuccess) {
    $preview = $upload->processCopy('photo_thumb.jpg', 'image/jpeg', 80);
    $small   = $upload->processCopy('photo_small.jpg', 'image/jpeg', 60, '/var/www/uploads/thumbs/');
}

// при необходимости удалить temp-исходник вручную:
$upload->cleanup();
```

Также можно использовать `getTempPath()` как исходник для `ImageConvertor`/`MediaProbe` или генерировать дополнительные файлы внутри `setConversionCallback()` (колбэк получает `$request->source->tmpName` — рабочую копию). Не создавайте несколько экземпляров `FileUpload` от одного и того же `$_FILES`.

## FileUploadResult

Общий объект результата для `uploaded()` и `process()`.

| Поле | Тип | Описание |
|------|-----|----------|
| `isSuccess` | `bool` | Успешность операции |
| `stage` | `string\|null` | `'uploaded'` или `'processed'` |
| `originalName` | `string\|null` | Исходное имя файла на клиенте |
| `savedName` | `string\|null` | Имя сохранённого файла (без пути) |
| `path` | `string\|null` | Каталог сохранения |
| `fullPath` | `string\|null` | Полный путь к сохранённому файлу |
| `mimeType` | `string\|null` | Фактический MIME (нормализованный) |
| `size` | `int\|null` | Размер в байтах |
| `lastError` | `string\|null` | Последняя ошибка (строка) |
| `errors` | `array` | Массив ошибок загрузки |
| `radix` | `string\|null` | Имя файла без расширения |
| `extension` | `string\|null` | Расширение без точки (на стадии `uploaded` — по фактическому MIME) |
| `width` | `int\|null` | Ширина изображения |
| `height` | `int\|null` | Высота изображения |
| `tmpName` | `string\|null` | Временный путь исходного файла (`tmp_name`); на стадии `uploaded` — путь от PHP, в колбэках/генераторе при обработке — рабочая копия в temp-каталоге библиотеки |
| `relativePath` | `string\|null` | Путь, как его передал клиент (`full_path`); для обычной загрузки = `originalName` |
| `conversionStatus` | `ConversionStatus\|null` | Статус конверсии: `not_requested`, `applied`, `deferred`, `failed` |
| `conversionErrorCode` | `ErrorCode\|null` | Код причины, по которой конверсия не выполнена |

Сериализация:

```php
$result->toJson();      // JSON-строка
$result->toJson(true);  // JSON с форматированием
$result->toArray();     // PHP-массив
(string) $result;       // JSON через __toString
```

## Доступные опции

Опции работают через `setDefaultConfig()`, `applyOption()` и соответствующие fluent-сеттеры.

| Опция | Тип | Описание |
|-------|-----|----------|
| `targetPath` | `string` | Каталог сохранения; пустая строка запрещена (`InvalidArgumentException`) |
| `allowedMimeTypes` | `array` | Разрешённые MIME-типы (по фактическому содержимому) |
| `maxFileSize` | `int` | Максимальный размер в байтах; `0` — без ограничения; некорректное/отрицательное значение → `upload_max_filesize` из `php.ini` |
| `minFileSize` | `int` | Минимальный размер в байтах |
| `filenameGenerator` | `callable` | Генератор имени `fn(FileUploadResult $source): string`; имя используется как есть |
| `throwExceptions` | `bool` | Бросать `FileUploadException` вместо возврата неуспешного результата |
| `validators` | `array` | Массив callable-валидаторов |
| `targetMimeType` | `string` | Целевой MIME для конверсии |
| `targetImageQuality` | `int` | Качество конверсии (0–100, значения ограничиваются) |
| `locale` | `string` | Локаль сообщений (`'ru'` или `'en'`) |
| `conversionCallback` | `callable` | Свой конвертер `fn(ConversionRequest): ConversionResult`; заменяет встроенный |
| `deferredConversionMimeTypes` | `array` | Исходные MIME, для которых конверсия откладывается |
| `preserveTempFile` | `bool` | Не удалять рабочий temp-каталог автоматически (по умолчанию `false`); удаление — вручную через `cleanup()` |

## Вспомогательные классы

Все классы находятся в неймспейсе `Arris\Toolkit\FileUpload\*` (основные — `Arris\Toolkit\FileUpload`, `Arris\Toolkit\FileUploadResult`, `Arris\Toolkit\FileUploadException`).

### MimeMap

Компактная карта MIME-типов и расширений без внешних зависимостей:

```php
use Arris\Toolkit\FileUpload\MimeMap;

MimeMap::normalize('image/jpg');          // image/jpeg
MimeMap::extensionFor('image/jpeg');      // jpg
MimeMap::extensionFor('application/octet-stream'); // bin
MimeMap::extensionFor('application/x-unknown');    // bin
MimeMap::sanitizeExtension('.JPG');       // jpg
MimeMap::isImage('image/webp');           // true
```

### ImageConvertor

Конвертер изображений на GD:

```php
use Arris\Toolkit\FileUpload\ImageConvertor;

$ok = (new ImageConvertor('/path/to/photo.jpg'))
    ->setTargetFormat('image/webp')
    ->setQuality(85)
    ->convert('/path/to/output/photo.webp');
```

Поддерживаются исходные форматы JPEG, PNG, GIF, WebP, BMP и целевые JPEG, PNG, GIF, WebP. Перед декодированием проверяется лимит пикселей (защита от decompression bomb, по умолчанию 40 млн), его можно изменить:

```php
ImageConvertor::setMaxPixels(20_000_000);
```

### MediaProbe

Обёртка над `ffprobe` для метаданных медиафайлов:

```php
use Arris\Toolkit\FileUpload\MediaProbe;

$info = MediaProbe::probe('/path/to/video.mp4', timeout: 10.0);

if ($info !== false) {
    echo $info->width;        // 1920
    echo $info->height;       // 1080
    echo $info->videoCodec;   // h264
    echo $info->duration;     // 125.4
}
```

Возвращает `MediaProbeResult` или `false` при ошибке (файл не найден, ffprobe недоступен, ненулевой код выхода, некорректный JSON, таймаут). Исключений не выбрасывает. `ffprobe` запускается через `proc_open` с массивом аргументов (без shell), абсолютным путём через `realpath()` и таймаутом по умолчанию 10 секунд.

### Helper

```php
use Arris\Toolkit\FileUpload\Helper;

Helper::returnBytes('64M');    // 67108864
Helper::returnBytes('1.5G');   // 1610612736
Helper::returnBytes('1024K');  // 1048576
Helper::returnBytes(1024);     // 1024

Helper::getIniValue('upload_max_filesize');
Helper::getIniValue('post_max_size');

$limits = Helper::getUploadLimits('64M');
// POST_MAX_SIZE   — post_max_size в байтах
// UPLOAD_MAX_SIZE — upload_max_filesize в байтах
// CONFIG_MAX_SIZE — прикладной лимит (64M) в байтах
// REAL_MAX_SIZE   — минимум из эффективных лимитов (0 в php.ini = без ограничения)
// IS_WRONG_SIZE   — true, если конфиг превышает физические лимиты
```

## Возможные ошибки

- **Лимиты PHP на загрузку**: `upload_max_filesize`, `post_max_size`, `max_file_uploads` могут оборвать загрузку до вызова библиотеки; в результате будет `UPLOAD_ERR_INI_SIZE`/`UPLOAD_ERR_FORM_SIZE`/`UPLOAD_ERR_NO_FILE` и т.п. Проверяйте `Helper::getUploadLimits()`.
- **Встроенная конвертация изображений (GD)**:
  - анимированные GIF сохраняются только первым кадром;
  - EXIF orientation не применяется — фото с поворотом камеры может остаться повёрнутым;
  - лимит пикселей по умолчанию — 40 млн (`ImageConvertor::setMaxPixels()`). Декодирование такого изображения может занять ~160 МБ памяти и превысить `memory_limit`, что приводит к фатальному завершению запроса (не перехватывается как `false`); при ограниченной памяти уменьшите лимит;
  - если в сборке GD нет нужных функций (например, WebP/BMP), `ImageConvertor` вернёт `false`; для встроенной конвертации это мягкая ошибка `CONVERSION_FAILED`/`CONVERSION_UNSUPPORTED`, файл-оригинал сохранится.
- **`MediaProbe`**: требует `ffprobe` в `PATH`; если `proc_open` отключён в `disable_functions`, `probe()` вернёт `false`. Таймаут по умолчанию 10 секунд; по таймауту процесс завершается и возвращается `false`.
- **Кастомный генератор имён**: возвращаемое имя не санитизируется и используется как есть; ответственность за отсутствие `../`, `/` и опасных символов — на генераторе. При совпадении имени существующий файл не перезаписывается (ошибка `FILE_MOVE_FAILED`).
- **Рабочий temp-каталог**: при `preserveTempFile = true` каталог в `sys_get_temp_dir()` остаётся на диске до явного `cleanup()` — приложение отвечает за очистку (в том числе после фатальных ошибок/`SIGKILL`, когда автоудаление может не сработать). Без `preserveTempFile` очистка выполняется через `__destruct()` и shutdown-хук, но не гарантируется при аварийном завершении процесса.
- **`throwExceptions = true`**: исключение бросается только в `process()` и `processCopy()`; `uploaded()` и `validate()` всегда возвращают результат/`bool`.

## Ограничения

Глобальные настройки (`FileUpload::setDefaultConfig()` / `applyOption()`) и локализация `ErrorMessages` хранятся в статическом состоянии процесса. Для PHP-FPM это безопасно, так как состояние сбрасывается на каждом запросе. Если библиотека будет использоваться в long-running воркерах (Octane, Swoole, RoadRunner, очереди), нужно изолировать конфигурацию и переводы по инстансу/запросу — это зафиксировано в `AGENTS.md`.

## Лицензия

MIT License
