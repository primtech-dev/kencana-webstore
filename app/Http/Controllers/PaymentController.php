<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\MidtransService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentController extends Controller
{
    public function __construct(private MidtransService $midtrans) {}

    public function show(string $order_no)
    {
        $order = Order::where('order_no', $order_no)
            ->where('customer_id', Auth::guard('customer')->id())
            ->with(['items', 'branch'])
            ->firstOrFail();

        if ($order->payment_status === 'paid') {
            return redirect()->route('history.transactions.show', $order->order_no)
                ->with('success', 'Pesanan ini sudah dibayar.');
        }

        return view('frontend.payment', [
            'order' => $order,
            'clientKey' => config('services.midtrans.client_key'),
            'snapJsUrl' => $this->midtrans->snapJsUrl(),
        ]);
    }

    public function token(string $order_no)
    {
        $order = Order::where('order_no', $order_no)
            ->where('customer_id', Auth::guard('customer')->id())
            ->firstOrFail();

        if ($order->payment_status === 'paid') {
            return response()->json(['message' => 'Pesanan sudah dibayar.'], 422);
        }

        try {
            return response()->json(['token' => $this->midtrans->createSnapToken($order)]);
        } catch (\Throwable $e) {
            Log::error('Midtrans token failed: ' . $e->getMessage());
            return response()->json(['message' => 'Gagal memuat halaman pembayaran. Silakan coba lagi.'], 500);
        }
    }

    public function notification(Request $request)
    {
        $data = $request->all();

        if (!$this->midtrans->validSignature($data)) {
            return response()->json(['message' => 'Invalid signature'], 403);
        }

        $status = $data['transaction_status'] ?? '';
        $fraud = $data['fraud_status'] ?? null;
        $found = true;

        DB::transaction(function () use ($data, $status, $fraud, &$found) {
            // Kunci baris order agar notifikasi yang datang bersamaan diproses berurutan.
            $order = Order::where('order_no', $data['order_id'] ?? '')->lockForUpdate()->first();
            if (!$order) {
                $found = false;
                return;
            }

            $isPaidNotification = in_array($status, ['capture', 'settlement'], true)
                && ($fraud === null || $fraud === 'accept');

            // Order yang sudah lunas tidak boleh diubah oleh notifikasi lain
            // (mis. 'expire'/'pending' yang terlambat tiba).
            if ($order->payment_status === 'paid' && !$isPaidNotification) {
                return;
            }

            if ($isPaidNotification) {
                $order->payment_status = 'paid';
                $order->status = 'paid';
            } elseif (in_array($status, ['cancel', 'deny', 'expire'], true)) {
                $order->payment_status = $status === 'expire' ? 'expired' : 'failed';
                $order->status = 'cancelled';
                $order->cancelled_at = now();
            } else {
                $order->payment_status = 'pending';
            }

            $meta = $this->midtrans->metaOf($order);
            $meta['midtrans'] = [
                'transaction_id' => $data['transaction_id'] ?? null,
                'payment_type' => $data['payment_type'] ?? null,
                'transaction_status' => $status,
            ];
            $order->meta = $meta;
            $order->save();
        });

        if (!$found) {
            // Signature valid tapi order tidak ada (mis. tombol "Test notification URL" di
            // dashboard Midtrans memakai order dummy). Balas 200 agar Midtrans tidak mengulang kirim.
            Log::info('Midtrans notification for unknown order ignored: ' . ($data['order_id'] ?? '-'));
            return response()->json(['message' => 'Order not found, ignored']);
        }

        return response()->json(['message' => 'OK']);
    }
}
