<x-admin-layout title="Detail Pesanan · Kantin Online">
    @php
        $nomorPesanan = '#'.str_pad((string) $order->id, 5, '0', STR_PAD_LEFT);
        $labelTipe = $order->order_type === 'dine_in' ? 'Makan di Tempat' : 'Bungkus / Diambil';
        $labelMetode = $order->payment_method === 'cod' ? 'COD — Bayar di Kasir' : 'Online';

        $orderStatusClasses = match ($order->order_status) {
            'selesai' => 'bg-emerald-100 text-emerald-900 border-emerald-200',
            'dibatalkan' => 'bg-red-100 text-red-800 border-red-200',
            'siap_diambil', 'diproses' => 'bg-amber-100 text-amber-900 border-amber-200',
            default => 'bg-slate-100 text-slate-700 border-slate-200',
        };

        $paymentStatusClasses = match ($order->payment_status) {
            'paid' => 'bg-emerald-100 text-emerald-900 border-emerald-200',
            'failed', 'expired' => 'bg-red-100 text-red-800 border-red-200',
            'cod_pending' => 'bg-amber-100 text-amber-900 border-amber-200',
            default => 'bg-slate-100 text-slate-700 border-slate-200',
        };

        $actionLabel = match ($nextStatus) {
            'diproses' => 'Proses Pesanan',
            'siap_diambil' => 'Tandai Siap Diambil',
            'selesai' => 'Selesaikan Pesanan',
            default => 'Lanjutkan Status',
        };

        $onlineUnpaid = $order->payment_method === 'online' && $order->payment_status !== 'paid';
        $codUnconfirmed = $order->payment_method === 'cod' && $order->payment_status === 'cod_pending';
    @endphp

    <section class="mb-7 flex flex-col sm:flex-row sm:items-end sm:justify-between gap-3">
        <div>
            <p class="text-xs font-bold uppercase tracking-wider text-emerald-700">Pesanan {{ $nomorPesanan }}</p>
            <h1 class="text-2xl sm:text-3xl font-extrabold text-forest-900 tracking-tight mt-1">Detail Pesanan</h1>
            <p class="text-sm text-slate-500 mt-1">Dibuat {{ $order->created_at->format('d M Y, H:i') }} WIB.</p>
        </div>
        <a href="{{ route('admin.orders.index') }}"
            class="inline-flex items-center gap-2 text-sm font-semibold text-emerald-700 hover:text-emerald-800">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path d="M10 19l-7-7m0 0l7-7m-7 7h18" stroke-linecap="round" stroke-linejoin="round"
                    stroke-width="2" />
            </svg>
            Kembali ke daftar pesanan
        </a>
    </section>

    <div class="grid grid-cols-1 lg:grid-cols-[minmax(0,1fr)_380px] gap-6 items-start">
        <section class="space-y-6">
            <div class="bg-white rounded-3xl border border-slate-100 shadow-sm overflow-hidden">
                <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between gap-3">
                    <h2 class="font-extrabold text-forest-900 text-base">Item Pesanan</h2>
                    <span class="text-xs text-slate-500">{{ $order->items->sum('qty') }} item</span>
                </div>

                <ul class="divide-y divide-slate-100">
                    @foreach ($order->items as $item)
                        @php $menu = $item->menu; @endphp
                        <li class="p-4 sm:p-5 flex items-center gap-3">
                            <div class="w-16 h-16 sm:w-20 sm:h-20 rounded-2xl overflow-hidden bg-slate-100 shrink-0">
                                @if ($menu?->gambar_url)
                                    <img src="{{ $menu->gambar_url }}" alt="{{ $menu->nama }}"
                                        class="w-full h-full object-cover">
                                @else
                                    <div
                                        class="w-full h-full flex items-center justify-center text-2xl font-extrabold text-slate-300">
                                        {{ strtoupper(substr($menu?->nama ?? '?', 0, 1)) }}
                                    </div>
                                @endif
                            </div>

                            <div class="min-w-0 flex-1">
                                <h3 class="font-bold text-sm sm:text-base text-slate-800 truncate">
                                    {{ $menu?->nama ?? 'Menu tidak tersedia' }}
                                </h3>
                                <p class="text-xs text-slate-500 mt-1">
                                    {{ $item->qty }} × Rp{{ number_format($item->harga_satuan, 0, ',', '.') }}
                                </p>
                                @if ($item->catatan)
                                    <p class="mt-2 text-[11px] text-slate-600 rounded-lg bg-slate-50 px-2.5 py-1.5">
                                        <span class="font-bold text-slate-500">Catatan:</span> {{ $item->catatan }}
                                    </p>
                                @endif
                            </div>

                            <div class="text-right shrink-0">
                                <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Subtotal</p>
                                <p class="font-extrabold text-forest-900 text-sm sm:text-base whitespace-nowrap">
                                    Rp{{ number_format($item->subtotal, 0, ',', '.') }}
                                </p>
                            </div>
                        </li>
                    @endforeach
                </ul>

                <div class="px-5 py-4 border-t border-slate-100 space-y-2">
                    <div class="flex justify-between text-sm text-slate-600">
                        <span>Subtotal</span>
                        <span class="font-semibold text-slate-800">Rp{{ number_format($order->subtotal, 0, ',', '.') }}</span>
                    </div>
                    <div class="flex justify-between text-sm text-slate-600">
                        <span>Biaya admin</span>
                        <span class="font-semibold text-slate-800">Rp{{ number_format($order->biaya_admin, 0, ',', '.') }}</span>
                    </div>
                    <div class="pt-2 border-t border-slate-100 flex justify-between items-baseline">
                        <span class="font-bold text-slate-800">Total</span>
                        <span class="text-xl font-extrabold text-forest-900">
                            Rp{{ number_format($order->total_harga, 0, ',', '.') }}
                        </span>
                    </div>
                </div>
            </div>

            <div class="bg-white rounded-3xl border border-slate-100 shadow-sm p-5 sm:p-6">
                <h2 class="font-extrabold text-forest-900 text-base mb-4">Data Pelanggan</h2>
                <dl class="grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm">
                    <div>
                        <dt class="text-[11px] font-bold uppercase tracking-wider text-slate-400">Nama</dt>
                        <dd class="font-semibold text-slate-800 mt-1">{{ $order->user?->name ?? 'Pelanggan' }}</dd>
                    </div>
                    <div>
                        <dt class="text-[11px] font-bold uppercase tracking-wider text-slate-400">No. HP</dt>
                        <dd class="font-semibold text-slate-800 mt-1">{{ $order->user?->no_hp ?: '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-[11px] font-bold uppercase tracking-wider text-slate-400">Email</dt>
                        <dd class="font-semibold text-slate-800 mt-1 break-all">{{ $order->user?->email ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-[11px] font-bold uppercase tracking-wider text-slate-400">Tipe Pesanan</dt>
                        <dd class="font-semibold text-slate-800 mt-1">{{ $labelTipe }}</dd>
                    </div>
                </dl>
            </div>
        </section>

        <aside class="space-y-6 lg:sticky lg:top-28">
            <div class="bg-white rounded-3xl border border-emerald-100 shadow-sm p-5 sm:p-6">
                <h2 class="font-extrabold text-forest-900 text-base mb-4">Informasi Pesanan</h2>

                <dl class="space-y-3 text-sm">
                    <div class="flex justify-between gap-3">
                        <dt class="text-slate-500">Nomor pesanan</dt>
                        <dd class="font-bold text-slate-800">{{ $nomorPesanan }}</dd>
                    </div>
                    <div class="flex justify-between gap-3">
                        <dt class="text-slate-500">Metode pembayaran</dt>
                        <dd class="font-semibold text-slate-800 text-right">{{ $labelMetode }}</dd>
                    </div>
                    <div class="flex justify-between items-center gap-3">
                        <dt class="text-slate-500">Status pembayaran</dt>
                        <dd>
                            <span
                                class="text-[11px] font-bold px-2.5 py-1 rounded-full border {{ $paymentStatusClasses }}">
                                {{ $order->paymentStatusLabel() }}
                            </span>
                        </dd>
                    </div>
                    <div class="flex justify-between items-center gap-3">
                        <dt class="text-slate-500">Status pesanan</dt>
                        <dd>
                            <span class="text-[11px] font-bold px-2.5 py-1 rounded-full border {{ $orderStatusClasses }}">
                                {{ $order->orderStatusLabel() }}
                            </span>
                        </dd>
                    </div>
                </dl>

                @if ($onlineUnpaid)
                    <div class="mt-5 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3">
                        <p class="text-sm font-bold text-amber-900">Pesanan online belum lunas</p>
                        <p class="text-[11px] text-amber-800 mt-1 leading-relaxed">
                            Pesanan belum dapat diproses sampai pembayaran online diterima.
                        </p>
                    </div>
                @elseif ($codUnconfirmed)
                    <div class="mt-5 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3">
                        <p class="text-sm font-bold text-amber-900">Pembayaran COD belum dikonfirmasi</p>
                        <p class="text-[11px] text-amber-800 mt-1 leading-relaxed">
                            Pesanan boleh diproses dan disiapkan, tetapi belum dapat diselesaikan sebelum
                            pembayaran COD dikonfirmasi.
                        </p>
                    </div>
                @elseif ($order->payment_status === 'paid')
                    <div class="mt-5 rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3">
                        <p class="text-sm font-bold text-emerald-900">Pembayaran lunas</p>
                        <p class="text-[11px] text-emerald-800 mt-1 leading-relaxed">
                            Pembayaran sudah diterima.
                        </p>
                    </div>
                @endif
            </div>

            <div class="bg-white rounded-3xl border border-emerald-100 shadow-sm p-5 sm:p-6">
                <h2 class="font-extrabold text-forest-900 text-base mb-1">Aksi Admin</h2>
                <p class="text-[11px] text-slate-400 mb-4">Setiap aksi divalidasi ulang oleh server.</p>

                @if ($order->order_status === 'selesai')
                    <p class="text-sm font-semibold text-emerald-800 bg-emerald-50 border border-emerald-200 rounded-xl px-3 py-2.5">
                        Pesanan sudah selesai dan tidak dapat diubah lagi.
                    </p>
                @elseif ($order->order_status === 'dibatalkan')
                    <p class="text-sm font-semibold text-red-800 bg-red-50 border border-red-200 rounded-xl px-3 py-2.5">
                        Pesanan sudah dibatalkan dan tidak dapat diubah lagi.
                    </p>
                @else
                    <div class="space-y-3">
                        @if ($canConfirmCod)
                            <form method="POST" action="{{ route('admin.orders.confirm-cod', $order) }}">
                                @csrf
                                @method('PATCH')
                                <button type="submit"
                                    class="w-full inline-flex items-center justify-center gap-2 py-3 rounded-2xl bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold text-sm transition">
                                    Konfirmasi Pembayaran COD
                                </button>
                            </form>
                        @endif

                        @if ($canAdvance && $nextStatus)
                            <form method="POST" action="{{ route('admin.orders.status.update', $order) }}">
                                @csrf
                                @method('PATCH')
                                <input type="hidden" name="status" value="{{ $nextStatus }}">
                                <button type="submit"
                                    class="w-full inline-flex items-center justify-center gap-2 py-3 rounded-2xl bg-forest-900 hover:bg-forest-800 text-white font-extrabold text-sm transition">
                                    {{ $actionLabel }}
                                </button>
                            </form>
                        @elseif ($nextStatus)
                            <p class="text-xs text-slate-500 leading-relaxed bg-slate-50 border border-slate-200 rounded-xl px-3 py-2.5">
                                Aksi maju belum tersedia. Selesaikan syarat pembayaran terlebih dahulu.
                            </p>
                        @endif

                        @if ($canCancel)
                            <form method="POST" action="{{ route('admin.orders.cancel', $order) }}"
                                onsubmit="return confirm('Batalkan pesanan {{ $nomorPesanan }}? Stok menu akan dikembalikan dan tindakan ini tidak dapat dibatalkan.')">
                                @csrf
                                @method('PATCH')
                                <button type="submit"
                                    class="w-full inline-flex items-center justify-center gap-2 py-3 rounded-2xl border border-red-200 bg-red-50 hover:bg-red-100 text-red-700 font-extrabold text-sm transition">
                                    Batalkan Pesanan
                                </button>
                            </form>
                        @endif
                    </div>
                @endif
            </div>
        </aside>
    </div>
</x-admin-layout>
