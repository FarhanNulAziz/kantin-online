@php
    $inputClass = 'mt-1 block w-full border-slate-200 focus:border-emerald-500 focus:ring-emerald-500 rounded-xl shadow-sm';
    $labelClass = 'text-xs font-bold uppercase tracking-wider text-slate-500';
@endphp

<section>
    <header>
        <h2 class="text-lg font-extrabold text-forest-900">Informasi Profil</h2>
        <p class="mt-1 text-sm text-slate-500">Perbarui nama, nomor telepon, dan alamat email akun Anda.</p>
    </header>

    <form id="send-verification" method="post" action="{{ route('verification.send') }}">
        @csrf
    </form>

    <form method="post" action="{{ route('profile.update') }}" class="mt-6 space-y-5">
        @csrf
        @method('patch')

        <div>
            <x-input-label for="name" :value="__('Nama')" class="{{ $labelClass }}" />
            <x-text-input id="name" name="name" type="text" class="{{ $inputClass }}" :value="old('name', $user->name)"
                required autofocus autocomplete="name" />
            <x-input-error class="mt-2" :messages="$errors->get('name')" />
        </div>

        <div>
            <x-input-label for="no_hp" :value="__('No. HP')" class="{{ $labelClass }}" />
            <x-text-input id="no_hp" name="no_hp" type="tel" class="{{ $inputClass }}" :value="old('no_hp', $user->no_hp)"
                required autocomplete="tel" />
            <x-input-error class="mt-2" :messages="$errors->get('no_hp')" />
        </div>

        <div>
            <x-input-label for="email" :value="__('Email')" class="{{ $labelClass }}" />
            <x-text-input id="email" name="email" type="email" class="{{ $inputClass }}" :value="old('email', $user->email)"
                required autocomplete="username" />
            <x-input-error class="mt-2" :messages="$errors->get('email')" />

            @if ($user instanceof \Illuminate\Contracts\Auth\MustVerifyEmail && ! $user->hasVerifiedEmail())
                <div>
                    <p class="mt-2 text-sm text-slate-600">
                        Alamat email Anda belum terverifikasi.

                        <button form="send-verification"
                            class="rounded-md text-sm font-semibold text-emerald-700 underline hover:text-emerald-800 focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:ring-offset-2">
                            Klik di sini untuk mengirim ulang email verifikasi.
                        </button>
                    </p>

                    @if (session('status') === 'verification-link-sent')
                        <p class="mt-2 text-sm font-semibold text-emerald-700">
                            Tautan verifikasi baru telah dikirim ke alamat email Anda.
                        </p>
                    @endif
                </div>
            @endif
        </div>

        <div class="flex flex-wrap items-center gap-4">
            <x-primary-button class="rounded-full bg-emerald-600 px-5 py-2.5 font-bold hover:bg-emerald-700">
                Simpan Perubahan
            </x-primary-button>

            @if (session('status') === 'profile-updated')
                <p class="text-sm font-semibold text-emerald-700">Profil berhasil diperbarui.</p>
            @endif
        </div>
    </form>
</section>
