@props(['title' => null])

<!DOCTYPE html>
<html lang="id">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>{{ $title ? $title . ' — Kantin Online' : 'Kantin Online' }}</title>

        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">

        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="font-jakarta bg-[#F0FDF4] text-slate-800 antialiased min-h-screen selection:bg-emerald-200">
        <div class="min-h-screen flex flex-col justify-center items-center px-4 py-8 sm:py-12">
            <a href="/" class="flex items-center gap-3">
                <div class="w-11 h-11 rounded-2xl bg-gradient-to-tr from-emerald-600 to-emerald-400 flex items-center justify-center text-white shadow-md shadow-emerald-500/20">
                    <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" viewBox="0 0 24 24" aria-hidden="true">
                        <path d="M12 2a9 9 0 0 1 9 9v1a8 8 0 0 1-8 8H11a8 8 0 0 1-8-8v-1a9 9 0 0 1 9-9z" />
                        <path d="M7 12a5 5 0 0 0 10 0" />
                        <path d="M12 2v4" />
                    </svg>
                </div>
                <span class="text-xl font-extrabold tracking-tight text-forest-900">Kantin Online</span>
            </a>

            <div class="w-full max-w-md mt-6 px-6 py-6 sm:px-8 bg-white rounded-2xl shadow-sm border border-emerald-100">
                {{ $slot }}
            </div>
        </div>
    </body>
</html>
