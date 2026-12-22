<?php

namespace App\Security;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

class VideoSpool
{
    private const SUFFIXES = ['input', 'request-tmp', 'request', 'processing', 'result-tmp', 'result', 'invalid', 'failed'];

    /**
     * Submit bytes, never paths or command arguments supplied by the client.
     * No FFmpeg process runs in PHP; only the isolated worker touches the video.
     */
    public function normalize(UploadedFile $file, string $type, string $field): string
    {
        $directory = config('media.video_spool_dir');
        if (! is_string($directory) || $directory === '' || ! is_dir($directory) || ! is_writable($directory)) {
            $this->unavailable();
        }
        $directory = realpath($directory);
        if ($directory === false || ! $this->ready($directory)) {
            $this->unavailable();
        }

        // One in-flight video per application across authenticated sessions/workers.
        // The same persistent lock store is required by session security.
        $lock = Cache::store(config('session.block_store'))->lock('video-normalize-v1', 90);
        if (! $lock->get()) {
            $this->unavailable();
        }

        $base = $directory.DIRECTORY_SEPARATOR.bin2hex(random_bytes(16));
        try {
            $this->writeExclusive($base.'.input', $file->get());
            $this->writeExclusive($base.'.request-tmp', match ($type) {
                'video/mp4' => 'mp4',
                'video/webm' => 'webm',
                default => throw ValidationException::withMessages([$field => 'Unsupported video format.']),
            });
            if (! @rename($base.'.request-tmp', $base.'.request')) {
                $this->unavailable();
            }

            $deadline = hrtime(true) + (int) config('media.video_wait_seconds') * 1_000_000_000;
            do {
                clearstatcache();
                if (is_file($base.'.invalid') && ! is_link($base.'.invalid')) {
                    throw ValidationException::withMessages([$field => 'Video could not be processed or exceeds the video limits.']);
                }
                if (is_file($base.'.failed') || is_link($base.'.failed')) {
                    $this->unavailable();
                }
                if (is_file($base.'.result') || is_link($base.'.result')) {
                    return $this->readResult($base.'.result');
                }
                usleep(100_000);
            } while (hrtime(true) < $deadline);

            $this->unavailable();
        } finally {
            // Remove only this job's exact names; unlink never recurses through links.
            foreach (self::SUFFIXES as $suffix) {
                $path = $base.'.'.$suffix;
                if (is_file($path) || is_link($path)) {
                    @unlink($path);
                }
            }
            $lock->release();
        }
    }

    private function ready(string $directory): bool
    {
        $path = $directory.DIRECTORY_SEPARATOR.'worker.ready';
        clearstatcache(true, $path);
        $modified = is_file($path) && ! is_link($path) ? @filemtime($path) : false;

        return $modified !== false && abs(time() - $modified) <= 15;
    }

    private function writeExclusive(string $path, string $contents): void
    {
        $handle = @fopen($path, 'xb');
        if ($handle === false) {
            $this->unavailable();
        }
        try {
            if (@fwrite($handle, $contents) !== strlen($contents) || ! @fflush($handle)) {
                $this->unavailable();
            }
        } finally {
            fclose($handle);
        }
        // Linux named-volume directory inherits the media group via setgid.
        if (PHP_OS_FAMILY !== 'Windows' && ! @chmod($path, 0660)) {
            $this->unavailable();
        }
    }

    private function readResult(string $path): string
    {
        // Verify a regular file and compare its identity with the opened handle.
        // A compromised worker must not trick PHP into opening a linked app file.
        clearstatcache(true, $path);
        $entry = @lstat($path);
        if ($entry === false || ($entry['mode'] & 0170000) !== 0100000 || is_link($path)
            || $entry['size'] <= 0 || $entry['size'] > (int) config('media.video_output_bytes')) {
            $this->unavailable();
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            $this->unavailable();
        }
        try {
            $stat = fstat($handle);
            if ($stat === false || $stat['dev'] !== $entry['dev'] || $stat['ino'] !== $entry['ino']
                || ($stat['mode'] & 0170000) !== 0100000 || $stat['size'] !== $entry['size']) {
                $this->unavailable();
            }
            $contents = stream_get_contents($handle, (int) config('media.video_output_bytes') + 1);
            if (! is_string($contents) || strlen($contents) !== $entry['size']) {
                $this->unavailable();
            }

            return $contents;
        } finally {
            fclose($handle);
        }
    }

    private function unavailable(): never
    {
        throw new HttpResponseException(response()->json([
            'message' => 'Video processing is unavailable or busy. Try again later.',
        ], 503, ['Retry-After' => '5', 'Cache-Control' => 'private, no-store']));
    }
}
