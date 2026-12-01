<?php

namespace App\Services;

use App\Models\Order;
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

    /**
     * Buat Snap token untuk order. Token dipakai ulang selama order belum dibayar.
     */
    public function createSnapToken(Order $order): string
    {
        $meta = $this->metaOf($order);
        if (!empty($meta['snap_token'])) {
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
        ];

        $response = Http::withBasicAuth(config('services.midtrans.server_key'), '')
            ->acceptJson()
            ->post($this->snapUrl(), $payload);

        if (!$response->successful() || empty($response->json('token'))) {
            throw new \RuntimeException('Midtrans Snap error: ' . $response->body());
        }

        $meta['snap_token'] = $response->json('token');
        $order->meta = $meta;
        $order->save();

        return $meta['snap_token'];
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

    public function validSignature(array $data): bool
    {
        $expected = hash('sha512',
            ($data['order_id'] ?? '') .
            ($data['status_code'] ?? '') .
            ($data['gross_amount'] ?? '') .
            config('services.midtrans.server_key')
        );

        return hash_equals($expected, $data['signature_key'] ?? '');
    }
}
