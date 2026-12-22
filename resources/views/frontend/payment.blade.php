@extends('frontend.components.layout')

@section('content')
@php
    $payMeta = app(\App\Services\MidtransService::class)->metaOf($order);
    // Pelanggan sudah memilih metode di Midtrans (transaksi pending) -> boleh menggantinya.
    $canChangeMethod = $order->status === 'pending'
        && $order->payment_status === 'pending'
        && ($payMeta['midtrans']['transaction_status'] ?? null) === 'pending';
@endphp
<section class="min-h-screen pt-8 pb-16 bg-gray-50">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">

        <h1 class="text-2xl font-extrabold text-gray-800 mb-2">Pembayaran</h1>
        <p class="text-sm text-gray-600 mb-6">Selesaikan pembayaran untuk pesanan <span class="font-bold">{{ $order->order_no }}</span>.</p>

        <div class="bg-white p-6 rounded-lg shadow-md border border-gray-100 mb-6">
            <h2 class="text-lg font-bold text-gray-800 pb-3 border-b border-gray-100 mb-4">Ringkasan Pesanan</h2>

            @foreach ($order->items as $item)
            <div class="flex justify-between items-start py-2 text-sm">
                <div class="pr-4">
                    <p class="font-semibold text-gray-800">{{ $item->product_name }}</p>
                    <p class="text-gray-600">{{ $item->line_quantity }} x Rp{{ number_format($item->unit_price, 0, ',', '.') }}</p>
                </div>
                <span class="font-bold text-gray-800">Rp{{ number_format($item->line_total, 0, ',', '.') }}</span>
            </div>
            @endforeach

            <div class="border-t border-gray-100 mt-3 pt-3 space-y-2 text-sm text-gray-700">
                <div class="flex justify-between"><span>Subtotal</span><span class="font-bold">Rp{{ number_format($order->subtotal_after_discount, 0, ',', '.') }}</span></div>
                <div class="flex justify-between"><span>Ongkos Kirim</span><span class="font-bold">Rp{{ number_format($order->shipping_cost ?? 0, 0, ',', '.') }}</span></div>
            </div>

            <div class="flex justify-between items-center pt-4 mt-3 border-t border-gray-100 text-xl font-extrabold">
                <span>Total Pembayaran</span>
                <span class="text-gray-800">Rp{{ number_format($order->total_amount, 0, ',', '.') }}</span>
            </div>
        </div>

        <div class="bg-white p-6 rounded-lg shadow-md border border-gray-100">
            <h2 class="text-lg font-bold text-gray-800 mb-2">Metode Pembayaran</h2>
            <p class="text-sm text-gray-600 mb-4">Pembayaran diproses aman oleh Midtrans. Metode yang tersedia:</p>
            <ul class="grid grid-cols-2 gap-2 text-sm text-gray-700 mb-6">
                <li><i class="fas fa-check text-primary mr-2"></i>Transfer Bank / Virtual Account</li>
                <li><i class="fas fa-check text-primary mr-2"></i>QRIS</li>
                <li><i class="fas fa-check text-primary mr-2"></i>e-Wallet</li>
                <li><i class="fas fa-check text-primary mr-2"></i>Kartu Kredit / Debit</li>
            </ul>

            <button type="button" id="pay-button"
                class="w-full py-3 rounded-lg bg-primary text-white font-bold text-lg hover:bg-orange-600 transition duration-150 shadow-md shadow-primary/50">
                Pilih Metode &amp; Bayar
            </button>
            <p id="pay-error" class="text-sm text-red-600 mt-3 hidden"></p>

            @if ($canChangeMethod)
                <button type="button" onclick="toggleModal('modalChangeMethod')"
                    class="w-full mt-3 py-3 rounded-lg border border-primary text-primary font-bold hover:bg-primary/5 transition">
                    <i class="fas fa-exchange-alt mr-2"></i> Ganti Metode Pembayaran
                </button>
            @endif
        </div>

        <p class="text-center text-sm mt-6">
            <a href="{{ route('history.transactions.index') }}" class="text-gray-500 hover:text-primary">Bayar nanti &mdash; lihat daftar transaksi</a>
        </p>
    </div>
</section>

@if ($canChangeMethod)
    @include('frontend.components.change-payment-method-modal', [
        'order' => $order,
        'paymentType' => \App\Support\OrderPresenter::paymentType($payMeta['midtrans']['payment_type'] ?? null),
    ])
@endif
@endsection

@push('scripts')
<script src="{{ $snapJsUrl }}" data-client-key="{{ $clientKey }}"></script>
<script>
    function toggleModal(id) {
        const modal = document.getElementById(id);
        const opening = modal.classList.contains('hidden');
        modal.classList.toggle('hidden', !opening);
        modal.classList.toggle('flex', opening);
        document.body.style.overflow = opening ? 'hidden' : 'auto';
    }

    document.addEventListener('DOMContentLoaded', function() {
        const btn = document.getElementById('pay-button');
        const err = document.getElementById('pay-error');
        const finishUrl = @json(route('history.transactions.show', $order->order_no));

        async function pay() {
            err.classList.add('hidden');
            btn.disabled = true;
            try {
                const res = await fetch(@json(route('payment.token', $order->order_no)), {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || @json(csrf_token()),
                        'Accept': 'application/json'
                    }
                });
                const data = await res.json();
                if (!res.ok) throw new Error(data.message || 'Gagal memuat pembayaran.');

                window.snap.pay(data.token, {
                    onSuccess: () => window.location.href = finishUrl,
                    onPending: () => window.location.href = finishUrl,
                    onError: () => {
                        err.textContent = 'Pembayaran gagal. Silakan coba lagi.';
                        err.classList.remove('hidden');
                    },
                    onClose: () => {}
                });
            } catch (e) {
                err.textContent = e.message;
                err.classList.remove('hidden');
            } finally {
                btn.disabled = false;
            }
        }

        btn.addEventListener('click', pay);
        pay(); // buka Snap otomatis saat halaman dimuat
    });
</script>
@endpush
