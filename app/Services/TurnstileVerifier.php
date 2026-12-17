<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Verifikasi token Cloudflare Turnstile di sisi server.
 *
 * Verifikasi bersifat fail-closed: token kosong, respons tidak sukses, atau
 * Cloudflare yang tidak dapat dihubungi selalu dianggap gagal. Secret key tidak
 * pernah dicatat ke log.
 */
class TurnstileVerifier
{
    public const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    public function enabled(): bool
    {
        return (bool) config('services.turnstile.enabled', true);
    }

    public function verify(?string $token, ?string $ip = null): bool
    {
        if (! $this->enabled()) {
            return true;
        }

        $token = trim((string) $token);

        if ($token === '') {
            return false;
        }

        $secret = (string) config('services.turnstile.secret_key');

        if ($secret === '') {
            Log::warning('Turnstile aktif tetapi TURNSTILE_SECRET_KEY belum diisi; verifikasi ditolak.', [
                'ip' => $ip,
            ]);

            return false;
        }

        try {
            $response = Http::asForm()
                ->connectTimeout(3)
                ->timeout(5)
                ->post(self::VERIFY_URL, array_filter([
                    'secret' => $secret,
                    'response' => $token,
                    'remoteip' => $ip,
                ], fn (mixed $value): bool => $value !== null && $value !== ''));

            if (! $response->successful()) {
                Log::warning('Cloudflare Turnstile mengembalikan status HTTP yang tidak sukses.', [
                    'ip' => $ip,
                    'status' => $response->status(),
                ]);

                return false;
            }

            $payload = $response->json();

            if (is_array($payload) && ($payload['success'] ?? false) === true) {
                return true;
            }

            Log::warning('Verifikasi Cloudflare Turnstile gagal.', [
                'ip' => $ip,
                'error_codes' => is_array($payload) ? ($payload['error-codes'] ?? []) : [],
            ]);

            return false;
        } catch (ConnectionException $e) {
            Log::warning('Cloudflare Turnstile tidak dapat dihubungi.', [
                'ip' => $ip,
                'error' => $e->getMessage(),
            ]);

            return false;
        } catch (Throwable $e) {
            Log::warning('Verifikasi Cloudflare Turnstile mengalami kendala.', [
                'ip' => $ip,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }
}
