<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class ImageUpload extends Model
{
    use HasFactory;

    protected $fillable = [
        'original_name',
        'original_path',
        'processed_path',
        'thumbnail_path',
        'mime_type',
        'original_size',
        'processed_size',
        'width',
        'height',
        'status',
        'error_message',
        'processed_at',
    ];

    protected $casts = [
        'original_size' => 'integer',
        'processed_size' => 'integer',
        'width' => 'integer',
        'height' => 'integer',
        'processed_at' => 'datetime',
    ];

    public function getOriginalUrlAttribute(): ?string
    {
        return $this->original_path
            ? Storage::disk('public')->url($this->original_path)
            : null;
    }

    public function getProcessedUrlAttribute(): ?string
    {
        return $this->processed_path
            ? Storage::disk('public')->url($this->processed_path)
            : null;
    }

    public function getThumbnailUrlAttribute(): ?string
    {
        return $this->thumbnail_path
            ? Storage::disk('public')->url($this->thumbnail_path)
            : null;
    }

    public function getFormattedOriginalSizeAttribute(): string
    {
        return self::formatBytes($this->original_size);
    }

    public function getFormattedProcessedSizeAttribute(): ?string
    {
        return $this->processed_size !== null
            ? self::formatBytes($this->processed_size)
            : null;
    }

    /**
     * Format byte count into human-readable units.
     */
    public static function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }

        $units = ['KB', 'MB', 'GB'];
        $value = $bytes / 1024;
        foreach ($units as $index => $unit) {
            if ($value < 1024 || $index === count($units) - 1) {
                return number_format($value, 1) . ' ' . $unit;
            }
            $value /= 1024;
        }

        return $bytes . ' B';
    }
}
