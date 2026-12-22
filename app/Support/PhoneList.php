<?php

namespace App\Support;

/** Daftar nomor WhatsApp dalam satu kolom teks (dipisah koma / titik koma / baris baru); nomor hanya berisi angka. */
class PhoneList
{
    /** @return list<string> nomor valid (08xxx / 628xxx), dedup */
    public static function valid(?string $raw): array
    {
        $out = [];
        foreach (preg_split('/[,;\n]+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY) as $part) {
            $digits = preg_replace('/\D+/', '', $part);
            if (preg_match('/^(?:0|62)8\d{7,12}$/', $digits) && ! in_array($digits, $out, true)) {
                $out[] = $digits;
            }
        }

        return $out;
    }
}
