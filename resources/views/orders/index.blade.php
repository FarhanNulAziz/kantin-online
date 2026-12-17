<x-shop-layout>
    @php
        $orderStatusClasses = fn (string $status): string => match ($status) {
            'selesai' => 'bg-emerald-100 text-emerald-900 border-emerald-200',
            'dibatalkan' => 'bg-red-100 text-red-800 border-red-200',
            'siap_diambil', 'diproses' => 'bg-amber-100 text-amber-900 border-amber-200',
            default => 'bg-slate-100 text-slate-700 border-slate-200',
        };

        $paymentStatusClasses = fn (string $status): string => match ($status) {
            'paid' => 'bg-emerald-100 text-emerald-900 border-emerald-200',
            'failed', 'expired' => 'bg-red-100 text-red-800 border-red-200',
            'cod_pending' => 'bg-amber-100 text-amber-900 border-amber-200',
            default => 'bg-slate-100 text-slate-700 border-slate-200',
        };
    @endphp

    <section class="mb-7 flex flex-col sm:flex-row sm:items-end sm:justify-between gap-3">
        <div>
            <p class="text-xs font-bold uppercase tracking-wider text-emerald-700">Akun Saya</p>
            <h1 class="text-2xl sm:text-3xl font-extrabold text-forest-900 tracking-tight mt-1">Pesanan Saya</h1>
            <p class="text-sm text-slate-500 mt-1">Riwayat pesanan dan status terkini.</p>
        </div>
        <a href="{{ route('catalog') }}"
            class="inline-flex items-center gap-2 text-sm font-semibold text-emerald-700 hover:text-emerald-800">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path d="M10 19l-7-7m0 0l7-7m-7 7h18" stroke-linecap="round" stroke-linejoin="round"
                    stroke-width="2" />
            </svg>
            Kembali ke menu
        </a>
    </section>

    <p class="mb-3 text-xs text-slate-500">
        Menampilkan <span class="font-bold text-slate-700">{{ $orders->total() }}</span> pesanan
    </p>

    <div class="space-y-4">
        @forelse ($orders as $order)
            @php
                $nomorPesanan = '#' . str_pad((string) $order->id, 5, '0', STR_PAD_LEFT);
                $labelTipe = $order->order_type === 'dine_in' ? 'Makan di Tempat' : 'Bungkus / Diambil';
                $labelMetode = $order->payment_method === 'cod' ? 'COD — Bayar di Kasir' : 'Online';
            @endphp

            <a href="{{ route('orders.show', $order) }}"
                class="block bg-white rounded-3xl border border-slate-100 shadow-sm p-5 sm:p-6 hover:border-emerald-200 transition">
                <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <p class="font-extrabold text-forest-900">{{ $nomorPesanan }}</p>
                            <span
                                class="text-[10px] font-bold px-2.5 py-1 rounded-full border {{ $orderStatusClasses($order->order_status) }}">
                                {{ $order->orderStatusLabel() }}
                            </span>
                            <span
                                class="text-[10px] font-bold px-2.5 py-1 rounded-full border {{ $paymentStatusClasses($order->payment_status) }}">
                                {{ $order->paymentStatusLabel() }}
                            </span>
                        </div>

                        <p class="text-xs text-slate-500 mt-2">
                            {{ $order->created_at->format('d M Y, H:i') }} WIB
                            <span class="mx-1 text-slate-300">•</span>
                            {{ $labelTipe }}
                            <span class="mx-1 text-slate-300">•</span>
                            {{ $labelMetode }}
                        </p>
                        <p class="text-xs text-slate-400 mt-1">{{ $order->items_count }} item</p>
                    </div>

                    <div class="flex items-center justify-between sm:flex-col sm:items-end gap-3 shrink-0">
                        <div class="text-left sm:text-right">
                            <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Total</p>
                            <p class="text-lg font-extrabold text-forest-900 whitespace-nowrap">
                                Rp{{ number_format($order->total_harga, 0, ',', '.') }}
                            </p>
                        </div>
                        <span class="inline-flex items-center gap-1 text-xs font-bold text-emerald-700">
                            Lihat detail
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path d="M9 5l7 7-7 7" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" />
                            </svg>
                        </span>
                    </div>
                </div>
            </a>
        @empty
            <div class="bg-white rounded-3xl border border-slate-100 shadow-sm p-10 text-center">
                <div class="w-16 h-16 mx-auto rounded-full bg-emerald-50 text-emerald-600 flex items-center justify-center mb-4">
                    <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2"
                            stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" />
                        <path d="M9 5a3 3 0 016 0M9 12h6M9 16h4" stroke-linecap="round" stroke-linejoin="round"
                            stroke-width="1.8" />
                    </svg>
                </div>
                <p class="font-bold text-slate-700">Belum ada pesanan</p>
                <p class="text-xs text-slate-400 mt-1">Pesanan yang Anda buat akan muncul di sini.</p>
                <a href="{{ route('catalog') }}"
                    class="inline-flex items-center gap-1.5 mt-5 px-4 py-2 rounded-full bg-emerald-600 text-white text-xs font-bold hover:bg-emerald-700 transition">
                    Mulai pesan
                </a>
            </div>
        @endforelse
    </div>

    <div class="mt-5">{{ $orders->links() }}</div>
</x-shop-layout>
