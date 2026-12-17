<?php

namespace App\Rules;

use App\Services\TurnstileVerifier;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class Turnstile implements ValidationRule
{
    public const MESSAGE = 'Verifikasi keamanan gagal atau kedaluwarsa. Silakan muat ulang halaman lalu coba lagi.';

    public const REQUIRED_MESSAGE = 'Silakan selesaikan verifikasi keamanan terlebih dahulu.';

    public function __construct(
        private readonly ?TurnstileVerifier $verifier = null,
    ) {}

    /**
     * Aturan validasi yang dipakai bersama oleh form publik.
     *
     * Saat Turnstile dinonaktifkan, tidak ada aturan yang dijalankan sehingga
     * form dapat dipakai untuk development dan pengujian.
     *
     * @return array<int, mixed>
     */
    public static function validationRules(): array
    {
        return config('services.turnstile.enabled', true)
            ? ['required', 'string', new self]
            : [];
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $verifier = $this->verifier ?? app(TurnstileVerifier::class);

        if (! $verifier->verify(is_string($value) ? $value : null, request()->ip())) {
            $fail(self::MESSAGE);
        }
    }
}
