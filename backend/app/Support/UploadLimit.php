<?php

namespace App\Support;

/** Wie groß hochgeladene Dateien sein dürfen. */
class UploadLimit
{
    /** Größte Datei, die PHP annimmt (Minimum aus upload_max_filesize und post_max_size), in Byte; 0: unbegrenzt. */
    public static function php(): int
    {
        $limits = array_filter([
            self::bytes((string) ini_get('upload_max_filesize')),
            self::bytes((string) ini_get('post_max_size')),
        ]);

        return $limits === [] ? 0 : min($limits);
    }

    private static function bytes(string $value): int
    {
        $value = trim($value);
        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }
}
