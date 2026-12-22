<?php

namespace App\Services;

use App\Models\Order;
use App\Support\PhoneList;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Beri tahu admin cabang lewat WhatsApp bahwa ada pesanan yang perlu ditindaklanjuti.
 *
 *  - 'paid'    : pesanan lunas (Midtrans) -> siap diproses & dikirim
 *  - 'confirm' : pesanan metode non-gateway (transfer manual / COD) -> perlu dikonfirmasi
 *
 * Nomor penerima: branches.order_notify_phones; kosong -> WA_ADMIN_FALLBACK.
 * Tiap nomor dicatat di orders.meta.notifications.branch_{kind}.sent sehingga notifikasi Midtrans ganda
 * atau pemanggilan ulang tidak mengirim pesan dua kali. Kegagalan hanya dicatat di log (tidak melempar),
 * karena dipanggil dari alur checkout/webhook yang tidak boleh ikut gagal.
 */
class BranchOrderNotifier
{
    public function notify(int $orderId, string $kind): void
    {
        try {
            $this->send($orderId, $kind);
        } catch (\Throwable $e) {
            Log::error("Branch order notification failed (order #{$orderId}, {$kind}): " . $e->getMessage());
        }
    }

    private function send(int $orderId, string $kind): void
    {
        $order = Order::with(['items', 'customer', 'branch', 'paymentMethod'])->find($orderId);
        if (! $order || $order->status === 'cancelled') {
            return;
        }
        if ($kind === 'paid' && $order->payment_status !== 'paid') {
            return;
        }

        $apiUrl = config('services.whatsapp.api_url');
        $apiKey = config('services.whatsapp.api_key');
        if (! $apiUrl || ! $apiKey) {
            Log::warning("Branch WA skipped for {$order->order_no}: WA_API_URL / WA_API_KEY kosong.");

            return;
        }

        $phones = PhoneList::valid($order->branch?->order_notify_phones) ?: PhoneList::valid(config('services.whatsapp.admin_fallback'));
        if (! $phones) {
            Log::warning("Branch WA skipped for {$order->order_no}: cabang belum punya nomor notifikasi dan WA_ADMIN_FALLBACK kosong.");

            return;
        }

        $already = ((($order->meta ?? [])['notifications'] ?? [])["branch_{$kind}"]['sent'] ?? []);
        $message = null;

        foreach (array_diff($phones, $already) as $phone) {
            $message ??= $this->message($order, $kind);

            $response = Http::withHeaders(['Authorization' => $apiKey])->timeout(15)->post($apiUrl, [
                'recipient_type' => 'individual',
                'to' => $phone,
                'type' => 'text',
                'text' => ['body' => $message],
            ]);

            if (! $response->successful()) {
                Log::warning("Branch WA rejected for {$order->order_no} to {$phone}: HTTP {$response->status()}");
                continue;
            }

            $this->markSent($order->id, $kind, $phone);
        }
    }

    private function markSent(int $orderId, string $kind, string $phone): void
    {
        // Baca ulang dengan kunci baris agar tidak menimpa perubahan meta dari webhook lain.
        DB::transaction(function () use ($orderId, $kind, $phone) {
            $order = Order::whereKey($orderId)->lockForUpdate()->first();
            $meta = $order->meta ?? [];
            $meta['notifications']["branch_{$kind}"]['sent'][] = $phone;
            $order->meta = $meta;
            $order->save();
        });
    }

    private function message(Order $order, string $kind): string
    {
        $rp = fn ($n) => 'Rp ' . number_format((float) $n, 0, ',', '.');
        $title = $kind === 'paid' ? 'PESANAN BARU - SUDAH LUNAS' : 'PESANAN BARU - PERLU KONFIRMASI';

        $msg = "*{$title}*\n";
        $msg .= "No: *{$order->order_no}*\n";
        $msg .= 'Cabang: ' . ($order->branch->name ?? '-') . "\n";
        $msg .= 'Pelanggan: ' . ($order->customer->full_name ?? '-') . ' (' . ($order->customer->phone ?? '-') . ")\n";
        $msg .= 'Pengiriman: ' . ($order->delivery_method === 'pickup' ? 'Ambil di toko' : 'Kirim ke alamat') . "\n\n";

        foreach ($order->items as $item) {
            $msg .= "- {$item->product_name} x{$item->line_quantity}\n";
        }

        $customerNote = trim((string) (($order->meta ?? [])['customer_note'] ?? ''));
        if ($customerNote !== '') {
            $msg .= "\n*Pesan pelanggan:*\n" . $customerNote . "\n";
        }

        $msg .= "\n*Total: " . $rp($order->total_amount) . "*\n";
        $msg .= 'Pembayaran: ' . ($order->paymentMethod->name ?? '-') . "\n\n";
        $msg .= $kind === 'paid' ? "Segera proses dan kirim pesanan ini.\n" : "Mohon konfirmasi pembayaran pesanan ini.\n";

        $base = rtrim((string) config('services.backoffice_url'), '/');
        if ($base !== '') {
            $msg .= "{$base}/admin/orders/{$order->id}";
        }

        return $msg;
    }
}
