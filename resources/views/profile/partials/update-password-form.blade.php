@php
    $inputClass = 'mt-1 block w-full border-slate-200 focus:border-emerald-500 focus:ring-emerald-500 rounded-xl shadow-sm';
    $labelClass = 'text-xs font-bold uppercase tracking-wider text-slate-500';
@endphp

<section>
    <header>
        <h2 class="text-lg font-extrabold text-forest-900">Ubah Kata Sandi</h2>
        <p class="mt-1 text-sm text-slate-500">Gunakan kata sandi yang panjang dan unik agar akun Anda tetap aman.</p>
    </header>

    <form method="post" action="{{ route('password.update') }}" class="mt-6 space-y-5">
        @csrf
        @method('put')

        <div>
            <x-input-label for="update_password_current_password" :value="__('Kata Sandi Saat Ini')" class="{{ $labelClass }}" />
            <x-password-input id="update_password_current_password" name="current_password" class="{{ $inputClass }}"
                autocomplete="current-password" />
            <x-input-error :messages="$errors->updatePassword->get('current_password')" class="mt-2" />
        </div>

        <div>
            <x-input-label for="update_password_password" :value="__('Kata Sandi Baru')" class="{{ $labelClass }}" />
            <x-password-input id="update_password_password" name="password" class="{{ $inputClass }}"
                autocomplete="new-password" />
            <x-input-error :messages="$errors->updatePassword->get('password')" class="mt-2" />
        </div>

        <div>
            <x-input-label for="update_password_password_confirmation" :value="__('Konfirmasi Kata Sandi Baru')"
                class="{{ $labelClass }}" />
            <x-password-input id="update_password_password_confirmation" name="password_confirmation" class="{{ $inputClass }}"
                autocomplete="new-password" />
            <x-input-error :messages="$errors->updatePassword->get('password_confirmation')" class="mt-2" />
        </div>

        <div class="flex flex-wrap items-center gap-4">
            <x-primary-button class="rounded-full bg-emerald-600 px-5 py-2.5 font-bold hover:bg-emerald-700">
                Simpan Kata Sandi
            </x-primary-button>

            @if (session('status') === 'password-updated')
                <p class="text-sm font-semibold text-emerald-700">Kata sandi berhasil diperbarui.</p>
            @endif
        </div>
    </form>
</section>
