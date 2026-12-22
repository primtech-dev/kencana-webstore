<?php

namespace App\Services;

use RuntimeException;

/** Stok tidak cukup saat reservasi checkout. Pesan aman ditampilkan ke pelanggan. */
class StockUnavailableException extends RuntimeException
{
    public function __construct(public readonly string $productName, public readonly float $available, public readonly float $requested)
    {
        parent::__construct(sprintf(
            'Stok "%s" tidak cukup: tersedia %s, diminta %s.',
            $productName,
            rtrim(rtrim(number_format($available, 2, '.', ''), '0'), '.') ?: '0',
            rtrim(rtrim(number_format($requested, 2, '.', ''), '0'), '.') ?: '0'
        ));
    }
}
