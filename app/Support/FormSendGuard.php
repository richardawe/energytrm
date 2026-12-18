<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Limits what a public form can send to an address a stranger typed in:
 *
 *  - never to a suppressed (unsubscribed / bounced / do-not-contact) address,
 *  - never to an address that fails EmailAddressChecker,
 *  - at most one send per address per form per 24 hours,
 *  - at most N sends per form per rolling hour across the whole site (FORM_HOURLY_CAP).
 *
 * Addresses are stored only as SHA-256 hashes of the lower-cased address.
 * Callers must answer the visitor the same way whatever this returns.
 */
class FormSendGuard
{
    public const DEFAULT_HOURLY_CAP = 30;
    public const ADDRESS_WINDOW_SECONDS = 86400;

    public function __construct(private EmailAddressChecker $checker)
    {
    }

    /**
     * Run every check and, if all pass, reserve this address for the next 24 hours.
     * Returns false when nothing should be sent. Call recordSend() after a real send,
     * or release() if in the end nothing was sent.
     */
    public function reserve(string $form, ?string $email): bool
    {
        if ($email !== null) {
            if ($this->isSuppressed($email) || ! $this->checker->isDeliverable($email)) {
                return false;
            }
        }

        if ($this->overHourlyCap($form)) {
            return false;
        }

        if ($email !== null) {
            // Cache::add is atomic: a repeat (or concurrent) submit for the same address gets false.
            return Cache::add($this->addressKey($form, $email), now()->timestamp, self::ADDRESS_WINDOW_SECONDS);
        }

        return true;
    }

    /** Undo reserve() when nothing was actually sent (e.g. unknown address). */
    public function release(string $form, ?string $email): void
    {
        if ($email !== null) {
            Cache::forget($this->addressKey($form, $email));
        }
    }

    /** Count one real send towards the form's hourly cap. */
    public function recordSend(string $form): void
    {
        $key = $this->bucketKey($form, now()->format('YmdHi'));
        Cache::add($key, 0, 3900);
        Cache::increment($key);
    }

    public function hourlyCap(): int
    {
        $cap = (int) config('services.form_guard.hourly_cap', self::DEFAULT_HOURLY_CAP);

        return $cap > 0 ? $cap : self::DEFAULT_HOURLY_CAP;
    }

    public function sendsInLastHour(string $form): int
    {
        $now = now();
        $keys = [];
        for ($i = 0; $i < 60; $i++) {
            $keys[] = $this->bucketKey($form, $now->copy()->subMinutes($i)->format('YmdHi'));
        }

        return (int) array_sum(array_map('intval', Cache::many($keys)));
    }

    public function isSuppressed(string $email): bool
    {
        return User::query()
            ->whereRaw('LOWER(email) = ?', [strtolower(trim($email))])
            ->whereNotNull('email_suppressed_at')
            ->exists();
    }

    private function overHourlyCap(string $form): bool
    {
        if ($this->sendsInLastHour($form) < $this->hourlyCap()) {
            return false;
        }

        // One log line per form per hour, not one per blocked request.
        if (Cache::add('form-guard:'.$form.':cap-logged:'.now()->format('YmdH'), 1, 3600)) {
            Log::warning("Form '{$form}' reached its hourly send cap; further sends are suppressed.");
        }

        return true;
    }

    private function addressKey(string $form, string $email): string
    {
        return 'form-guard:'.$form.':addr:'.hash('sha256', strtolower(trim($email)));
    }

    private function bucketKey(string $form, string $minute): string
    {
        return 'form-guard:'.$form.':sent:'.$minute;
    }
}
