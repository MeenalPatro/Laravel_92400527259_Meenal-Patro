<?php

namespace App\Jobs;

use App\Models\ImageUpload;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class ProcessImageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 120;

    /**
     * Create a new job instance.
     */
    public function __construct(public ImageUpload $imageUpload)
    {
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $this->imageUpload->update([
            'status' => 'processing',
            'error_message' => null,
        ]);

        $disk = Storage::disk('public');
        if (!$disk->exists($this->imageUpload->original_path)) {
            throw new RuntimeException('Original image file could not be found in storage.');
        }

        $sourcePath = $disk->path($this->imageUpload->original_path);
        $rawContents = file_get_contents($sourcePath);
        if ($rawContents === false) {
            throw new RuntimeException('Unable to read original image file.');
        }

        $sourceImage = @imagecreatefromstring($rawContents);
        if ($sourceImage === false) {
            throw new RuntimeException('Unsupported or corrupted image format.');
        }

        $sourceImage = $this->applyExifOrientation($sourceImage, $sourcePath);
        $sourceWidth = imagesx($sourceImage);
        $sourceHeight = imagesy($sourceImage);

        $format = $this->resolveOutputFormat($this->imageUpload->mime_type);
        $baseName = Str::uuid()->toString();

        $processedRelativePath = "uploads/processed/{$baseName}.{$format['ext']}";
        $thumbnailRelativePath = "uploads/thumbnails/{$baseName}.{$format['ext']}";

        $disk->makeDirectory('uploads/processed');
        $disk->makeDirectory('uploads/thumbnails');

        $processedImage = $this->resizeToMaxBounds($sourceImage, $sourceWidth, $sourceHeight, 1600, 1600);
        $this->saveImage($processedImage, $disk->path($processedRelativePath), $format['type'], 82);
        imagedestroy($processedImage);

        $thumbnailImage = $this->resizeCover($sourceImage, $sourceWidth, $sourceHeight, 480, 360);
        $this->saveImage($thumbnailImage, $disk->path($thumbnailRelativePath), $format['type'], 80);
        imagedestroy($thumbnailImage);
        imagedestroy($sourceImage);

        $processedSize = $disk->size($processedRelativePath);

        $this->imageUpload->update([
            'processed_path' => $processedRelativePath,
            'thumbnail_path' => $thumbnailRelativePath,
            'processed_size' => $processedSize,
            'width' => $sourceWidth,
            'height' => $sourceHeight,
            'status' => 'completed',
            'processed_at' => now(),
        ]);
    }

    /**
     * Handle a job failure.
     */
    public function failed(Throwable $exception): void
    {
        $this->imageUpload->update([
            'status' => 'failed',
            'error_message' => Str::limit($exception->getMessage(), 500),
        ]);
    }

    /**
     * Rotate JPEG images according to EXIF orientation when available.
     */
    private function applyExifOrientation(\GdImage $image, string $path): \GdImage
    {
        if (!function_exists('exif_read_data')) {
            return $image;
        }

        $exif = @exif_read_data($path);
        $orientation = $exif['Orientation'] ?? null;
        if (!is_int($orientation)) {
            return $image;
        }

        return match ($orientation) {
            3 => imagerotate($image, 180, 0) ?: $image,
            6 => imagerotate($image, -90, 0) ?: $image,
            8 => imagerotate($image, 90, 0) ?: $image,
            default => $image,
        };
    }

    /**
     * Determine output extension and GD image type while preserving transparency formats.
     *
     * @return array{type: string, ext: string}
     */
    private function resolveOutputFormat(?string $mimeType): array
    {
        return match ($mimeType) {
            'image/png' => ['type' => 'png', 'ext' => 'png'],
            'image/webp' => ['type' => 'webp', 'ext' => 'webp'],
            default => ['type' => 'jpeg', 'ext' => 'jpg'],
        };
    }

    /**
     * Proportionally scale down an image to fit within max width/height.
     */
    private function resizeToMaxBounds(
        \GdImage $source,
        int $srcW,
        int $srcH,
        int $maxW,
        int $maxH
    ): \GdImage {
        $ratio = min($maxW / max($srcW, 1), $maxH / max($srcH, 1), 1.0);
        $targetW = max(1, (int) round($srcW * $ratio));
        $targetH = max(1, (int) round($srcH * $ratio));

        $canvas = $this->createTransparentCanvas($targetW, $targetH);
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $targetW, $targetH, $srcW, $srcH);

        return $canvas;
    }

    /**
     * Center-crop and resize an image to exact thumbnail dimensions.
     */
    private function resizeCover(\GdImage $source, int $srcW, int $srcH, int $targetW, int $targetH): \GdImage
    {
        $srcRatio = $srcW / max($srcH, 1);
        $targetRatio = $targetW / max($targetH, 1);

        if ($srcRatio > $targetRatio) {
            $cropH = $srcH;
            $cropW = (int) round($srcH * $targetRatio);
            $srcX = (int) floor(($srcW - $cropW) / 2);
            $srcY = 0;
        } else {
            $cropW = $srcW;
            $cropH = (int) round($srcW / $targetRatio);
            $srcX = 0;
            $srcY = (int) floor(($srcH - $cropH) / 2);
        }

        $canvas = $this->createTransparentCanvas($targetW, $targetH);
        imagecopyresampled($canvas, $source, 0, 0, $srcX, $srcY, $targetW, $targetH, $cropW, $cropH);

        return $canvas;
    }

    /**
     * Create a truecolor canvas preserving alpha channel for PNG/WebP outputs.
     */
    private function createTransparentCanvas(int $width, int $height): \GdImage
    {
        $canvas = imagecreatetruecolor($width, $height);
        if ($canvas === false) {
            throw new RuntimeException('Failed to allocate GD image canvas.');
        }

        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        imagefilledrectangle($canvas, 0, 0, $width, $height, $transparent);
        imagealphablending($canvas, true);

        return $canvas;
    }

    /**
     * Save GD image resource to disk in the target format.
     */
    private function saveImage(\GdImage $image, string $targetPath, string $type, int $quality): void
    {
        $saved = match ($type) {
            'png' => imagepng($image, $targetPath, 6),
            'webp' => function_exists('imagewebp') ? imagewebp($image, $targetPath, $quality) : imagejpeg($image, $targetPath, $quality),
            default => imagejpeg($image, $targetPath, $quality),
        };

        if (!$saved) {
            throw new RuntimeException("Failed to write processed image to {$targetPath}.");
        }
    }
}
