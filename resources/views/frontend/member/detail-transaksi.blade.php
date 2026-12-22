@extends('frontend.components.layout')

@section('content')
<style>
    .custom-scrollbar::-webkit-scrollbar { width: 4px; }
    .custom-scrollbar::-webkit-scrollbar-track { background: #f1f1f1; }
    .custom-scrollbar::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 10px; }

    /* Bintang rating: bintang setelah yang dipilih/di-hover ikut menyala (urutan DOM dibalik oleh flex-row-reverse) */
    .rating-group input:checked ~ label { color: #fbbf24; }
    .rating-group label:hover ~ label,
    .rating-group label:hover { color: #fcd34d; }
</style>

@php
    use App\Support\OrderPresenter;

    $status = strtolower($transaction->status);
    $statusView = OrderPresenter::status($status);

    $paymentStatus = strtolower($transaction->payment_status ?? 'pending');
    $paymentLabels = [
        'pending' => ['Belum dibayar', 'bg-amber-50 text-amber-700 ring-amber-200'],
        'paid' => ['Lunas', 'bg-emerald-50 text-emerald-700 ring-emerald-200'],
        'failed' => ['Gagal', 'bg-red-50 text-red-700 ring-red-200'],
        'expired' => ['Kedaluwarsa', 'bg-gray-100 text-gray-600 ring-gray-200'],
    ];
    [$paymentLabel, $paymentBadge] = $paymentLabels[$paymentStatus] ?? [ucfirst($paymentStatus), 'bg-gray-100 text-gray-600 ring-gray-200'];

    $meta = app(\App\Services\MidtransService::class)->metaOf($transaction);
    $paymentType = OrderPresenter::paymentType($meta['midtrans']['payment_type'] ?? null);

    // Pelanggan sudah memilih metode di Midtrans (transaksi pending) -> boleh menggantinya.
    $canChangeMethod = $status === 'pending'
        && $paymentStatus === 'pending'
        && ($meta['midtrans']['transaction_status'] ?? null) === 'pending';

    $orderSteps = ['pending' => 'Dipesan', 'paid' => 'Dibayar', 'processing' => 'Diproses', 'shipped' => 'Dikirim', 'complete' => 'Selesai'];
    $orderStepKeys = array_keys($orderSteps);
    $currentStepIndex = array_search($status, $orderStepKeys);
    $progressWidth = $currentStepIndex !== false ? ($currentStepIndex / (count($orderStepKeys) - 1)) * 100 : 0;

    $paymentDeadline = $transaction->placed_at ? $transaction->placed_at->copy()->addHours(24) : null;
    $address = $transaction->address;
    $discount = (float) $transaction->discount_total;

    // Pesan pembeli (saat checkout) dan riwayat status + pesan dari toko (backoffice/sistem).
    $customerNote = trim((string) ($meta['customer_note'] ?? ''));
    $histories = $transaction->statusHistories;
    $latestStoreMessage = $histories->first(fn ($h) => filled($h->note) && $h->user_id !== null);
@endphp

<section class="container px-4 lg:px-[7%] mx-auto mt-6 sm:mt-10 mb-10 sm:mb-16">
    <div class="max-w-7xl mx-auto">

        {{-- Header --}}
        <div class="flex items-center gap-3 mb-6 pb-4 border-b border-gray-100">
            <a href="{{ route('history.transactions.index') }}" title="Kembali ke Daftar Transaksi"
                class="flex h-10 w-10 flex-shrink-0 items-center justify-center rounded-full bg-gray-100 text-gray-600 hover:bg-primary hover:text-white transition">
                <i class="fas fa-arrow-left"></i>
            </a>
            <div class="min-w-0">
                <h1 class="text-xl sm:text-2xl font-extrabold text-gray-900">Detail Transaksi</h1>
                <p class="text-xs sm:text-sm text-gray-500 break-all">
                    {{ $transaction->order_no }}
                    @if ($transaction->placed_at)
                        <span class="mx-1">&middot;</span>{{ $transaction->placed_at->translatedFormat('d M Y, H:i') }}
                    @endif
                </p>
            </div>
        </div>

        @if (session('success'))
            <div class="mb-4 flex items-start gap-3 rounded-xl border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">
                <i class="fas fa-check-circle mt-0.5"></i><span>{{ session('success') }}</span>
            </div>
        @endif
        @if (session('error'))
            <div class="mb-4 flex items-start gap-3 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                <i class="fas fa-exclamation-circle mt-0.5"></i><span>{{ session('error') }}</span>
            </div>
        @endif

        <div class="flex flex-col lg:grid lg:grid-cols-12 lg:gap-8">

            {{-- KOLOM KIRI --}}
            <div class="lg:col-span-7 space-y-5">

                {{-- Status --}}
                <div class="flex flex-col gap-1 rounded-xl border p-4 sm:flex-row sm:items-center sm:justify-between {{ $statusView['banner'] }}">
                    <p class="flex items-center text-sm sm:text-base font-extrabold">
                        <i class="{{ $statusView['icon'] }} mr-3 text-xl"></i> {{ $statusView['label'] }}
                    </p>
                    @if ($status === 'pending' && $paymentDeadline)
                        <p class="text-xs sm:text-sm font-semibold">
                            Bayar sebelum <span class="font-bold">{{ $paymentDeadline->translatedFormat('d M Y, H:i') }} WIB</span>
                        </p>
                    @endif
                </div>

                {{-- Pesan terbaru dari toko --}}
                @if ($latestStoreMessage)
                    <div class="flex items-start gap-3 rounded-xl border border-sky-200 bg-sky-50 p-4 text-sky-900">
                        <i class="fas fa-comment-dots mt-0.5 text-lg"></i>
                        <div class="min-w-0">
                            <p class="text-xs font-bold uppercase tracking-wide text-sky-700">Pesan dari toko</p>
                            <p class="mt-0.5 whitespace-pre-line break-words text-sm">{{ $latestStoreMessage->note }}</p>
                            <p class="mt-1 text-xs text-sky-700">{{ $latestStoreMessage->created_at?->translatedFormat('d M Y, H:i') }}</p>
                        </div>
                    </div>
                @endif

                {{-- Progress --}}
                @if (!in_array($status, ['cancelled', 'return']))
                    <div class="rounded-xl border border-gray-100 bg-white p-4 sm:p-6 shadow-sm">
                        {{-- isolate: z-10 pada lingkaran hanya berlaku di dalam kartu ini, tidak menimpa header sticky --}}
                        <div class="relative isolate flex items-start justify-between">
                            <div class="absolute left-0 right-0 top-4 sm:top-5 mx-6 sm:mx-10 h-1 -translate-y-1/2 rounded-full bg-gray-200">
                                <div class="h-1 rounded-full bg-primary transition-all duration-500" style="width: {{ $progressWidth }}%"></div>
                            </div>
                            @foreach ($orderSteps as $stepKey => $stepName)
                                @php
                                    $i = array_search($stepKey, $orderStepKeys);
                                    $isDone = $currentStepIndex !== false && $i <= $currentStepIndex;
                                    $isCurrent = $i === $currentStepIndex;
                                @endphp
                                <div class="relative z-10 flex flex-1 flex-col items-center">
                                    <div class="flex h-8 w-8 sm:h-10 sm:w-10 items-center justify-center rounded-full text-xs sm:text-sm
                                        {{ $isDone ? 'bg-primary text-white' : 'bg-gray-100 text-gray-400 ring-2 ring-gray-200' }}
                                        {{ $isCurrent ? 'ring-4 ring-primary/25' : '' }}">
                                        <i class="fas {{ $isDone ? 'fa-check' : 'fa-circle text-[7px]' }}"></i>
                                    </div>
                                    <span class="mt-2 text-center text-[10px] sm:text-xs {{ $isCurrent ? 'font-bold text-primary' : 'text-gray-500' }}">{{ $stepName }}</span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif

                {{-- Produk --}}
                <div class="rounded-xl border border-gray-100 bg-white p-4 sm:p-6 shadow-sm">
                    <h2 class="mb-2 flex items-center border-b pb-3 text-base sm:text-lg font-bold text-gray-800">
                        <i class="fas fa-shopping-basket mr-2 text-primary"></i> Produk yang Dibeli
                        <span class="ml-auto text-xs font-medium text-gray-500">{{ $transaction->items->sum('line_quantity') }} item</span>
                    </h2>
                    @foreach ($transaction->items as $item)
                        <div class="flex items-start gap-3 border-b border-gray-100 py-4 last:border-0 last:pb-0">
                            <img src="{{ OrderPresenter::itemImage($item) }}" alt="{{ $item->product_name }}"
                                class="h-16 w-16 sm:h-20 sm:w-20 flex-shrink-0 rounded-lg border border-gray-200 object-cover bg-gray-50">
                            <div class="min-w-0 flex-grow">
                                <p class="text-sm sm:text-base font-bold leading-snug text-gray-900">{{ $item->product_name }}</p>
                                <p class="mt-0.5 text-xs text-gray-500">{{ $item->line_quantity }} x Rp{{ number_format($item->unit_price, 0, ',', '.') }}</p>
                            </div>
                            <p class="flex-shrink-0 text-sm sm:text-base font-extrabold text-gray-900">
                                Rp{{ number_format($item->line_total_after_discount, 0, ',', '.') }}
                            </p>
                        </div>
                    @endforeach
                </div>

                {{-- Pesan pembeli --}}
                @if ($customerNote !== '')
                    <div class="rounded-xl border border-gray-100 bg-white p-4 sm:p-5 shadow-sm">
                        <h2 class="mb-3 flex items-center border-b pb-3 text-base font-bold text-gray-800">
                            <i class="fas fa-comment mr-2 text-primary"></i> Pesan Anda untuk Penjual
                        </h2>
                        <p class="whitespace-pre-line break-words text-sm leading-relaxed text-gray-700">{{ $customerNote }}</p>
                    </div>
                @endif

                {{-- Riwayat status & pesan dari toko --}}
                @if ($histories->isNotEmpty())
                    <div class="rounded-xl border border-gray-100 bg-white p-4 sm:p-6 shadow-sm">
                        <h2 class="mb-4 flex items-center border-b pb-3 text-base sm:text-lg font-bold text-gray-800">
                            <i class="fas fa-history mr-2 text-primary"></i> Riwayat Status
                        </h2>
                        <ol class="relative space-y-5 border-l-2 border-gray-100 pl-5">
                            @foreach ($histories as $h)
                                @php $hv = OrderPresenter::status($h->to_status); @endphp
                                <li class="relative">
                                    <span class="absolute -left-[27px] top-1 flex h-3.5 w-3.5 items-center justify-center rounded-full ring-4 ring-white {{ $loop->first ? 'bg-primary' : 'bg-gray-300' }}"></span>
                                    <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                        <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-bold ring-1 ring-inset {{ $hv['badge'] }}">{{ $hv['short'] }}</span>
                                        <span class="text-xs text-gray-500">{{ $h->created_at?->translatedFormat('d M Y, H:i') }}</span>
                                    </div>
                                    @if (filled($h->note))
                                        <p class="mt-1.5 whitespace-pre-line break-words rounded-lg bg-gray-50 px-3 py-2 text-sm text-gray-700">
                                            <span class="font-semibold text-gray-800">{{ $h->user_id ? 'Toko' : 'Sistem' }}:</span> {{ $h->note }}
                                        </p>
                                    @endif
                                </li>
                            @endforeach
                        </ol>
                    </div>
                @endif

                {{-- Pengiriman: asal & tujuan --}}
                <div class="grid gap-5 sm:grid-cols-2">
                    @if ($transaction->branch)
                        <div class="rounded-xl border border-gray-100 bg-white p-4 sm:p-5 shadow-sm">
                            <h2 class="mb-3 flex items-center border-b pb-3 text-base font-bold text-gray-800">
                                <i class="fas fa-store mr-2 text-primary"></i> Dikirim dari
                            </h2>
                            <p class="text-sm font-bold text-gray-800">{{ $transaction->branch->name }}</p>
                            <p class="mt-1 text-sm leading-relaxed text-gray-600">
                                {{ collect([$transaction->branch->address, $transaction->branch->city, $transaction->branch->province])->filter()->implode(', ') }}
                            </p>
                        </div>
                    @endif

                    <div class="rounded-xl border border-gray-100 bg-white p-4 sm:p-5 shadow-sm {{ $transaction->branch ? '' : 'sm:col-span-2' }}">
                        <h2 class="mb-3 flex items-center border-b pb-3 text-base font-bold text-gray-800">
                            <i class="fas fa-map-marker-alt mr-2 text-primary"></i> Alamat Tujuan
                        </h2>
                        @if ($address)
                            <p class="text-sm font-bold text-gray-800">
                                {{ optional($transaction->customer)->full_name }}
                                @if ($address->phone)<span class="font-normal text-gray-500">({{ $address->phone }})</span>@endif
                            </p>
                            <p class="mt-1 text-sm leading-relaxed text-gray-600">
                                {{ collect([$address->street, $address->city, $address->province])->filter()->implode(', ') }}
                                @if ($address->postal_code) - {{ $address->postal_code }} @endif
                            </p>
                        @else
                            <p class="text-sm italic text-gray-500">Alamat tidak tersedia.</p>
                        @endif
                    </div>
                </div>
            </div>

            {{-- KOLOM KANAN --}}
            <div class="mt-5 lg:mt-0 lg:col-span-5">
                <div class="rounded-xl border border-gray-100 bg-white p-5 sm:p-6 shadow-lg lg:sticky lg:top-24">
                    <h2 class="mb-4 border-b pb-3 text-lg font-extrabold text-gray-900">Rincian Pembayaran</h2>

                    <div class="space-y-2.5 border-b pb-4 text-sm text-gray-600">
                        <div class="flex justify-between">
                            <span>Status Pembayaran</span>
                            <span class="inline-flex rounded-full px-2.5 py-0.5 text-xs font-bold ring-1 ring-inset {{ $paymentBadge }}">{{ $paymentLabel }}</span>
                        </div>
                        @if ($paymentType)
                            <div class="flex justify-between gap-4"><span>Metode</span><span class="text-right font-semibold text-gray-800">{{ $paymentType }}</span></div>
                        @endif
                    </div>

                    <div class="space-y-2.5 border-b py-4 text-sm text-gray-600">
                        <div class="flex justify-between"><span>Subtotal Produk</span><span class="font-semibold text-gray-800">Rp{{ number_format($transaction->subtotal_before_discount, 0, ',', '.') }}</span></div>
                        @if ($discount > 0)
                            <div class="flex justify-between text-green-600"><span>Diskon</span><span class="font-semibold">-Rp{{ number_format($discount, 0, ',', '.') }}</span></div>
                        @endif
                        <div class="flex justify-between"><span>Ongkos Kirim</span><span class="font-semibold text-gray-800">Rp{{ number_format($transaction->shipping_cost ?? 0, 0, ',', '.') }}</span></div>
                    </div>

                    <div class="flex items-center justify-between pt-4 text-xl font-extrabold text-gray-900">
                        <span>Total Bayar</span>
                        <span class="text-primary">Rp{{ number_format($transaction->total_amount, 0, ',', '.') }}</span>
                    </div>

                    {{-- Aksi --}}
                    <div class="mt-6 space-y-3">
                        @if ($status === 'pending')
                            <a href="{{ route('payment.show', $transaction->order_no) }}"
                                class="block w-full rounded-xl bg-primary py-3.5 text-center font-extrabold text-white shadow-md hover:bg-primary-dark transition">
                                <i class="fas fa-credit-card mr-2"></i> Lanjutkan Pembayaran
                            </a>
                            @if ($canChangeMethod)
                                <button type="button" onclick="toggleModal('modalChangeMethod')"
                                    class="w-full rounded-xl border border-primary py-3 text-sm font-bold text-primary hover:bg-primary/5 transition">
                                    <i class="fas fa-exchange-alt mr-2"></i> Ganti Metode Pembayaran
                                </button>
                            @endif
                        @elseif ($status === 'shipped')
                            <button onclick="toggleModal('modalConfirm')" class="w-full rounded-xl bg-indigo-600 py-3.5 font-extrabold text-white shadow-md hover:bg-indigo-700 transition">
                                <i class="fas fa-check-double mr-2"></i> Konfirmasi Pesanan Diterima
                            </button>
                        @elseif ($status === 'complete')
                            <button onclick="toggleModal('modalReview')" class="w-full rounded-xl bg-primary py-3.5 font-extrabold text-white shadow-md hover:bg-primary-dark transition">
                                <i class="fas fa-star mr-2"></i> Beri Ulasan
                            </button>
                        @endif
                        <a href="{{ route('history.transactions.index') }}" class="block w-full rounded-xl border border-gray-300 py-3 text-center text-sm font-semibold text-gray-700 hover:border-primary hover:text-primary transition">
                            Kembali ke Daftar Transaksi
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

@if ($canChangeMethod)
    @include('frontend.components.change-payment-method-modal', ['order' => $transaction, 'paymentType' => $paymentType])
@endif

{{-- Modal konfirmasi pesanan diterima --}}
<div id="modalConfirm" class="fixed inset-0 z-[100] hidden items-center justify-center bg-black/60 backdrop-blur-sm p-4">
    <div class="w-full max-w-sm rounded-2xl bg-white p-6 shadow-2xl">
        <div class="text-center">
            <div class="mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-green-100 text-green-600">
                <i class="fas fa-check-double text-2xl"></i>
            </div>
            <h3 class="text-xl font-bold text-gray-900">Pesanan Diterima?</h3>
            <p class="mt-2 text-sm text-gray-500">Pastikan produk sudah sesuai sebelum menyelesaikan transaksi.</p>
        </div>
        <div class="mt-6 flex flex-col gap-2">
            <form action="{{ route('history.transactions.complete', $transaction->order_no) }}" method="POST">
                @csrf
                <button type="submit" class="w-full rounded-xl bg-green-600 py-3 font-bold text-white hover:bg-green-700 transition">Ya, Selesai</button>
            </form>
            <button onclick="toggleModal('modalConfirm')" class="w-full rounded-xl bg-gray-100 py-3 font-bold text-gray-700 hover:bg-gray-200 transition">Batal</button>
        </div>
    </div>
</div>

{{-- Modal ulasan --}}
<div id="modalReview" class="fixed inset-0 z-[100] hidden items-center justify-center overflow-y-auto bg-black/60 backdrop-blur-sm p-4">
    <div class="my-auto w-full max-w-2xl rounded-2xl bg-white p-6 shadow-2xl">
        <div class="mb-6 flex items-center justify-between border-b pb-3">
            <h3 class="text-xl font-bold text-gray-900">Ulas Produk</h3>
            <button onclick="toggleModal('modalReview')" class="text-gray-400 hover:text-gray-600" aria-label="Tutup"><i class="fas fa-times text-xl"></i></button>
        </div>

        <form action="{{ route('history.transactions.review', $transaction->id) }}" method="POST" enctype="multipart/form-data">
            @csrf
            <div class="custom-scrollbar max-h-[60vh] space-y-6 overflow-y-auto pr-2">
                @foreach ($transaction->items as $index => $item)
                    <div class="rounded-xl border border-gray-100 bg-gray-50 p-4">
                        <div class="mb-4 flex items-center gap-3">
                            <img src="{{ OrderPresenter::itemImage($item) }}" alt="" class="h-10 w-10 rounded-lg border object-cover">
                            <p class="line-clamp-1 text-sm font-bold text-gray-800">{{ $item->product_name }}</p>
                        </div>

                        <input type="hidden" name="reviews[{{ $index }}][product_id]" value="{{ $item->product_id }}">
                        <input type="hidden" name="reviews[{{ $index }}][order_item_id]" value="{{ $item->id }}">
                        <input type="hidden" name="reviews[{{ $index }}][variant_id]" value="{{ $item->variant_id }}">

                        {{-- Bintang rating --}}
                        <div class="rating-group mb-3 flex flex-row-reverse justify-end gap-1">
                            @for ($i = 5; $i >= 1; $i--)
                                <input type="radio" name="reviews[{{ $index }}][rating]" id="star-{{ $index }}-{{ $i }}" value="{{ $i }}" class="peer hidden" required>
                                <label for="star-{{ $index }}-{{ $i }}" class="cursor-pointer text-2xl text-gray-300 transition-colors">
                                    <i class="fas fa-star"></i>
                                </label>
                            @endfor
                        </div>

                        <textarea name="reviews[{{ $index }}][body]" rows="2" class="mb-3 w-full rounded-xl border border-gray-200 p-3 text-sm outline-none focus:border-primary" placeholder="Tulis ulasan Anda..." required></textarea>

                        <div class="mt-2">
                            <label class="mb-1 block text-xs font-bold uppercase tracking-wider text-gray-500">Tambahkan Foto (Max 3)</label>
                            <input type="file" name="reviews[{{ $index }}][images][]" multiple accept="image/*"
                                class="block w-full cursor-pointer text-xs text-gray-500 file:mr-4 file:rounded-full file:border-0 file:bg-primary file:px-4 file:py-2 file:text-xs file:font-semibold file:text-white hover:file:bg-primary-dark">
                            <p class="mt-1 text-[10px] text-gray-400">*Anda bisa memilih lebih dari 1 foto sekaligus.</p>
                        </div>
                    </div>
                @endforeach
            </div>

            <button type="submit" class="mt-6 w-full rounded-xl bg-primary py-4 font-extrabold text-white shadow-lg hover:bg-primary-dark transition">Kirim Ulasan &amp; Foto</button>
        </form>
    </div>
</div>

<script>
    function toggleModal(id) {
        const modal = document.getElementById(id);
        const opening = modal.classList.contains('hidden');
        modal.classList.toggle('hidden', !opening);
        modal.classList.toggle('flex', opening);
        document.body.style.overflow = opening ? 'hidden' : 'auto';
    }
</script>
@endsection
