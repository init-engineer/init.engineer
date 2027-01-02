<?php

namespace App\Domains\Social\Services\Image;

use GdImage;
use Illuminate\Support\Facades\Storage;

final class Banner
{
    public static function load(array $picture): ?GdImage
    {
        // Public disk keys are relative to the disk. Older local paths are relative to public/.
        foreach (['storage', 'local'] as $source) {
            $path = $picture[$source] ?? null;
            if (!is_string($path) || !preg_match('~^(?:[\w-]+/)+[\w.-]+$~D', $path)) {
                continue;
            }
            try {
                if ($source === 'local' && str_starts_with($path, 'storage/')) {
                    $path = substr($path, 8);
                    $source = 'storage';
                }
                $bytes = $source === 'storage'
                    ? Storage::disk('public')->get($path)
                    : @file_get_contents(public_path($path));
                if (is_string($bytes) && ($image = self::decode($bytes))) {
                    return $image;
                }
            } catch (\Throwable) {
                // An optional ad must not interrupt publication.
            }
        }

        return null;
    }

    public static function decode(string $bytes): ?GdImage
    {
        $info = @getimagesizefromstring($bytes);
        if (!$info || $info[0] !== 960 || $info[1] !== 240
            || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) {
            return null;
        }

        return @imagecreatefromstring($bytes) ?: null;
    }
}
