<x-shop-layout>
    @php
        $nomorPesanan = '#' . str_pad((string) $order->id, 5, '0', STR_PAD_LEFT);
        $labelTipe = $order->order_type === 'dine_in' ? 'Makan di Tempat' : 'Bungkus / Diambil';
        $labelMetode = $order->payment_method === 'cod' ? 'COD — Bayar di Kasir' : 'Online';

        $labelPembayaran = $order->paymentStatusLabel();

        $labelStatus = $order->orderStatusLabel();

        $warnaPembayaran = match ($order->payment_status) {
            'paid' => 'bg-emerald-100 text-emerald-900 border-emerald-200',
            'failed', 'expired' => 'bg-red-100 text-red-800 border-red-200',
            'cod_pending' => 'bg-amber-100 text-amber-900 border-amber-200',
            default => 'bg-slate-100 text-slate-700 border-slate-200',
        };

        $warnaStatus = match ($order->order_status) {
            'selesai' => 'bg-emerald-100 text-emerald-900 border-emerald-200',
            'dibatalkan' => 'bg-red-100 text-red-800 border-red-200',
            'siap_diambil', 'diproses' => 'bg-amber-100 text-amber-900 border-amber-200',
            default => 'bg-slate-100 text-slate-700 border-slate-200',
        };

        $latestPayment = $latestPayment ?? null;
        $canChangeMethod = $latestPayment !== null
            && ($latestPayment->payment_type !== null
                || in_array($latestPayment->transaction_status, ['pending', 'capture'], true));

        $paymentDeadline = $order->paymentDeadline();
        $paymentWindowClosed = $order->payment_method === 'online'
            && $order->payment_status === 'pending'
            && $order->paymentWindowClosed();

        $noticeVisible = $order->order_status !== 'baru';

        $noticeClasses = match ($order->order_status) {
            'diproses' => 'border-amber-200 bg-amber-50 text-amber-900',
            'siap_diambil' => 'border-emerald-200 bg-emerald-50 text-emerald-900',
            'selesai' => 'border-emerald-200 bg-emerald-50 text-emerald-900',
            'dibatalkan' => 'border-red-200 bg-red-50 text-red-900',
            default => '',
        };

        $noticeTitle = match ($order->order_status) {
            'diproses' => 'Pesanan sedang diproses',
            'siap_diambil' => 'Pesanan siap diambil',
            'selesai' => 'Pesanan selesai',
            'dibatalkan' => 'Pesanan dibatalkan',
            default => '',
        };

        $noticeText = match ($order->order_status) {
            'diproses' => 'Admin sedang menyiapkan pesanan Anda.',
            'siap_diambil' => 'Silakan ambil pesanan di kantin. Tunjukkan nomor pesanan '.$nomorPesanan.'.',
            'selesai' => 'Terima kasih telah memesan.',
            'dibatalkan' => 'Pesanan ini tidak akan diproses. Hubungi admin bila perlu bantuan.',
            default => '',
        };
    @endphp

    <section class="mb-7 flex flex-col sm:flex-row sm:items-end sm:justify-between gap-3">
        <div>
            <p class="text-xs font-bold uppercase tracking-wider text-emerald-700">Pesanan {{ $nomorPesanan }}</p>
            <h1 class="text-2xl sm:text-3xl font-extrabold text-forest-900 tracking-tight mt-1">Detail Pesanan</h1>
            <p class="text-sm text-slate-500 mt-1">Dibuat {{ $order->created_at->format('d M Y, H:i') }} WIB.</p>
        </div>
        <a href="{{ route('catalog') }}"
            class="inline-flex items-center gap-2 text-sm font-semibold text-emerald-700 hover:text-emerald-800">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path d="M10 19l-7-7m0 0l7-7m-7 7h18" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" />
            </svg>
            Kembali ke menu
        </a>
    </section>

    <div id="order-status-notice" data-status="{{ $order->order_status }}"
        class="{{ $noticeVisible ? '' : 'hidden' }} mb-5 rounded-2xl border px-4 py-3 {{ $noticeClasses }}">
        <p id="order-status-notice-title" class="text-sm font-bold">{{ $noticeTitle }}</p>
        <p id="order-status-notice-text" class="text-[11px] mt-1 leading-relaxed">{{ $noticeText }}</p>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-[minmax(0,1fr)_380px] gap-6 items-start">
        <section class="bg-white rounded-3xl border border-slate-100 shadow-sm overflow-hidden">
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
                                <img src="{{ $menu->gambar_url }}" alt="{{ $menu->nama }}" class="w-full h-full object-cover">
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
        </section>

        <aside class="bg-white rounded-3xl border border-emerald-100 shadow-sm p-5 sm:p-6 lg:sticky lg:top-28">
            <h2 class="font-extrabold text-forest-900 text-base mb-4">Informasi Pesanan</h2>

            <dl class="space-y-3 text-sm">
                <div class="flex justify-between gap-3">
                    <dt class="text-slate-500">Nomor pesanan</dt>
                    <dd class="font-bold text-slate-800">{{ $nomorPesanan }}</dd>
                </div>
                <div class="flex justify-between gap-3">
                    <dt class="text-slate-500">Tipe pesanan</dt>
                    <dd class="font-semibold text-slate-800 text-right">{{ $labelTipe }}</dd>
                </div>
                <div class="flex justify-between gap-3">
                    <dt class="text-slate-500">Metode pembayaran</dt>
                    <dd class="font-semibold text-slate-800 text-right">{{ $labelMetode }}</dd>
                </div>
                <div class="flex justify-between items-center gap-3">
                    <dt class="text-slate-500">Status pembayaran</dt>
                    <dd>
                        <span id="payment-status-badge" data-status="{{ $order->payment_status }}"
                            class="text-[11px] font-bold px-2.5 py-1 rounded-full border {{ $warnaPembayaran }}">
                            {{ $labelPembayaran }}
                        </span>
                    </dd>
                </div>
                <div class="flex justify-between items-center gap-3">
                    <dt class="text-slate-500">Status pesanan</dt>
                    <dd>
                        <span id="order-status-badge" data-status="{{ $order->order_status }}"
                            class="text-[11px] font-bold px-2.5 py-1 rounded-full border {{ $warnaStatus }}">
                            {{ $labelStatus }}
                        </span>
                    </dd>
                </div>
            </dl>

            @if ($order->payment_method === 'online' && $order->payment_status === 'pending')
                <div class="mt-5 space-y-3">
                    @unless ($paymentWindowClosed)
                        <button id="pay-button" type="button"
                            class="w-full inline-flex items-center justify-center gap-2 py-3.5 rounded-2xl bg-forest-900 hover:bg-forest-800 active:bg-forest-700 text-white font-extrabold text-sm transition-colors shadow-md shadow-emerald-900/10 disabled:opacity-60 disabled:cursor-not-allowed">
                            Bayar Sekarang
                        </button>
                        @if ($canChangeMethod)
                            <button id="change-method-button" type="button"
                                class="w-full inline-flex items-center justify-center gap-2 py-3 rounded-2xl border border-forest-900/20 bg-white hover:bg-slate-50 active:bg-slate-100 text-forest-900 font-bold text-sm transition-colors disabled:opacity-60 disabled:cursor-not-allowed">
                                Ganti Metode Pembayaran
                            </button>
                        @endif
                    @endunless
                    <p id="pay-message" class="text-xs text-slate-600">{{ $paymentWindowClosed ? 'Waktu pembayaran habis. Memeriksa status terakhir...' : '' }}</p>
                    <button id="check-status-button" type="button" style="display: none;"
                        class="w-full inline-flex items-center justify-center gap-2 py-3 rounded-2xl border border-forest-900/20 bg-white hover:bg-slate-50 active:bg-slate-100 text-forest-900 font-bold text-sm transition-colors disabled:opacity-60 disabled:cursor-not-allowed">
                        Periksa Status Pembayaran
                    </button>
                    <p class="text-[11px] text-slate-500 leading-relaxed">
                        Status pembayaran akan diperbarui otomatis setelah pembayaran dikonfirmasi.
                    </p>
                </div>
            @elseif ($order->payment_method === 'cod')
                <div class="mt-5 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3">
                    <p class="text-sm font-bold text-amber-900">Bayar di kasir</p>
                    <p class="text-[11px] text-amber-800 mt-1 leading-relaxed">
                        Silakan bayar di kasir saat mengambil pesanan. Tunjukkan nomor pesanan
                        <span class="font-bold">{{ $nomorPesanan }}</span>.
                    </p>
                    <p class="mt-2 text-sm font-bold text-amber-900">
                        Nominal di kasir: Rp{{ number_format($order->total_harga, 0, ',', '.') }}
                    </p>
                </div>
            @elseif ($order->payment_status === 'paid')
                <div class="mt-5 rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3">
                    <p class="text-sm font-bold text-emerald-900">Pembayaran berhasil</p>
                    <p class="text-[11px] text-emerald-800 mt-1 leading-relaxed">
                        Pembayaran sudah diterima. Pesanan Anda akan diproses oleh admin.
                    </p>
                </div>
            @elseif (in_array($order->payment_status, ['failed', 'expired'], true))
                <div class="mt-5 rounded-2xl border border-red-200 bg-red-50 px-4 py-3">
                    <p class="text-sm font-bold text-red-900">
                        {{ $order->payment_status === 'expired'
                            ? 'Pembayaran kedaluwarsa, pesanan dibatalkan'
                            : 'Pembayaran gagal, pesanan dibatalkan' }}
                    </p>
                    <p class="text-[11px] text-red-800 mt-1 leading-relaxed">
                        Silakan buat pesanan baru jika masih ingin memesan.
                    </p>
                </div>
            @endif
        </aside>
    </div>

    @if ($order->payment_method === 'online' && $order->payment_status === 'pending')
        <script src="https://app.sandbox.midtrans.com/snap/snap.js"
            data-client-key="{{ config('services.midtrans.client_key') }}"></script>
        <script>
            (function () {
                const payButton = document.getElementById('pay-button');
                const changeButton = document.getElementById('change-method-button');
                const checkButton = document.getElementById('check-status-button');
                const payMessage = document.getElementById('pay-message');

                const payUrl = '{{ route('orders.pay', $order) }}';
                const changeMethodUrl = '{{ route('orders.change-method', $order) }}';
                const statusUrl = '{{ route('orders.status', $order) }}';
                const csrfToken = '{{ csrf_token() }}';
                const pollIntervalMs = 5000;
                const maxAttempts = 24; // sekitar 2 menit
                const paymentDeadlineMs = @json($paymentDeadline?->getTimestampMs());
                const windowClosedOnLoad = @json($paymentWindowClosed);
                let polling = null;
                let reloadScheduled = false;

                function paymentWindowIsClosed() {
                    if (windowClosedOnLoad) return true;

                    return paymentDeadlineMs !== null && Date.now() >= paymentDeadlineMs;
                }

                function setBusy(busy) {
                    if (payButton) payButton.disabled = busy;
                    if (changeButton) changeButton.disabled = busy;
                }

                function setCheckButtonVisible(visible) {
                    if (!checkButton) return;
                    checkButton.style.display = visible ? 'inline-flex' : 'none';
                }

                function showUnconfirmed() {
                    if (payMessage) {
                        payMessage.textContent = 'Belum terkonfirmasi. Klik tombol di bawah untuk memeriksa lagi';
                    }
                    setCheckButtonVisible(true);
                }

                function showFinalStatus(paymentStatus) {
                    stopPolling();
                    setCheckButtonVisible(false);

                    // Status final hanya dari server; tombol pembayaran tidak boleh
                    // dipakai lagi sambil menunggu halaman dimuat ulang.
                    if (payButton) payButton.style.display = 'none';
                    if (changeButton) changeButton.style.display = 'none';

                    if (reloadScheduled) return;
                    reloadScheduled = true;

                    if (paymentStatus === 'paid') {
                        if (payMessage) payMessage.textContent = 'Pembayaran berhasil';
                    } else if (paymentStatus === 'failed') {
                        if (payMessage) payMessage.textContent = 'Pembayaran gagal, pesanan dibatalkan';
                    } else if (paymentStatus === 'expired') {
                        if (payMessage) payMessage.textContent = 'Pembayaran kedaluwarsa, pesanan dibatalkan';
                    } else if (payMessage) {
                        payMessage.textContent = 'Status pembayaran diperbarui.';
                    }

                    setTimeout(function () {
                        window.location.reload();
                    }, 2000);
                }

                async function fetchStatus() {
                    try {
                        const response = await fetch(statusUrl, {
                            headers: {
                                'Accept': 'application/json',
                            },
                        });

                        if (!response.ok) return null;

                        const data = await response.json();

                        if (data.payment_status && data.payment_status !== 'pending') {
                            return data.payment_status;
                        }
                    } catch (e) {
                        // Abaikan gangguan jaringan sementara; pemeriksaan berikutnya mencoba lagi.
                    }

                    return null;
                }

                function startPolling() {
                    if (polling) return;

                    setCheckButtonVisible(false);

                    let attempts = 0;

                    const tick = async function () {
                        attempts++;

                        const finalStatus = await fetchStatus();

                        if (finalStatus) {
                            polling = null;
                            showFinalStatus(finalStatus);
                            return;
                        }

                        if (attempts >= maxAttempts) {
                            polling = null;
                            showUnconfirmed();
                            return;
                        }

                        polling = setTimeout(tick, pollIntervalMs);
                    };

                    // Periksa segera, lalu ulangi tiap beberapa detik.
                    polling = setTimeout(tick, 0);
                }

                function stopPolling() {
                    if (polling) {
                        clearTimeout(polling);
                        polling = null;
                    }
                }

                function openSnap(token) {
                    window.snap.pay(token, {
                        onSuccess: function () {
                            // Status final tetap hanya dari server (webhook/Get Status);
                            // di sini hanya memantau.
                            payMessage.textContent = 'Menunggu konfirmasi pembayaran...';
                            startPolling();
                        },
                        onPending: function () {
                            payMessage.textContent = 'Menunggu konfirmasi pembayaran...';
                            startPolling();
                        },
                        onError: function () {
                            payMessage.textContent = 'Terjadi kesalahan pembayaran. Memeriksa status...';
                            startPolling();
                        },
                        onClose: function () {
                            if (payMessage) {
                                payMessage.textContent = paymentWindowIsClosed()
                                    ? 'Waktu pembayaran habis. Memeriksa status terakhir...'
                                    : 'Memeriksa status pembayaran...';
                            }

                            startPolling();
                        }
                    });
                }

                async function requestToken(url) {
                    const response = await fetch(url, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                        },
                    });

                    const data = await response.json().catch(() => ({}));

                    if (!response.ok || !data.token) {
                        if (response.status === 409) {
                            throw new Error(data.message || 'Pembayaran sudah diterima/sedang diproses');
                        }

                        if (response.status === 422) {
                            throw new Error(data.message || 'Permintaan tidak dapat diproses.');
                        }

                        throw new Error(data.message || 'Gagal memulai pembayaran. Silakan coba lagi.');
                    }

                    return data.token;
                }

                async function startPayment(url, busyText) {
                    stopPolling();
                    setBusy(true);
                    payMessage.textContent = busyText;

                    try {
                        const token = await requestToken(url);
                        openSnap(token);
                    } catch (e) {
                        payMessage.textContent = e.message || 'Gagal memulai pembayaran. Silakan coba lagi.';
                    } finally {
                        setBusy(false);
                    }
                }

                if (payButton) {
                    payButton.addEventListener('click', function () {
                        startPayment(payUrl, 'Memproses pembayaran...');
                    });
                }

                if (changeButton) {
                    changeButton.addEventListener('click', function () {
                        startPayment(changeMethodUrl, 'Menyiapkan metode pembayaran baru...');
                    });
                }

                if (checkButton) {
                    checkButton.addEventListener('click', async function () {
                        stopPolling();
                        checkButton.disabled = true;

                        if (payMessage) {
                            payMessage.textContent = 'Memeriksa status pembayaran...';
                        }

                        const finalStatus = await fetchStatus();

                        if (finalStatus) {
                            showFinalStatus(finalStatus);
                            return;
                        }

                        showUnconfirmed();
                        checkButton.disabled = false;
                    });
                }

                @if ($latestPayment !== null || $paymentWindowClosed)
                    // Saat pembeli kembali dari redirect e-wallet, jangan anggap
                    // sudah lunas: tampilkan status menunggu dan pantau status
                    // dari server sampai berubah. Bila jendela pembayaran sudah
                    // lewat, orders.status yang menyelesaikan pembatalan.
                    if (payMessage) {
                        payMessage.textContent = paymentWindowIsClosed()
                            ? 'Waktu pembayaran habis. Memeriksa status terakhir...'
                            : 'Menunggu konfirmasi pembayaran...';
                    }
                    startPolling();
                @endif
            })();
        </script>
    @endif

    <script>
        (function () {
            const statusUrl = '{{ route('orders.status', $order) }}';
            const orderNumber = @json($nomorPesanan);
            const intervalMs = 5000;
            const finalStatuses = ['selesai', 'dibatalkan'];
            let currentStatus = @json($order->order_status);
            let timer = null;

            const orderBadge = document.getElementById('order-status-badge');
            const paymentBadge = document.getElementById('payment-status-badge');
            const notice = document.getElementById('order-status-notice');
            const noticeTitle = document.getElementById('order-status-notice-title');
            const noticeText = document.getElementById('order-status-notice-text');

            const badgeClassList = [
                'bg-slate-100', 'text-slate-700', 'border-slate-200',
                'bg-amber-100', 'text-amber-900', 'border-amber-200',
                'bg-emerald-100', 'text-emerald-900', 'border-emerald-200',
                'bg-red-100', 'text-red-800', 'border-red-200',
            ];

            const orderStatusClasses = {
                'baru': 'bg-slate-100 text-slate-700 border-slate-200',
                'diproses': 'bg-amber-100 text-amber-900 border-amber-200',
                'siap_diambil': 'bg-amber-100 text-amber-900 border-amber-200',
                'selesai': 'bg-emerald-100 text-emerald-900 border-emerald-200',
                'dibatalkan': 'bg-red-100 text-red-800 border-red-200',
            };

            const paymentStatusClasses = {
                'paid': 'bg-emerald-100 text-emerald-900 border-emerald-200',
                'failed': 'bg-red-100 text-red-800 border-red-200',
                'expired': 'bg-red-100 text-red-800 border-red-200',
                'cod_pending': 'bg-amber-100 text-amber-900 border-amber-200',
                'pending': 'bg-slate-100 text-slate-700 border-slate-200',
            };

            const noticeClassList = [
                'border-amber-200', 'bg-amber-50', 'text-amber-900',
                'border-emerald-200', 'bg-emerald-50', 'text-emerald-900',
                'border-red-200', 'bg-red-50', 'text-red-900',
            ];

            const noticeStyles = {
                'diproses': 'border-amber-200 bg-amber-50 text-amber-900',
                'siap_diambil': 'border-emerald-200 bg-emerald-50 text-emerald-900',
                'selesai': 'border-emerald-200 bg-emerald-50 text-emerald-900',
                'dibatalkan': 'border-red-200 bg-red-50 text-red-900',
            };

            const noticeContent = {
                'diproses': ['Pesanan sedang diproses', 'Admin sedang menyiapkan pesanan Anda.'],
                'siap_diambil': [
                    'Pesanan siap diambil',
                    'Silakan ambil pesanan di kantin. Tunjukkan nomor pesanan ' + orderNumber + '.',
                ],
                'selesai': ['Pesanan selesai', 'Terima kasih telah memesan.'],
                'dibatalkan': [
                    'Pesanan dibatalkan',
                    'Pesanan ini tidak akan diproses. Hubungi admin bila perlu bantuan.',
                ],
            };

            function applyClasses(element, classList, className) {
                if (!element || !className) return;

                element.classList.remove(...classList);
                element.classList.add(...className.split(' '));
            }

            function applyNotice(status) {
                if (!notice) return;

                const content = noticeContent[status];

                if (!content) {
                    notice.classList.add('hidden');
                    return;
                }

                applyClasses(notice, noticeClassList, noticeStyles[status]);

                if (noticeTitle) noticeTitle.textContent = content[0];
                if (noticeText) noticeText.textContent = content[1];

                notice.dataset.status = status;
                notice.classList.remove('hidden');
            }

            function render(data) {
                if (data.order_status && data.order_status !== currentStatus) {
                    currentStatus = data.order_status;

                    if (orderBadge) {
                        orderBadge.textContent = data.label_status_pesanan || data.order_status;
                        orderBadge.dataset.status = data.order_status;
                        applyClasses(orderBadge, badgeClassList, orderStatusClasses[data.order_status]);
                    }

                    applyNotice(data.order_status);
                }

                if (data.payment_status && paymentBadge && paymentBadge.dataset.status !== data.payment_status) {
                    paymentBadge.dataset.status = data.payment_status;
                    paymentBadge.textContent = data.label_pembayaran || data.payment_status;
                    applyClasses(paymentBadge, badgeClassList, paymentStatusClasses[data.payment_status]);
                }

                if (data.is_final || finalStatuses.includes(currentStatus)) {
                    stop();
                }
            }

            async function tick() {
                try {
                    const response = await fetch(statusUrl, {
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

                if (!finalStatuses.includes(currentStatus)) {
                    schedule(intervalMs);
                }
            }

            function schedule(delay) {
                if (timer) {
                    clearTimeout(timer);
                    timer = null;
                }

                if (document.hidden) return;

                timer = setTimeout(tick, delay);
            }

            function stop() {
                if (timer) {
                    clearTimeout(timer);
                    timer = null;
                }
            }

            document.addEventListener('visibilitychange', function () {
                if (document.hidden) {
                    stop();

                    return;
                }

                if (!finalStatuses.includes(currentStatus)) {
                    schedule(0);
                }
            });

            if (!finalStatuses.includes(currentStatus)) {
                schedule(0);
            }
        })();
    </script>
</x-shop-layout>
