<?php

namespace App\Support;

/**
 * Helper tampilan untuk riwayat transaksi: label/warna status, label metode bayar, URL gambar produk.
 * Kelas Tailwind ditulis lengkap (bukan dirakit) agar terdeteksi saat build.
 */
class OrderPresenter
{
    private const STATUSES = [
        'pending' => [
            'label' => 'Menunggu Pembayaran',
            'short' => 'Menunggu Bayar',
            'icon' => 'fas fa-hourglass-half',
            'badge' => 'bg-amber-50 text-amber-700 ring-amber-200',
            'banner' => 'bg-amber-50 text-amber-800 border-amber-200',
        ],
        'paid' => [
            'label' => 'Pembayaran Diterima',
            'short' => 'Dibayar',
            'icon' => 'fas fa-check-circle',
            'badge' => 'bg-emerald-50 text-emerald-700 ring-emerald-200',
            'banner' => 'bg-emerald-50 text-emerald-800 border-emerald-200',
        ],
        'processing' => [
            'label' => 'Pesanan Diproses',
            'short' => 'Diproses',
            'icon' => 'fas fa-box-open',
            'badge' => 'bg-blue-50 text-blue-700 ring-blue-200',
            'banner' => 'bg-blue-50 text-blue-800 border-blue-200',
        ],
        'shipped' => [
            'label' => 'Sedang Dikirim',
            'short' => 'Dikirim',
            'icon' => 'fas fa-truck-moving',
            'badge' => 'bg-indigo-50 text-indigo-700 ring-indigo-200',
            'banner' => 'bg-indigo-50 text-indigo-800 border-indigo-200',
        ],
        'complete' => [
            'label' => 'Pesanan Selesai',
            'short' => 'Selesai',
            'icon' => 'fas fa-medal',
            'badge' => 'bg-green-50 text-green-700 ring-green-200',
            'banner' => 'bg-green-50 text-green-800 border-green-200',
        ],
        'cancelled' => [
            'label' => 'Dibatalkan',
            'short' => 'Dibatalkan',
            'icon' => 'fas fa-times-circle',
            'badge' => 'bg-gray-100 text-gray-600 ring-gray-200',
            'banner' => 'bg-gray-100 text-gray-700 border-gray-200',
        ],
        'return' => [
            'label' => 'Dikembalikan',
            'short' => 'Dikembalikan',
            'icon' => 'fas fa-undo',
            'badge' => 'bg-yellow-50 text-yellow-700 ring-yellow-200',
            'banner' => 'bg-yellow-50 text-yellow-800 border-yellow-200',
        ],
    ];

    private const PAYMENT_TYPES = [
        'bank_transfer' => 'Transfer Bank / Virtual Account',
        'echannel' => 'Mandiri Bill',
        'qris' => 'QRIS',
        'gopay' => 'GoPay',
        'shopeepay' => 'ShopeePay',
        'credit_card' => 'Kartu Kredit / Debit',
        'cstore' => 'Minimarket',
        'akulaku' => 'Akulaku',
        'kredivo' => 'Kredivo',
    ];

    public static function status(?string $key): array
    {
        return self::STATUSES[strtolower((string) $key)] ?? [
            'label' => ucfirst((string) $key) ?: 'Status Tidak Dikenal',
            'short' => ucfirst((string) $key) ?: 'Tidak Dikenal',
            'icon' => 'fas fa-info-circle',
            'badge' => 'bg-gray-100 text-gray-600 ring-gray-200',
            'banner' => 'bg-gray-100 text-gray-700 border-gray-200',
        ];
    }

    public static function paymentType(?string $type): ?string
    {
        if (!$type) {
            return null;
        }

        return self::PAYMENT_TYPES[$type] ?? ucwords(str_replace('_', ' ', $type));
    }

    /** URL gambar utama produk dari sebuah order item; placeholder jika tidak ada. */
    public static function itemImage($item, string $placeholder = 'https://placehold.co/160x160/f3f4f6/9ca3af?text=Produk'): string
    {
        $path = optional(optional($item->product)->images?->firstWhere('is_main', true))->url;

        if (!$path) {
            return $placeholder;
        }

        if (str_starts_with($path, 'http')) {
            return $path;
        }

        return rtrim((string) env('APP_URL_BE'), '/') . '/' . ltrim($path, '/');
    }
}
