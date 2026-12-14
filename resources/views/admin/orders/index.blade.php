<x-admin-layout title="Pesanan Masuk · Kantin Online">
    @php
        $filters = [
            'aktif' => 'Aktif',
            'baru' => 'Baru',
            'diproses' => 'Diproses',
            'siap_diambil' => 'Siap Diambil',
            'selesai' => 'Selesai',
            'dibatalkan' => 'Dibatalkan',
            'semua' => 'Semua',
        ];

        $pill = 'font-semibold text-xs sm:text-sm px-4 sm:px-5 py-2.5 rounded-full transition whitespace-nowrap';
        $on = 'bg-emerald-600 text-white shadow-sm hover:bg-emerald-700';
        $off = 'bg-white border border-slate-200 text-slate-700 hover:text-emerald-700 hover:border-emerald-300';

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
            <h1 class="text-2xl sm:text-3xl font-extrabold text-forest-900 tracking-tight">Pesanan Masuk</h1>
            <p class="text-sm text-slate-500 mt-1">Kelola antrean pesanan, konfirmasi COD, dan perbarui status layanan.</p>
        </div>
    </section>

    <section id="admin-orders-poll"
        class="mb-5 rounded-2xl border border-emerald-100 bg-white px-5 py-4 shadow-sm flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div class="flex items-center gap-3">
            <span class="relative flex h-2.5 w-2.5 shrink-0">
                <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75"></span>
                <span class="relative inline-flex rounded-full h-2.5 w-2.5 bg-emerald-500"></span>
            </span>
            <div>
                <p class="text-sm font-bold text-slate-800">
                    <span id="admin-poll-count">{{ $activeCount }}</span> pesanan aktif
                </p>
                <p class="text-[11px] text-slate-500 mt-0.5">
                    Pesanan terbaru: <span id="admin-poll-latest" class="font-semibold text-slate-700">—</span>
                    <span id="admin-poll-state" class="hidden ml-2 font-bold text-amber-700">Pesanan baru masuk</span>
                </p>
            </div>
        </div>
        <p class="text-[11px] text-slate-400">Ringkasan diperbarui otomatis setiap beberapa detik.</p>
    </section>

    <section class="mb-5 flex items-center gap-2 overflow-x-auto pb-1">
        @foreach ($filters as $key => $label)
            <a href="{{ route('admin.orders.index', ['status' => $key]) }}"
                class="{{ $pill }} {{ $filter === $key ? $on : $off }}">{{ $label }}</a>
        @endforeach
    </section>

    <p class="mb-3 text-xs text-slate-500">
        Menampilkan <span class="font-bold text-slate-700">{{ $orders->total() }}</span> pesanan
        @if ($filter === 'aktif')
            pada antrean aktif
        @elseif ($filter !== 'semua')
            dengan status <span class="font-semibold text-slate-700">{{ \App\Models\Order::ORDER_STATUS_LABELS[$filter] ?? $filter }}</span>
        @endif
    </p>

    <section class="bg-white rounded-3xl border border-emerald-100 shadow-sm overflow-hidden">
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-emerald-50/60 text-left text-[11px] font-bold uppercase tracking-wider text-emerald-900">
                    <tr>
                        <th class="p-4">Nomor</th>
                        <th class="p-4">Pelanggan</th>
                        <th class="p-4">Tipe</th>
                        <th class="p-4">Pembayaran</th>
                        <th class="p-4">Status Pesanan</th>
                        <th class="p-4">Total</th>
                        <th class="p-4">Waktu</th>
                        <th class="p-4">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($orders as $order)
                        <tr class="hover:bg-emerald-50/30 transition">
                            <td class="p-4 whitespace-nowrap">
                                <p class="font-extrabold text-forest-900">
                                    #{{ str_pad((string) $order->id, 5, '0', STR_PAD_LEFT) }}
                                </p>
                                <p class="text-[11px] text-slate-400">{{ $order->items_count }} item</p>
                            </td>
                            <td class="p-4">
                                <p class="font-bold text-slate-800">{{ $order->user?->name ?? 'Pelanggan' }}</p>
                                <p class="text-[11px] text-slate-400">{{ $order->user?->no_hp }}</p>
                            </td>
                            <td class="p-4 text-slate-600 whitespace-nowrap">
                                {{ $order->order_type === 'dine_in' ? 'Makan di Tempat' : 'Bungkus / Diambil' }}
                            </td>
                            <td class="p-4">
                                <span
                                    class="inline-flex text-[10px] font-bold px-2.5 py-1 rounded-full border {{ $paymentStatusClasses($order->payment_status) }}">
                                    {{ $order->paymentStatusLabel() }}
                                </span>
                                <p class="text-[10px] text-slate-400 mt-1 uppercase tracking-wide">
                                    {{ $order->payment_method === 'cod' ? 'COD' : 'Online' }}
                                </p>
                                @if ($order->payment_method === 'online' && $order->payment_status !== 'paid')
                                    <p class="text-[10px] font-bold text-amber-700 mt-1">Belum lunas</p>
                                @endif
                            </td>
                            <td class="p-4">
                                <span
                                    class="inline-flex text-[10px] font-bold px-2.5 py-1 rounded-full border {{ $orderStatusClasses($order->order_status) }}">
                                    {{ $order->orderStatusLabel() }}
                                </span>
                            </td>
                            <td class="p-4 font-extrabold text-forest-900 whitespace-nowrap">
                                Rp{{ number_format($order->total_harga, 0, ',', '.') }}
                            </td>
                            <td class="p-4 text-slate-500 whitespace-nowrap">
                                <p class="font-semibold text-slate-700">{{ $order->created_at->format('d M Y') }}</p>
                                <p class="text-[11px] text-slate-400">{{ $order->created_at->format('H:i') }} WIB</p>
                            </td>
                            <td class="p-4">
                                <a href="{{ route('admin.orders.show', $order) }}"
                                    class="inline-flex items-center px-3 py-1.5 rounded-full bg-emerald-50 text-emerald-700 text-xs font-bold hover:bg-emerald-100 transition whitespace-nowrap">
                                    Detail
                                </a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="p-10 text-center">
                                <div
                                    class="w-16 h-16 mx-auto rounded-full bg-emerald-50 text-emerald-600 flex items-center justify-center mb-4">
                                    <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2"
                                            stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" />
                                        <path d="M9 5a3 3 0 016 0M9 12h6M9 16h4" stroke-linecap="round"
                                            stroke-linejoin="round" stroke-width="1.8" />
                                    </svg>
                                </div>
                                <p class="font-bold text-slate-700">Tidak ada pesanan</p>
                                <p class="text-xs text-slate-400 mt-1">Belum ada pesanan yang cocok dengan filter ini.</p>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <div class="mt-5">{{ $orders->links() }}</div>

    <script>
        (function () {
            const pollUrl = '{{ route('admin.orders.poll') }}';
            const countEl = document.getElementById('admin-poll-count');
            const latestEl = document.getElementById('admin-poll-latest');
            const stateEl = document.getElementById('admin-poll-state');
            const intervalMs = 5000;
            let timer = null;
            let lastLatestId = Number(@json($latestActiveId));

            function schedule(delay) {
                if (timer) {
                    clearTimeout(timer);
                    timer = null;
                }

                if (document.hidden) return;

                timer = setTimeout(tick, delay);
            }

            function render(data) {
                if (countEl) countEl.textContent = data.count;

                const latest = data.orders && data.orders.length ? data.orders[0].nomor : '—';
                if (latestEl) latestEl.textContent = latest;

                if (Number(data.latest_id) > lastLatestId) {
                    lastLatestId = Number(data.latest_id);

                    if (stateEl) {
                        stateEl.textContent = 'Pesanan baru masuk';
                        stateEl.classList.remove('hidden');
                    }
                }
            }

            async function tick() {
                try {
                    const response = await fetch(pollUrl, {
                        headers: {
                            'Accept': 'application/json',
                        },
                    });

                    if (response.ok) {
                        render(await response.json());
                    }
                } catch (e) {
                    // Abaikan gangguan jaringan sementara; percobaan berikutnya menyusul.
                }

                schedule(intervalMs);
            }

            document.addEventListener('visibilitychange', function () {
                if (document.hidden) {
                    if (timer) {
                        clearTimeout(timer);
                        timer = null;
                    }

                    return;
                }

                schedule(0);
            });

            schedule(intervalMs);
        })();
    </script>
</x-admin-layout>
