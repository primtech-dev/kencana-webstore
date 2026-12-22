<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

class MidtransService
{
    public function snapUrl(): string
    {
        return config('services.midtrans.is_production')
            ? 'https://app.midtrans.com/snap/v1/transactions'
            : 'https://app.sandbox.midtrans.com/snap/v1/transactions';
    }

    public function snapJsUrl(): string
    {
        return config('services.midtrans.is_production')
            ? 'https://app.midtrans.com/snap/snap.js'
            : 'https://app.sandbox.midtrans.com/snap/snap.js';
    }

    public function statusUrl(string $orderId): string
    {
        $base = config('services.midtrans.is_production')
            ? 'https://api.midtrans.com'
            : 'https://api.sandbox.midtrans.com';

        return $base . '/v2/' . rawurlencode($orderId) . '/status';
    }

    /**
     * GET Status API (challenge response). Mengembalikan null bila transaksi belum ada di Midtrans
     * (Snap: pelanggan belum memilih metode bayar -> HTTP 404 atau body status_code "404").
     * Melempar exception bila Midtrans tidak dapat dihubungi / menolak kredensial.
     */
    public function fetchStatus(string $orderId): ?array
    {
        $response = Http::withBasicAuth(config('services.midtrans.server_key'), '')
            ->acceptJson()
            ->timeout(10)
            ->get($this->statusUrl($orderId));

        $body = $response->json();
        $code = is_array($body) ? (string) ($body['status_code'] ?? '') : '';

        if ($response->status() === 404 || $code === '404') {
            return null;
        }

        if (!$response->successful() || !is_array($body) || in_array($code, ['401', '403', '500'], true)) {
            throw new \RuntimeException('Midtrans status error: HTTP ' . $response->status() . ' ' . $response->body());
        }

        return $body;
    }

    /**
     * Transaksi sukses menurut dokumentasi Midtrans: status_code 200, fraud_status accept,
     * transaction_status settlement/capture.
     */
    public function isPaidStatus(array $data): bool
    {
        return (string) ($data['status_code'] ?? '') === '200'
            && in_array($data['transaction_status'] ?? '', ['capture', 'settlement'], true)
            && (($data['fraud_status'] ?? null) === null || $data['fraud_status'] === 'accept');
    }

    /** Margin sebelum kedaluwarsa: token yang hampir habis tidak dipakai ulang. */
    private const TOKEN_REUSE_MARGIN_HOURS = 1;

    /** Lama berlaku token Snap, link pembayaran, dan transaksi (default Midtrans: 24 jam). */
    public function expiryHours(): int
    {
        return max(1, (int) config('services.midtrans.expiry_hours', 24));
    }

    /**
     * Buat Snap token untuk order. Token dipakai ulang selama belum kedaluwarsa
     * dan total order tidak berubah; selain itu dibuat token baru.
     */
    public function createSnapToken(Order $order): string
    {
        $meta = $this->metaOf($order);
        if ($this->tokenStillValid($meta, $order)) {
            return $meta['snap_token'];
        }

        $order->loadMissing(['items', 'customer']);

        $items = $order->items->map(fn($i) => [
            'id' => (string) ($i->sku ?: $i->product_id),
            'price' => (int) $i->unit_price,
            'quantity' => (int) $i->line_quantity,
            'name' => mb_substr($i->product_name, 0, 50),
        ])->values()->all();

        if ((int) $order->shipping_cost > 0) {
            $items[] = ['id' => 'SHIPPING', 'price' => (int) $order->shipping_cost, 'quantity' => 1, 'name' => 'Ongkos Kirim'];
        }

        $customer = $order->customer;

        $payload = [
            'transaction_details' => [
                'order_id' => $order->order_no,
                'gross_amount' => (int) $order->total_amount,
            ],
            'item_details' => $items,
            'customer_details' => [
                'first_name' => $customer->full_name ?? 'Pelanggan',
                'email' => $customer->email ?? null,
                'phone' => $customer->phone ?? null,
            ],
            'callbacks' => ['finish' => route('history.transactions.show', $order->order_no)],
            // start_time eksplisit: masa berlaku dihitung dari pembuatan token, bukan dari saat
            // pelanggan memilih metode bayar (lihat dokumentasi Snap "Custom Expiry").
            'expiry' => [
                'start_time' => now()->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s O'),
                'unit' => 'hour',
                'duration' => $this->expiryHours(),
            ],
            'page_expiry' => ['duration' => $this->expiryHours(), 'unit' => 'hour'],
        ];

        $response = Http::withBasicAuth(config('services.midtrans.server_key'), '')
            ->acceptJson()
            ->post($this->snapUrl(), $payload);

        if (!$response->successful() || empty($response->json('token'))) {
            throw new \RuntimeException('Midtrans Snap error: ' . $response->body());
        }

        $meta['snap_token'] = $response->json('token');
        $meta['snap_redirect_url'] = $response->json('redirect_url');
        $meta['snap_token_at'] = now()->toIso8601String();
        $meta['snap_expires_at'] = now()->addHours($this->expiryHours())->toIso8601String();
        $meta['snap_token_amount'] = (int) $order->total_amount;
        $order->meta = $meta;
        $order->save();

        return $meta['snap_token'];
    }

    private function tokenStillValid(array $meta, Order $order): bool
    {
        if (empty($meta['snap_token']) || empty($meta['snap_token_at'])) {
            return false;
        }

        if (($meta['snap_token_amount'] ?? null) !== (int) $order->total_amount) {
            return false;
        }

        // Token lama (sebelum ada snap_expires_at) berlaku 24 jam sejak dibuat.
        $expiresAt = !empty($meta['snap_expires_at'])
            ? Carbon::parse($meta['snap_expires_at'])
            : Carbon::parse($meta['snap_token_at'])->addHours(24);

        return $expiresAt->subHours(self::TOKEN_REUSE_MARGIN_HOURS)->isFuture();
    }

    /** Meta order lama tersimpan sebagai string JSON (double-encoded); normalkan ke array. */
    public function metaOf(Order $order): array
    {
        $meta = $order->meta;
        if (is_string($meta)) {
            $meta = json_decode($meta, true);
        }

        return is_array($meta) ? $meta : [];
    }

    /**
     * Verifikasi signature_key notifikasi: SHA512(order_id + status_code + gross_amount + secret).
     * Akun Midtrans yang memakai "Signature Secret Key" menandatangani dengan key itu;
     * akun lain memakai Server Key. Keduanya rahasia, jadi keduanya diterima.
     */
    public function validSignature(array $data): bool
    {
        $received = (string) ($data['signature_key'] ?? '');
        $payload = ($data['order_id'] ?? '') . ($data['status_code'] ?? '') . ($data['gross_amount'] ?? '');

        $secrets = array_filter([
            config('services.midtrans.signature_key'),
            config('services.midtrans.server_key'),
        ]);

        foreach ($secrets as $secret) {
            if (hash_equals(hash('sha512', $payload . $secret), $received)) {
                return true;
            }
        }

        return false;
    }
}
