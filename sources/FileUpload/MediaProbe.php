<?php

namespace Arris\Toolkit\FileUpload;

/**
 * Утилита для получения метаданных медиафайлов через ffprobe.
 *
 * Требует установленный ffprobe (part of ffmpeg).
 * Не выбрасывает исключений — возвращает false при ошибке.
 */
class MediaProbe
{
    private const DEFAULT_TIMEOUT = 10.0;
    private const MAX_OUTPUT_BYTES = 10 * 1024 * 1024;

    /**
     * Анализирует медиафайл и возвращает его метаданные.
     *
     * @param string $filepath Путь к файлу
     * @param float $timeout Таймаут выполнения ffprobe в секундах
     *
     * @return MediaProbeResult|false Объект с метаданными или false при ошибке
     */
    public static function probe(string $filepath, float $timeout = self::DEFAULT_TIMEOUT): MediaProbeResult|false
    {
        if (!function_exists('proc_open')) {
            return false;
        }

        if (!is_file($filepath)) {
            return false;
        }

        $realPath = realpath($filepath);
        if ($realPath === false) {
            return false;
        }

        if ($timeout <= 0) {
            return false;
        }

        // Массив аргументов: без shell и без интерпретации имени как опции,
        // поскольку realpath() возвращает абсолютный путь.
        $command = [
            'ffprobe',
            '-v', 'quiet',
            '-print_format', 'json',
            '-show_format',
            '-show_streams',
            $realPath,
        ];

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = @proc_open($command, $descriptors, $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            return false;
        }

        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + $timeout;
        $exitCode = null;
        $timedOut = false;
        $tooLarge = false;

        try {
            while (true) {
                $status = proc_get_status($process);

                $read = [];
                if (!feof($pipes[1])) {
                    $read[] = $pipes[1];
                }
                if (!feof($pipes[2])) {
                    $read[] = $pipes[2];
                }

                if ($read !== []) {
                    $remaining = $deadline - microtime(true);
                    if ($remaining <= 0) {
                        $timedOut = true;
                        break;
                    }

                    $sec = (int)floor($remaining);
                    $usec = (int)(($remaining - $sec) * 1_000_000);
                    $write = null;
                    $except = null;
                    $ready = @stream_select($read, $write, $except, $sec, $usec);
                    if ($ready === false) {
                        break;
                    }

                    foreach ($read as $stream) {
                        $chunk = fread($stream, 8192);
                        if ($chunk === false || $chunk === '') {
                            continue;
                        }
                        if ($stream === $pipes[1]) {
                            $stdout .= $chunk;
                        } else {
                            $stderr .= $chunk;
                        }
                    }

                    if (strlen($stdout) + strlen($stderr) > self::MAX_OUTPUT_BYTES) {
                        $tooLarge = true;
                        break;
                    }
                } else {
                    usleep(10_000);
                }

                if (!$status['running']) {
                    $exitCode = $status['exitcode'];
                    break;
                }

                if (microtime(true) >= $deadline) {
                    $timedOut = true;
                    break;
                }
            }

            if ($timedOut || $tooLarge) {
                @proc_terminate($process, 9);
            }

            // Вычитываем остатки пайпов, чтобы proc_close не заблокировался.
            stream_set_blocking($pipes[1], true);
            stream_set_blocking($pipes[2], true);
            $stdout .= (string)stream_get_contents($pipes[1]);
            $stderr .= (string)stream_get_contents($pipes[2]);
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }

            $closeCode = proc_close($process);
        }

        if ($timedOut || $tooLarge) {
            return false;
        }

        if ($exitCode === null || $exitCode === -1) {
            $exitCode = $closeCode;
        }

        if ($exitCode !== 0 || trim($stdout) === '') {
            return false;
        }

        try {
            $data = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }

        if (!is_array($data)) {
            return false;
        }

        return self::extract($data);
    }

    /**
     * Извлекает ключевые поля из сырых данных ffprobe.
     */
    private static function extract(array $data): MediaProbeResult
    {
        $format = $data['format'] ?? [];
        $streams = $data['streams'] ?? [];

        // Ищем первый видео-поток
        $video = null;
        foreach ($streams as $stream) {
            if (($stream['codec_type'] ?? '') === 'video') {
                $video = $stream;
                break;
            }
        }

        // Ищем первый аудио-поток
        $audio = null;
        foreach ($streams as $stream) {
            if (($stream['codec_type'] ?? '') === 'audio') {
                $audio = $stream;
                break;
            }
        }

        return new MediaProbeResult(
            duration:       self::toFloat($format['duration'] ?? null),
            size:           self::toInt($format['size'] ?? null),
            bitrate:        self::toInt($format['bit_rate'] ?? null),
            format:         $format['format_name'] ?? null,
            width:          self::toInt($video['width'] ?? null),
            height:         self::toInt($video['height'] ?? null),
            videoCodec:     $video['codec_name'] ?? null,
            videoBitrate:   self::toInt($video['bit_rate'] ?? null),
            fps:            self::parseFps($video['r_frame_rate'] ?? null),
            pixelFormat:    $video['pix_fmt'] ?? null,
            audioCodec:     $audio['codec_name'] ?? null,
            audioBitrate:   self::toInt($audio['bit_rate'] ?? null),
            sampleRate:     self::toInt($audio['sample_rate'] ?? null),
            channels:       self::toInt($audio['channels'] ?? null),
            channelLayout:  $audio['channel_layout'] ?? null,
        );
    }

    /**
     * Парсит frame rate из строки-дроби ("30/1", "30000/1001") в float.
     */
    private static function parseFps(?string $rate): ?float
    {
        if ($rate === null || $rate === '') {
            return null;
        }

        if (str_contains($rate, '/')) {
            [$num, $den] = explode('/', $rate, 2);
            $den = (float)$den;
            if ($den === 0.0) {
                return null;
            }
            return round((float)$num / $den, 2);
        }

        return (float)$rate;
    }

    private static function toInt(mixed $value): ?int
    {
        return $value !== null ? (int)$value : null;
    }

    private static function toFloat(mixed $value): ?float
    {
        return $value !== null ? (float)$value : null;
    }
}
