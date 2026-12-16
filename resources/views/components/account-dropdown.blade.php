@props(['roleLabel' => null])

@php
    $user = auth()->user();
    $initial = Illuminate\Support\Str::of($user->name)
        ->explode(' ')
        ->filter()
        ->map(fn ($word) => mb_strtoupper(mb_substr($word, 0, 1)))
        ->take(2)
        ->implode('');
    $role = $roleLabel ?? ($user->isAdmin() ? 'Administrator' : $user->email);
@endphp

<div x-data="{ open: false }" class="relative shrink-0" @click.outside="open = false" @keydown.escape="open = false">
    <button type="button" @click="open = !open" :aria-expanded="open.toString()" aria-haspopup="menu"
        aria-label="Buka menu akun {{ $user->name }}"
        x-ref="trigger"
        x-init="$watch('open', value => { if (! value) $refs.trigger.focus() })"
        class="flex items-center gap-2 rounded-full px-1 py-1 transition hover:bg-emerald-50 focus:outline-none focus:ring-2 focus:ring-emerald-500">
        <span
            class="w-9 h-9 rounded-full bg-emerald-100 text-emerald-700 flex items-center justify-center text-sm font-extrabold shrink-0">
            {{ $initial }}
        </span>
        {{ $slot }}
    </button>

    <div x-show="open" x-cloak x-transition role="menu" @keydown.tab.outside="open = false"
        class="absolute right-0 top-full z-50 mt-2 w-56 max-w-[calc(100vw-2rem)] origin-top-right rounded-2xl border border-emerald-100 bg-white p-2 shadow-xl shadow-emerald-900/10">
        <div class="border-b border-slate-100 px-3 py-2.5">
            <p class="truncate text-xs font-bold text-slate-800">{{ $user->name }}</p>
            <p class="mt-0.5 truncate text-[11px] text-slate-400">{{ $role }}</p>
        </div>
        <a href="{{ route('profile.edit') }}" role="menuitem"
            class="mt-1 flex items-center gap-2 rounded-xl px-3 py-2.5 text-xs font-semibold text-slate-700 transition hover:bg-emerald-50 hover:text-emerald-700 focus:outline-none focus:ring-2 focus:ring-emerald-500">
            <svg class="h-4 w-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM4 21a8 8 0 0116 0" stroke-linecap="round"
                    stroke-linejoin="round" stroke-width="1.8" />
            </svg>
            Profil
        </a>
        <div class="my-1 border-t border-slate-100" role="separator"></div>
        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button type="submit" role="menuitem"
                class="flex w-full items-center gap-2 rounded-xl px-3 py-2.5 text-left text-xs font-semibold text-slate-700 transition hover:bg-red-50 hover:text-red-700 focus:outline-none focus:ring-2 focus:ring-emerald-500">
                <svg class="h-4 w-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path d="M17 16l4-4-4-4m4 4H7m4-8H5a2 2 0 00-2 2v12a2 2 0 002 2h6"
                        stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" />
                </svg>
                Keluar
            </button>
        </form>
    </div>
</div>
