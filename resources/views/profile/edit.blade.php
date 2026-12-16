@php($layout = $user->isAdmin() ? 'admin-layout' : 'shop-layout')

<x-dynamic-component :component="$layout" title="Profil · Kantin Online">
    <section class="mb-6">
        <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight text-forest-900">Profil Saya</h1>
        <p class="mt-1 text-sm text-slate-500">Kelola informasi akun dan kata sandi Anda.</p>
    </section>

    <div class="mx-auto max-w-3xl space-y-6">
        <section class="rounded-2xl border border-emerald-100 bg-white p-5 shadow-sm sm:p-8">
            @include('profile.partials.update-profile-information-form')
        </section>

        <section class="rounded-2xl border border-emerald-100 bg-white p-5 shadow-sm sm:p-8">
            @include('profile.partials.update-password-form')
        </section>
    </div>
</x-dynamic-component>
