<?php

namespace App\Jobs;

use App\Mail\PaymentSuccessMail;
use App\Models\Order;
use App\Services\MidtransService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Kirim WhatsApp + email "pembayaran berhasil" ke customer.
 * Tiap kanal dicatat di order meta (notifications.*) sehingga retry job atau notifikasi
 * Midtrans ganda tidak mengirim pesan dua kali dan kegagalan satu kanal tidak menahan kanal lain.
 */
class SendPaymentSuccessNotification implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public function __construct(public int $orderId)
    {
    }

    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function handle(MidtransService $midtrans): void
    {
        $order = Order::with(['items', 'customer', 'branch'])->find($this->orderId);

        if (!$order || $order->payment_status !== 'paid') {
            return;
        }

        $failed = [];

        foreach (['wa' => 'sendWhatsApp', 'email' => 'sendEmail'] as $channel => $method) {
            if ($this->alreadySent($midtrans, $channel)) {
                continue;
            }

            try {
                $result = $this->{$method}($order, $midtrans);
            } catch (\Throwable $e) {
                Log::error("Payment {$channel} notification failed for {$order->order_no}: " . $e->getMessage());
                $failed[] = $channel;
                continue;
            }

            // true = terkirim, false = dilewati (tidak ada nomor/email/konfigurasi) -> jangan diulang.
            $this->markDone($midtrans, $channel, $result ? 'sent_at' : 'skipped_at');
        }

        if ($failed) {
            throw new \RuntimeException('Payment notification failed: ' . implode(', ', $failed));
        }
    }

    private function sendWhatsApp(Order $order, MidtransService $midtrans): bool
    {
        $phone = $order->customer->phone ?? null;
        $apiKey = config('services.whatsapp.api_key');
        $apiUrl = config('services.whatsapp.api_url');

        if (!$phone || !$apiKey || !$apiUrl) {
            Log::warning("Payment WA skipped for {$order->order_no}: nomor atau konfigurasi WA kosong.");
            return false;
        }

        $response = Http::withHeaders(['Authorization' => $apiKey])
            ->timeout(15)
            ->post($apiUrl, [
                'recipient_type' => 'individual',
                'to' => $phone,
                'type' => 'text',
                'text' => ['body' => $this->whatsAppMessage($order, $midtrans)],
            ]);

        if (!$response->successful()) {
            throw new \RuntimeException('WA API HTTP ' . $response->status() . ': ' . $response->body());
        }

        return true;
    }

    private function sendEmail(Order $order, MidtransService $midtrans): bool
    {
        $email = $order->customer->email ?? null;

        if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        Mail::to($email)->send(new PaymentSuccessMail($order));

        return true;
    }

    private function whatsAppMessage(Order $order, MidtransService $midtrans): string
    {
        $meta = $midtrans->metaOf($order);
        $type = \App\Support\OrderPresenter::paymentType($meta['midtrans']['payment_type'] ?? null) ?? 'Midtrans';
        $rp = fn($n) => 'Rp ' . number_format((float) $n, 0, ',', '.');

        $message = "*PEMBAYARAN BERHASIL*\n\n";
        $message .= 'Halo ' . ($order->customer->full_name ?? 'Pelanggan') . ",\n";
        $message .= "Pembayaran untuk pesanan *{$order->order_no}* sudah kami terima.\n\n";

        foreach ($order->items as $item) {
            $message .= "- {$item->product_name} x{$item->line_quantity} = " . $rp($item->line_total) . "\n";
        }

        if ((int) $order->shipping_cost > 0) {
            $message .= '- Ongkos kirim = ' . $rp($order->shipping_cost) . "\n";
        }

        $message .= "\n*Total dibayar: " . $rp($order->total_amount) . "*\n";
        $message .= "Metode: {$type}\n";
        $message .= 'Cabang: ' . ($order->branch->name ?? '-') . "\n\n";
        $message .= 'Detail pesanan: ' . route('history.transactions.show', $order->order_no) . "\n\n";
        $message .= 'Terima kasih telah berbelanja di Kencana Store.';

        return $message;
    }

    private function alreadySent(MidtransService $midtrans, string $channel): bool
    {
        $order = Order::find($this->orderId);
        $meta = $midtrans->metaOf($order);

        return !empty($meta['notifications']['payment_success'][$channel]);
    }

    private function markDone(MidtransService $midtrans, string $channel, string $key): void
    {
        // Baca ulang dengan kunci baris supaya tidak menimpa perubahan meta dari webhook lain.
        \Illuminate\Support\Facades\DB::transaction(function () use ($midtrans, $channel, $key) {
            $order = Order::whereKey($this->orderId)->lockForUpdate()->first();
            $meta = $midtrans->metaOf($order);
            $meta['notifications']['payment_success'][$channel] = [$key => now()->toIso8601String()];
            $order->meta = $meta;
            $order->save();
        });
    }
}
