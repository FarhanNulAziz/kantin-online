@if (config('services.turnstile.enabled'))
    @once
        <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
        <script>
            document.addEventListener('pageshow', function (event) {
                if (!event.persisted || !window.turnstile) {
                    return;
                }

                document.querySelectorAll('.cf-turnstile').forEach(function (widget) {
                    window.turnstile.reset(widget);
                });
            });
        </script>
    @endonce

    <div class="mt-4">
        <div class="cf-turnstile" data-sitekey="{{ config('services.turnstile.site_key') }}" data-language="id"
            data-theme="light"></div>
        @error('cf-turnstile-response')
            <p class="mt-2 text-sm text-red-600">{{ $message }}</p>
        @enderror
    </div>
@endif
