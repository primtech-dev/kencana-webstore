{{-- Konfirmasi ganti metode pembayaran. Butuh $order dan $paymentType (label metode saat ini, boleh null). --}}
<div id="modalChangeMethod" class="fixed inset-0 z-[100] hidden items-center justify-center bg-black/60 backdrop-blur-sm p-4">
    <div class="w-full max-w-sm rounded-2xl bg-white p-6 shadow-2xl">
        <div class="text-center">
            <div class="mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-orange-100 text-primary">
                <i class="fas fa-exchange-alt text-2xl"></i>
            </div>
            <h3 class="text-xl font-bold text-gray-900">Ganti Metode Pembayaran?</h3>
            @if (!empty($paymentType))
                <p class="mt-2 text-sm text-gray-600">Metode saat ini: <span class="font-bold text-gray-800">{{ $paymentType }}</span></p>
            @endif
            <p class="mt-2 text-sm text-gray-500">
                Kode pembayaran (mis. nomor Virtual Account atau QRIS) yang sudah dibuat akan dibatalkan dan
                <span class="font-semibold text-gray-700">tidak boleh dibayar lagi</span>. Anda lalu memilih metode yang baru.
            </p>
        </div>
        <div class="mt-6 flex flex-col gap-2">
            <form action="{{ route('payment.change-method', $order->order_no) }}" method="POST">
                @csrf
                <button type="submit" class="w-full rounded-xl bg-primary py-3 font-bold text-white hover:bg-orange-600 transition">Ya, Ganti Metode</button>
            </form>
            <button type="button" onclick="toggleModal('modalChangeMethod')" class="w-full rounded-xl bg-gray-100 py-3 font-bold text-gray-700 hover:bg-gray-200 transition">Batal</button>
        </div>
    </div>
</div>
