<?php

namespace App\Http\Controllers;

use App\Jobs\SendPaymentSuccessNotification;
use App\Models\Order;
use App\Services\BranchOrderNotifier;
use App\Services\MidtransService;
use App\Services\PaymentMethodChangeException;
use App\Services\StockReservation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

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

    /**
     * Ganti metode pembayaran: transaksi pending lama dibatalkan di Midtrans, lalu pelanggan memilih
     * metode baru di halaman pembayaran (Snap token baru dengan order_id Midtrans baru).
     */
    public function changeMethod(string $order_no)
    {
        $order = Order::where('order_no', $order_no)
            ->where('customer_id', Auth::guard('customer')->id())
            ->firstOrFail();

        try {
            $changed = $this->midtrans->prepareMethodChange($order);
        } catch (PaymentMethodChangeException $e) {
            return redirect()->route('history.transactions.show', $order->order_no)->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('Change payment method failed: ' . $e->getMessage());

            return redirect()->route('history.transactions.show', $order->order_no)
                ->with('error', 'Gagal mengganti metode pembayaran. Silakan coba lagi.');
        }

        return redirect()->route('payment.show', $order->order_no)->with(
            'success',
            $changed
                ? 'Metode pembayaran sebelumnya sudah dibatalkan. Silakan pilih metode pembayaran yang baru.'
                : 'Anda belum memilih metode pembayaran. Silakan pilih metode di bawah ini.'
        );
    }

    public function notification(Request $request)
    {
        $data = $request->all();

        if (!$this->midtrans->validSignature($data)) {
            return response()->json(['message' => 'Invalid signature'], 403);
        }

        // order_id Midtrans = order_no, atau "{order_no}-{n}" setelah pelanggan mengganti metode bayar.
        $gatewayId = (string) ($data['order_id'] ?? '');
        $orderNo = MidtransService::orderNoFromGatewayId($gatewayId);
        $existing = Order::where('order_no', $orderNo)->first();

        if (!$existing) {
            // Signature valid tapi order tidak ada (mis. tombol "Test notification URL" di
            // dashboard Midtrans memakai order dummy). Balas 200 agar Midtrans tidak mengulang kirim.
            Log::info('Midtrans notification for unknown order ignored: ' . ($data['order_id'] ?? '-'));
            return response()->json(['message' => 'Order not found, ignored']);
        }

        // Notifikasi percobaan pembayaran yang sudah diganti (mis. 'expire'/'cancel' akibat ganti metode)
        // tidak boleh mengubah order. Hanya notifikasi LUNAS dari percobaan lama yang tetap diproses,
        // karena uang pelanggan sudah masuk.
        $isStaleAttempt = $gatewayId !== $this->midtrans->gatewayOrderId($existing);
        if ($isStaleAttempt && !$this->midtrans->isPaidStatus($data)) {
            Log::info('Midtrans notification for replaced payment attempt ignored: ' . $gatewayId);
            return response()->json(['message' => 'Replaced payment attempt, ignored']);
        }

        // Dokumentasi Midtrans: notifikasi yang menyatakan lunas, atau yang membalik order lunas
        // (reversal 'deny', refund, chargeback), dikonfirmasi dulu lewat GET Status API.
        $reversalStatuses = ['deny', 'refund', 'partial_refund', 'chargeback', 'partial_chargeback'];
        $needsConfirm = $this->midtrans->isPaidStatus($data)
            || ($existing->payment_status === 'paid' && in_array($data['transaction_status'] ?? '', $reversalStatuses, true));

        if ($needsConfirm) {
            try {
                $remote = $this->midtrans->fetchStatus($gatewayId);
            } catch (\Throwable $e) {
                // 503 -> Midtrans mengulang kirim notifikasi (sampai 4x).
                Log::error('Midtrans status check failed: ' . $e->getMessage());
                return response()->json(['message' => 'Status check unavailable'], 503);
            }

            if ($remote === null) {
                Log::warning('Midtrans notification not confirmed by Status API: ' . $gatewayId);
                return response()->json(['message' => 'Transaction not found at Midtrans, ignored']);
            }

            // Pakai status terbaru dari Midtrans (notifikasi bisa datang tidak berurutan).
            $data = array_merge($data, array_intersect_key($remote, array_flip([
                'status_code', 'transaction_status', 'fraud_status', 'gross_amount', 'payment_type', 'transaction_id',
            ])));

            if ($this->midtrans->isPaidStatus($data) && (int) round((float) $data['gross_amount']) !== (int) $existing->total_amount) {
                Log::error('Midtrans paid amount mismatch for ' . $orderNo . ': ' . $data['gross_amount'] . ' vs ' . $existing->total_amount);
                return response()->json(['message' => 'Amount mismatch, ignored']);
            }
        }

        $status = $data['transaction_status'] ?? '';
        $fraud = $data['fraud_status'] ?? null;
        $isPaidNotification = $this->midtrans->isPaidStatus($data);
        $becamePaid = false;
        $currentGatewayId = null;

        DB::transaction(function () use ($data, $status, $fraud, $isPaidNotification, $orderNo, $isStaleAttempt, &$becamePaid, &$currentGatewayId) {
            // Kunci baris order agar notifikasi yang datang bersamaan diproses berurutan.
            $order = Order::where('order_no', $orderNo)->lockForUpdate()->first();

            $meta = $this->midtrans->metaOf($order);
            $fromStatus = $order->status;
            $note = null;

            if ($order->payment_status === 'paid' && !$isPaidNotification) {
                // Order sudah lunas: notifikasi lain (mis. 'expire'/'pending' terlambat) diabaikan,
                // kecuali pembalikan dana yang harus ditangani.
                if ($status === 'deny') {
                    // Reversal (Permata, Mandiri Bill, Indomaret): dana kembali ke pelanggan, anggap belum bayar.
                    $order->payment_status = 'failed';
                    $meta['payment_reversed_at'] = now()->toIso8601String();
                    Log::warning('Midtrans payment reversed (deny after settlement): ' . $order->order_no);

                    if (in_array($order->status, ['paid', 'processing'], true)) {
                        $order->status = 'pending';
                        $note = 'Pembayaran Midtrans dibatalkan oleh penyedia pembayaran (reversal)';
                    }
                } elseif (in_array($status, ['refund', 'partial_refund', 'chargeback', 'partial_chargeback'], true)) {
                    // Tidak mengubah status order; tandai agar admin menindaklanjuti.
                    $meta['midtrans_refund_status'] = $status;
                    Log::warning("Midtrans {$status} for paid order: " . $order->order_no);
                } else {
                    return;
                }
            } elseif ($isPaidNotification) {
                $order->payment_status = 'paid';

                if ($order->status === 'pending') {
                    // Lunas via gateway -> langsung "Diproses" (tidak perlu konfirmasi manual admin).
                    $order->status = 'processing';
                    $note = 'Pembayaran Midtrans diterima (' . ($data['payment_type'] ?? '-') . ')';
                    $becamePaid = true;
                } elseif ($order->status === 'cancelled') {
                    // Jangan menghidupkan lagi order yang sudah dibatalkan; tandai untuk refund/tindak lanjut admin.
                    $meta['needs_refund'] = true;
                    Log::warning('Midtrans paid notification for cancelled order: ' . $order->order_no);
                } else {
                    // Status lain (processing/shipped/dst.) tidak diubah; hanya payment_status.
                    $becamePaid = true;
                }
            } elseif (in_array($status, ['cancel', 'expire'], true)) {
                $order->payment_status = $status === 'expire' ? 'expired' : 'failed';

                if ($order->status === 'pending') {
                    $order->status = 'cancelled';
                    $order->cancelled_at = now();
                    $note = 'Pembayaran Midtrans ' . ($status === 'expire' ? 'kedaluwarsa' : 'dibatalkan');

                    // Order batal otomatis -> stok yang direservasi saat checkout dikembalikan.
                    app(StockReservation::class)->release($order);
                    $meta[StockReservation::FLAG] = false; // $meta disalin sebelum release; jangan menimpa penanda
                }
            } elseif ($order->status === 'pending') {
                // pending / deny / challenge: order tetap menunggu bayar (Snap mengizinkan coba metode lain).
                $order->payment_status = 'pending';
            }

            $meta['midtrans'] = [
                'transaction_id' => $data['transaction_id'] ?? null,
                'payment_type' => $data['payment_type'] ?? null,
                'transaction_status' => $status,
                'fraud_status' => $fraud,
                'gross_amount' => $data['gross_amount'] ?? null,
                'updated_at' => now()->toIso8601String(),
            ];
            $order->meta = $meta;
            $order->save();

            // Tabel dibuat oleh migrasi backoffice; jangan sampai webhook gagal bila belum dimigrasi
            // (error SQL di tengah transaksi Postgres membatalkan seluruh update pembayaran).
            if ($order->status !== $fromStatus && Schema::hasTable('order_status_histories')) {
                // Riwayat status yang sama dengan yang ditulis backoffice (user_id null = "Sistem").
                DB::table('order_status_histories')->insert([
                    'order_id' => $order->id,
                    'from_status' => $fromStatus,
                    'to_status' => $order->status,
                    'user_id' => null,
                    'note' => $note,
                    'created_at' => now(),
                ]);
            }

            if ($becamePaid && $isStaleAttempt) {
                // Lunas lewat percobaan lama: percobaan baru yang masih menunggu ditutup agar tidak dibayar dua kali.
                $currentGatewayId = $this->midtrans->gatewayOrderId($order);
            }

            if ($becamePaid) {
                // Job diantre setelah commit dan dikirim di luar request, agar webhook membalas cepat
                // (Midtrans menyarankan respons < 5 detik).
                SendPaymentSuccessNotification::dispatch($order->id)->afterCommit();

                // Admin cabang diberi tahu lewat WhatsApp. Dijalankan setelah respons webhook terkirim
                // (tanpa worker antrean), setelah transaksi commit.
                $orderId = $order->id;
                dispatch(fn () => app(BranchOrderNotifier::class)->notify($orderId, 'paid'))->afterResponse();
            }
        });

        if ($currentGatewayId !== null) {
            dispatch(function () use ($currentGatewayId) {
                try {
                    $this->midtrans->expireTransaction($currentGatewayId);
                } catch (\Throwable $e) {
                    Log::warning('Failed to expire superseded Midtrans attempt ' . $currentGatewayId . ': ' . $e->getMessage());
                }
            })->afterResponse();
        }

        return response()->json(['message' => 'OK']);
    }
}
