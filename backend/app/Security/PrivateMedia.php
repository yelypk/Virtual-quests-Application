<?php

namespace App\Security;

use App\Models\Task;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class PrivateMedia
{
    private const IMAGES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    private const VIDEOS = ['video/mp4' => 'mp4', 'video/webm' => 'webm'];

    public function inputBytes(UploadedFile $file): int
    {
        $size = filesize($file->getPathname());
        if ($size === false) {
            throw new RuntimeException('Unable to read uploaded file size.');
        }

        return $size;
    }

    /** Called only for a validated file, after authentication and authorization. */
    public function store(UploadedFile $file, string $folder, string $field, int $remaining, ?string $normalizedVideo = null): array
    {
        $avatar = $folder === 'avatars';
        $types = $avatar ? self::IMAGES : self::IMAGES + self::VIDEOS;
        $type = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getPathname());
        $extension = strtolower($file->getClientOriginalExtension());
        if (! isset($types[$type]) || ($extension !== $types[$type] && ! ($type === 'image/jpeg' && $extension === 'jpeg'))) {
            $this->invalid($field, 'Unsupported file format or extension.');
        }

        $image = isset(self::IMAGES[$type]);
        $limit = (int) config('media.'.($avatar ? 'avatar_bytes' : ($image ? 'image_bytes' : 'video_bytes')));
        $size = $this->inputBytes($file);
        if ($size <= 0 || $size > $limit) {
            $this->invalid($field, 'File size exceeds the allowed limit or the file is empty.');
        }
        if ($size > $remaining) {
            $this->invalid($field, 'Media storage quota exceeded.');
        }

        if ($image) {
            $contents = $this->rewriteImage($file, $type, $avatar, $field);
        } else {
            // No raw-video fallback. QuestService prepares the result before its DB transaction.
            $contents = $this->checkedVideo($normalizedVideo);
            $type = 'video/mp4';
            $limit = (int) config('media.video_output_bytes');
        }

        if ($contents === '' || strlen($contents) > min($limit, $remaining)) {
            $this->invalid($field, 'Processed file exceeds the allowed size or storage quota.');
        }

        $path = $folder.'/'.($image ? '' : 'video-v1-').bin2hex(random_bytes(20)).'.'.$types[$type];
        try {
            if (! Storage::disk('local')->put($path, $contents, ['visibility' => 'private'])) {
                throw new RuntimeException('Unable to save media.');
            }
        } catch (\Throwable $error) {
            $this->remove($path, $folder);
            throw $error;
        }

        return ['path' => $path, 'type' => $type, 'bytes' => strlen($contents)];
    }

    private function rewriteImage(UploadedFile $file, string $type, bool $avatar, string $field): string
    {
        $dimensions = @getimagesize($file->getPathname());
        $prefix = $avatar ? 'avatar' : 'image';
        $maxSide = (int) config("media.{$prefix}_dimension");
        $maxPixels = (int) config("media.{$prefix}_pixels");
        if (! $dimensions || $dimensions['mime'] !== $type
            || $dimensions[0] < 1 || $dimensions[1] < 1
            || $dimensions[0] > $maxSide || $dimensions[1] > $maxSide
            || $maxPixels < $dimensions[0] * $dimensions[1]) {
            $this->invalid($field, 'Invalid image or image dimensions exceed the limit.');
        }

        if (! extension_loaded('gd')) {
            throw new RuntimeException('GD with JPEG, PNG and WebP support is required for image uploads.');
        }
        $decoder = match ($type) {
            'image/jpeg' => 'imagecreatefromjpeg',
            'image/png' => 'imagecreatefrompng',
            'image/webp' => 'imagecreatefromwebp',
        };
        $encoder = match ($type) {
            'image/jpeg' => 'imagejpeg',
            'image/png' => 'imagepng',
            'image/webp' => 'imagewebp',
        };
        if (! function_exists($decoder) || ! function_exists($encoder)) {
            throw new RuntimeException('Required GD image format support is unavailable.');
        }

        // Treat decoder warnings as invalid input, rather than accepting partially
        // decoded images. Do not return decoder diagnostics to the caller.
        set_error_handler(static fn () => throw new \ErrorException('Image decoding failed.'));
        try {
            $image = $decoder($file->getPathname());
        } catch (\ErrorException|\ValueError) {
            $this->invalid($field, 'Image cannot be decoded.');
        } finally {
            restore_error_handler();
        }
        if (! $image || imagesx($image) !== $dimensions[0] || imagesy($image) !== $dimensions[1]) {
            $this->invalid($field, 'Image cannot be decoded.');
        }

        // Preserve pixel dimensions and alpha; do not copy original bytes or metadata.
        if ($type !== 'image/jpeg') {
            imagepalettetotruecolor($image);
            imagealphablending($image, false);
            imagesavealpha($image, true);
        }
        ob_start();
        try {
            $ok = match ($type) {
                'image/jpeg' => imagejpeg($image, null, 90),
                'image/png' => imagepng($image, null, 6),
                'image/webp' => imagewebp($image, null, 90),
            };
            $contents = ob_get_contents();
        } finally {
            ob_end_clean();
            unset($image);
        }
        if (! $ok || ! is_string($contents) || $contents === ''
            || (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents) !== $type) {
            throw new RuntimeException('Unable to encode image.');
        }

        return $contents;
    }

    public function isVideo(UploadedFile $file): bool
    {
        return isset(self::VIDEOS[(new \finfo(FILEINFO_MIME_TYPE))->file($file->getPathname())]);
    }

    public function normalizeVideo(UploadedFile $file, string $field): string
    {
        $type = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getPathname());
        $size = $this->inputBytes($file);
        if (! isset(self::VIDEOS[$type]) || strtolower($file->getClientOriginalExtension()) !== self::VIDEOS[$type]
            || $size <= 0 || $size > (int) config('media.video_bytes')) {
            $this->invalid($field, 'Invalid video type or size.');
        }
        $header = file_get_contents($file->getPathname(), false, null, 0, 16);
        if (! is_string($header) || ! $this->videoSignature($header, $type)) {
            $this->invalid($field, 'Invalid video container signature.');
        }

        return $this->checkedVideo(app(VideoSpool::class)->normalize($file, $type, $field));
    }

    private function checkedVideo(?string $contents): string
    {
        if ($contents === null || strlen($contents) > (int) config('media.video_output_bytes')
            || ! $this->videoSignature($contents, 'video/mp4')
            || (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents) !== 'video/mp4') {
            throw new HttpResponseException(response()->json([
                'message' => 'Video processing did not return a valid result.',
            ], 503, ['Retry-After' => '5', 'Cache-Control' => 'private, no-store']));
        }

        return $contents;
    }

    private function videoSignature(string $contents, string $type): bool
    {
        return match ($type) {
            'video/mp4' => strlen($contents) >= 16 && substr($contents, 4, 4) === 'ftyp',
            'video/webm' => str_starts_with($contents, "\x1a\x45\xdf\xa3"),
            default => false,
        };
    }

    // The caller holds the author's database row lock, with a bounded number of quests.
    public function questBudget(User $owner): int
    {
        if ($owner->quests()->count() >= (int) config('media.account_quests')) {
            $this->invalid('tasks', 'Quest creation quota exceeded.');
        }
        $left = (int) config('media.account_quest_bytes');
        $paths = Task::query()->whereHas('quest', fn ($q) => $q->where('owner_id', $owner->getKey()))
            ->whereNotNull('media_path')->select(['id', 'media_path'])->cursor();
        foreach ($paths as $task) {
            $path = $task->media_path;
            if (! $this->safePath($path, 'quest-media')) {
                throw new RuntimeException('Invalid stored media path.');
            }
            // Missing or unreadable files require an operator to repair the storage.
            $left -= Storage::disk('local')->size($path);
            if ($left <= 0) {
                return 0;
            }
        }

        return $left;
    }

    public function response(?string $path, string $folder, ?string $expectedType = null): BinaryFileResponse
    {
        abort_unless($path && $this->safePath($path, $folder), 404);
        $file = Storage::disk('local')->path($path);
        abort_unless(is_file($file) && ! is_link($file), 404);
        $types = $folder === 'avatars' ? self::IMAGES : self::IMAGES + self::VIDEOS;
        $type = (new \finfo(FILEINFO_MIME_TYPE))->file($file);
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        // Old videos were not normalized. Quarantine them without deleting data.
        if (isset(self::VIDEOS[$type]) || isset(self::VIDEOS[$expectedType])) {
            abort_unless($type === 'video/mp4'
                && self::isNormalizedVideoPath($path)
                && filesize($file) <= (int) config('media.video_output_bytes'), 404);
        }
        abort_unless(isset($types[$type])
            && ($types[$type] === $extension || ($type === 'image/jpeg' && $extension === 'jpeg'))
            && ($expectedType === null || $expectedType === $type), 404);

        return response()->file($file, [
            'Content-Type' => $type,
            'Content-Disposition' => 'inline; filename="media.'.$types[$type].'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ]);
    }

    public static function isNormalizedVideoPath(?string $path): bool
    {
        return $path !== null && preg_match('~\Aquest-media/video-v1-[a-f0-9]{40}\.mp4\z~D', $path) === 1;
    }

    public function remove(string $path, string $folder): void
    {
        if ($this->safePath($path, $folder)) {
            try {
                if (! Storage::disk('local')->delete($path)) {
                    report(new RuntimeException('Media removal failed.'));
                }
            } catch (\Throwable $error) {
                report($error);
            }
        }
    }

    private function safePath(string $path, string $folder): bool
    {
        return in_array($folder, ['avatars', 'quest-media'], true)
            && preg_match('~\A'.preg_quote($folder, '~').'/[A-Za-z0-9_-]{1,100}\.(?:jpg|jpeg|png|webp|mp4|webm)\z~D', $path) === 1;
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
