<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * The kind of file an asset holds, taken from its type on upload.
 */
enum AssetType: string implements HasLabel
{
    case Image = 'image';
    case Video = 'video';
    case Audio = 'audio';
    case Document = 'document';
    case Design = 'design';
    case Other = 'other';

    public function getLabel(): string
    {
        return $this === self::Design ? 'Design file' : $this->name;
    }

    public static function fromFile(?string $mimeType, string $fileName): self
    {
        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

        return match (true) {
            in_array($extension, ['psd', 'ai', 'indd', 'fig', 'sketch', 'xd', 'eps'], true) => self::Design,
            str_starts_with((string) $mimeType, 'image/') => self::Image,
            str_starts_with((string) $mimeType, 'video/') => self::Video,
            str_starts_with((string) $mimeType, 'audio/') => self::Audio,
            in_array($extension, ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv'], true) => self::Document,
            default => self::Other,
        };
    }
}
