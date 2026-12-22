<?php

namespace App\Services;

use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class ImageOptimizer
{
    private const SUPPORTED = ['image/jpeg', 'image/png', 'image/webp'];

    public function store(UploadedFile $file, string $directory, string $disk = 'public', ?int $maxWidth = null): string
    {
        if (!$this->canProcess($file->getMimeType())) {
            return $file->store($directory, $disk);
        }

        try {
            $result = $this->encode($file->getRealPath(), $file->getMimeType(), $maxWidth ?? $this->maxWidthFor($directory));
            if ($result === null || strlen($result['data']) >= $file->getSize()) {
                return $file->store($directory, $disk);
            }

            $path = trim($directory, '/') . '/' . Str::random(40) . '.' . $result['extension'];
            Storage::disk($disk)->put($path, $result['data']);

            return $path;
        } catch (Throwable $e) {
            Log::warning('Image optimization failed, storing original', ['file' => $file->getClientOriginalName(), 'error' => $e->getMessage()]);
            return $file->store($directory, $disk);
        }
    }

    public function optimizeExisting(string $path, string $disk = 'public', ?int $maxWidth = null): ?array
    {
        $storage = Storage::disk($disk);
        if (!$storage->exists($path)) {
            return null;
        }

        $absolute = $storage->path($path);
        $mime = mime_content_type($absolute) ?: '';
        if (!$this->canProcess($mime)) {
            return null;
        }

        $before = filesize($absolute);
        $result = $this->encode($absolute, $mime, $maxWidth ?? $this->maxWidthFor(dirname($path)), keepFormat: true);
        if ($result === null || strlen($result['data']) >= $before) {
            return null;
        }

        $storage->put($path, $result['data']);

        return ['before' => $before, 'after' => strlen($result['data'])];
    }

    public function maxWidthFor(string $directory): int
    {
        $widths = config('images.max_width', []);

        return (int) ($widths[trim($directory, '/')] ?? $widths['default'] ?? 1920);
    }

    private function canProcess(?string $mime): bool
    {
        return config('images.enabled', true)
            && extension_loaded('gd')
            && in_array($mime, self::SUPPORTED, true)
            && ($mime !== 'image/webp' || function_exists('imagecreatefromwebp'));
    }

    private function encode(string $source, string $mime, int $maxWidth, bool $keepFormat = false): ?array
    {
        $info = @getimagesize($source);
        if (!$info || $info[0] * $info[1] > config('images.max_pixels', 40_000_000)) {
            return null;
        }

        $image = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($source),
            'image/png' => @imagecreatefrompng($source),
            'image/webp' => @imagecreatefromwebp($source),
            default => false,
        };
        if (!$image instanceof GdImage) {
            return null;
        }

        if ($mime === 'image/jpeg') {
            $image = $this->applyExifOrientation($image, $source);
        }

        $image = $this->resize($image, $maxWidth);
        $hasAlpha = $mime !== 'image/jpeg' && $this->hasTransparency($image);
        $quality = max(40, min(95, (int) config('images.quality', 80)));
        $webp = config('images.prefer_webp', true) && function_exists('imagewebp');

        $format = match (true) {
            $keepFormat => $mime,
            $webp => 'image/webp',
            $hasAlpha => 'image/png',
            default => 'image/jpeg',
        };

        ob_start();
        match ($format) {
            'image/webp' => imagewebp($image, null, $quality),
            'image/png' => imagepng($image, null, 9),
            default => (function () use ($image, $quality) {
                imageinterlace($image, true);
                imagejpeg($image, null, $quality);
            })(),
        };
        $data = ob_get_clean();
        imagedestroy($image);

        if (!$data) {
            return null;
        }

        return [
            'data' => $data,
            'extension' => match ($format) {
                'image/webp' => 'webp',
                'image/png' => 'png',
                default => 'jpg',
            },
        ];
    }

    private function resize(GdImage $image, int $maxWidth): GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        if ($width <= $maxWidth) {
            return $image;
        }

        $newHeight = (int) round($height * $maxWidth / $width);
        $resized = imagecreatetruecolor($maxWidth, $newHeight);
        imagealphablending($resized, false);
        imagesavealpha($resized, true);
        imagefill($resized, 0, 0, imagecolorallocatealpha($resized, 0, 0, 0, 127));
        imagecopyresampled($resized, $image, 0, 0, 0, 0, $maxWidth, $newHeight, $width, $height);
        imagedestroy($image);

        return $resized;
    }

    private function hasTransparency(GdImage $image): bool
    {
        if (!imageistruecolor($image)) {
            return imagecolortransparent($image) !== -1;
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $step = max(1, (int) floor(min($width, $height) / 50));
        for ($x = 0; $x < $width; $x += $step) {
            for ($y = 0; $y < $height; $y += $step) {
                if (((imagecolorat($image, $x, $y) >> 24) & 0x7F) > 0) {
                    return true;
                }
            }
        }

        return false;
    }

    private function applyExifOrientation(GdImage $image, string $source): GdImage
    {
        if (!function_exists('exif_read_data')) {
            return $image;
        }

        $orientation = (int) (@exif_read_data($source)['Orientation'] ?? 1);
        $rotated = match ($orientation) {
            3 => imagerotate($image, 180, 0),
            6 => imagerotate($image, -90, 0),
            8 => imagerotate($image, 90, 0),
            default => null,
        };

        if ($rotated instanceof GdImage) {
            imagedestroy($image);
            return $rotated;
        }

        return $image;
    }
}
