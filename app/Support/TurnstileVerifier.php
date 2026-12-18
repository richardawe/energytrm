<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Server-side check of a Cloudflare Turnstile token (free tier).
 *
 * The site key is public and rendered in the form; the secret key stays in the
 * server environment (TURNSTILE_SECRET_KEY). When no secret is configured the
 * check is skipped and one warning is logged per process, so this code can be
 * deployed before the keys are added.
 */
class TurnstileVerifier
{
    public const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    /** Name of the hidden field the Turnstile widget adds to the form. */
    public const FIELD = 'cf-turnstile-response';

    private static bool $warnedUnconfigured = false;

    public function passes(Request $request): bool
    {
        $secret = (string) config('services.turnstile.secret_key', '');

        if ($secret === '') {
            if (! self::$warnedUnconfigured) {
                self::$warnedUnconfigured = true;
                Log::warning('Turnstile secret key is not configured; form bot check is skipped.');
            }

            return true;
        }

        $token = $request->input(self::FIELD);
        if (! is_string($token) || $token === '' || strlen($token) > 2048) {
            return false;
        }

        try {
            $response = Http::asForm()
                ->timeout(5)
                ->post(self::VERIFY_URL, [
                    'secret'   => $secret,
                    'response' => $token,
                    'remoteip' => $request->ip(),
                ]);

            return $response->ok() && $response->json('success') === true;
        } catch (Throwable) {
            // Network or parse failure: treat as not verified.
            return false;
        }
    }
}
