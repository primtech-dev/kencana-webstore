@extends('frontend.components.layout')

@section('content')
<section class="container px-4 lg:px-[7%] mx-auto py-8 sm:py-10">
    <div class="max-w-7xl mx-auto">

        {{-- Judul Halaman --}}
        <h1 class="text-xl sm:text-2xl font-extrabold text-gray-900 flex items-center">
            <i class="fas fa-history text-primary mr-3"></i> Riwayat Transaksi
        </h1>

        <div class="flex flex-col lg:grid lg:grid-cols-12 lg:gap-8 mt-6">

            {{-- Sidebar Navigasi --}}
            <div class="lg:col-span-3 mb-6 lg:mb-0">
                @include('frontend.components.member-sidebar', ['activeMenu' => 'transaksi'])
            </div>

            {{-- Konten Utama --}}
            <div class="lg:col-span-9 min-w-0">

                @if (session('success'))
                    <div class="mb-4 flex items-start gap-3 rounded-xl border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">
                        <i class="fas fa-check-circle mt-0.5"></i><span>{{ session('success') }}</span>
                    </div>
                @endif

                {{-- Filter status --}}
                <div class="mb-5 -mx-1 overflow-x-auto pb-1 scrollbar-hide">
                    <div class="flex gap-2 px-1 w-max sm:w-auto sm:flex-wrap">
                        @foreach ($statusFilters as $key => $filter)
                            @php
                                $isActive = $key == $activeStatus;
                                $count = $statusCounts[$key] ?? 0;
                                $routeParams = $key === 'all' ? [] : ['status' => $key];
                            @endphp
                            <a href="{{ route('history.transactions.index', $routeParams) }}"
                                class="flex-shrink-0 inline-flex items-center gap-2 rounded-full px-4 py-2 text-sm font-semibold transition
                                    {{ $isActive ? 'bg-primary text-white shadow-sm' : 'bg-white text-gray-600 border border-gray-200 hover:border-primary hover:text-primary' }}">
                                {{ $filter['label'] }}
                                <span class="rounded-full px-1.5 min-w-[1.25rem] text-center text-xs font-bold
                                    {{ $isActive ? 'bg-white/25 text-white' : 'bg-gray-100 text-gray-500' }}">{{ $count }}</span>
                            </a>
                        @endforeach
                    </div>
                </div>

                {{-- Daftar transaksi --}}
                <div class="space-y-4">
                    @forelse ($transactions as $transaction)
                        @php
                            $status = \App\Support\OrderPresenter::status($transaction->status);
                            $isPending = strtolower($transaction->status) === 'pending';
                            $isComplete = strtolower($transaction->status) === 'complete';
                            $firstItem = $transaction->items->first();
                            $otherItemsCount = $transaction->items->count() - 1;
                            $detailRoute = route('history.transactions.show', $transaction->order_no);
                        @endphp

                        <article class="rounded-2xl border border-gray-200 bg-white shadow-sm hover:shadow-md transition">
                            {{-- Header --}}
                            <header class="flex flex-wrap items-start justify-between gap-2 px-4 sm:px-5 pt-4 sm:pt-5">
                                <div class="min-w-0">
                                    <p class="text-sm font-bold text-gray-900 break-all">{{ $transaction->order_no }}</p>
                                    <p class="mt-0.5 text-xs text-gray-500">
                                        <i class="far fa-calendar mr-1"></i>{{ optional($transaction->placed_at)->translatedFormat('d M Y, H:i') }}
                                        @if ($transaction->branch)
                                            <span class="mx-1">&middot;</span><i class="fas fa-store mr-1"></i>{{ $transaction->branch->name }}
                                        @endif
                                    </p>
                                </div>
                                <span class="inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-xs font-bold ring-1 ring-inset {{ $status['badge'] }}">
                                    <i class="{{ $status['icon'] }}"></i> {{ $status['short'] }}
                                </span>
                            </header>

                            {{-- Ringkasan produk --}}
                            <a href="{{ $detailRoute }}" class="flex items-center gap-4 px-4 sm:px-5 py-4">
                                @if ($firstItem)
                                    <img src="{{ \App\Support\OrderPresenter::itemImage($firstItem) }}"
                                        alt="{{ $firstItem->product_name }}"
                                        class="h-16 w-16 flex-shrink-0 rounded-xl border border-gray-200 object-cover bg-gray-50">
                                    <div class="min-w-0">
                                        <p class="text-sm font-bold text-gray-900 leading-snug line-clamp-2">{{ $firstItem->product_name }}</p>
                                        <p class="mt-1 text-xs text-gray-500">
                                            {{ $firstItem->line_quantity }} x Rp{{ number_format($firstItem->unit_price, 0, ',', '.') }}
                                            @if ($otherItemsCount > 0)
                                                <span class="ml-1 text-gray-400">&middot; +{{ $otherItemsCount }} produk lainnya</span>
                                            @endif
                                        </p>
                                    </div>
                                @else
                                    <p class="text-sm italic text-gray-500">Tidak ada produk dalam transaksi ini.</p>
                                @endif
                            </a>

                            {{-- Total & aksi --}}
                            <footer class="flex flex-col gap-3 border-t border-gray-100 px-4 sm:px-5 py-3.5 sm:flex-row sm:items-center sm:justify-between">
                                <div>
                                    <p class="text-xs text-gray-500">Total Pembayaran</p>
                                    <p class="text-lg font-extrabold text-gray-900">Rp{{ number_format($transaction->total_amount, 0, ',', '.') }}</p>
                                </div>

                                <div class="flex gap-2">
                                    <a href="{{ $detailRoute }}"
                                        class="flex-1 sm:flex-none text-center rounded-xl border border-gray-300 px-4 py-2 text-sm font-semibold text-gray-700 hover:border-primary hover:text-primary transition">
                                        Detail
                                    </a>

                                    @if ($isPending)
                                        <a href="{{ route('payment.show', $transaction->order_no) }}"
                                            class="flex-1 sm:flex-none text-center rounded-xl bg-primary px-5 py-2 text-sm font-bold text-white shadow-sm hover:bg-primary-dark transition">
                                            <i class="fas fa-credit-card mr-1"></i> Bayar Sekarang
                                        </a>
                                    @elseif ($isComplete)
                                        <a href="{{ $detailRoute }}"
                                            class="flex-1 sm:flex-none text-center rounded-xl bg-primary px-5 py-2 text-sm font-bold text-white shadow-sm hover:bg-primary-dark transition">
                                            <i class="fas fa-star mr-1"></i> Beri Ulasan
                                        </a>
                                    @endif
                                </div>
                            </footer>
                        </article>
                    @empty
                        <div class="rounded-2xl border-2 border-dashed border-gray-300 bg-gray-50 px-4 py-12 text-center">
                            <i class="fas fa-box-open text-5xl text-gray-300 mb-4"></i>
                            <p class="text-lg font-semibold text-gray-700">Belum ada pesanan</p>
                            <p class="mx-auto mt-1 max-w-sm text-sm text-gray-500">
                                Anda belum memiliki pesanan dengan status
                                <span class="font-semibold">{{ $statusFilters[$activeStatus]['label'] ?? 'ini' }}</span>.
                            </p>
                            <a href="{{ url('/') }}" class="mt-5 inline-block rounded-xl bg-primary px-6 py-2.5 text-sm font-bold text-white shadow-sm hover:bg-primary-dark transition">
                                <i class="fas fa-shopping-bag mr-2"></i> Belanja Sekarang
                            </a>
                        </div>
                    @endforelse
                </div>

                {{-- Pagination --}}
                @if (method_exists($transactions, 'links'))
                    <div class="mt-8 flex justify-center">
                        {{ $transactions->links() }}
                    </div>
                @endif
            </div>
        </div>
    </div>
</section>
@endsection
