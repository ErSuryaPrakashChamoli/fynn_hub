<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * A file FFmpeg makes from a clean video. The three platform versions fit
 * the whole picture into the frame and fill the rest with black: nothing
 * is cropped, because only a person can tell what may be cut.
 */
enum RenditionKind: string implements HasLabel
{
    case Thumbnail = 'thumbnail';
    case Preview = 'preview';
    case Vertical = 'vertical';
    case Square = 'square';
    case Landscape = 'landscape';

    public function getLabel(): string
    {
        return match ($this) {
            self::Thumbnail => 'Thumbnail',
            self::Preview => 'Preview',
            self::Vertical => 'Vertical 9:16',
            self::Square => 'Square 1:1',
            self::Landscape => 'Landscape 16:9',
        };
    }

    /**
     * The frame of a platform version, as [width, height], or null for the
     * thumbnail and preview, which keep the video's own shape.
     *
     * @return array{0: int, 1: int}|null
     */
    public function frame(): ?array
    {
        return match ($this) {
            self::Vertical => [1080, 1920],
            self::Square => [1080, 1080],
            self::Landscape => [1920, 1080],
            default => null,
        };
    }

    public function isPlatformVersion(): bool
    {
        return $this->frame() !== null;
    }

    public function extension(): string
    {
        return $this === self::Thumbnail ? 'jpg' : 'mp4';
    }

    public function mimeType(): string
    {
        return $this === self::Thumbnail ? 'image/jpeg' : 'video/mp4';
    }

    /**
     * The name a downloaded file gets, after the asset's own file name.
     */
    public function fileName(string $originalName): string
    {
        $base = pathinfo($originalName, PATHINFO_FILENAME) ?: 'video';
        $suffix = match ($this) {
            self::Vertical => '9x16',
            self::Square => '1x1',
            self::Landscape => '16x9',
            default => $this->value,
        };

        return "{$base}-{$suffix}.{$this->extension()}";
    }
}
