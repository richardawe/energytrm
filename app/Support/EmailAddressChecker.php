<?php

namespace App\Support;

use Closure;

/**
 * Cheap, free checks that an address is worth emailing:
 * syntax, a small disposable-domain list, and an MX lookup (A/AAAA fallback).
 * Any DNS error counts as "do not send".
 */
class EmailAddressChecker
{
    /** Common throwaway-mail domains. Kept short on purpose; extend as needed. */
    public const DISPOSABLE_DOMAINS = [
        '10minutemail.com', '20minutemail.com', 'anonaddy.me', 'burnermail.io',
        'discard.email', 'dispostable.com', 'emailondeck.com', 'fakeinbox.com',
        'getairmail.com', 'getnada.com', 'guerrillamail.com', 'guerrillamail.net',
        'guerrillamail.org', 'guerrillamailblock.com', 'harakirimail.com',
        'inboxkitten.com', 'maildrop.cc', 'mailinator.com', 'mailinator.net',
        'mailnesia.com', 'mintemail.com', 'moakt.com', 'mohmal.com', 'mytemp.email',
        'nada.email', 'sharklasers.com', 'spam4.me', 'spamgourmet.com',
        'temp-mail.io', 'temp-mail.org', 'tempail.com', 'tempmail.dev',
        'tempmail.net', 'tempmailo.com', 'tempr.email', 'throwawaymail.com',
        'trashmail.com', 'trashmail.de', 'yopmail.com', 'yopmail.fr', 'yopmail.net',
    ];

    /** @var Closure(string): bool */
    private Closure $mailHostResolver;

    /**
     * @param  (Closure(string): bool)|null  $mailHostResolver  returns true when the domain can receive mail
     */
    public function __construct(?Closure $mailHostResolver = null)
    {
        $this->mailHostResolver = $mailHostResolver ?? fn (string $domain): bool => self::domainHasMailHost($domain);
    }

    public function isDeliverable(string $email): bool
    {
        $email = trim($email);

        if ($email === '' || strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }

        $domain = strtolower(substr(strrchr($email, '@'), 1));
        if ($domain === '' || $this->isDisposable($domain)) {
            return false;
        }

        return ($this->mailHostResolver)($domain);
    }

    public function isDisposable(string $domain): bool
    {
        $domain = strtolower(rtrim($domain, '.'));

        foreach (self::DISPOSABLE_DOMAINS as $blocked) {
            if ($domain === $blocked || str_ends_with($domain, '.'.$blocked)) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when the domain publishes a usable MX record, or (no MX at all) an A/AAAA record.
     * A "null MX" (RFC 7505) or any lookup error means no.
     */
    public static function domainHasMailHost(string $domain): bool
    {
        $domain = rtrim($domain, '.').'.';

        $mx = @dns_get_record($domain, DNS_MX);
        if ($mx === false) {
            return false;
        }

        if ($mx !== []) {
            foreach ($mx as $record) {
                $target = rtrim((string) ($record['target'] ?? ''), '.');
                if ($target !== '') {
                    return true;
                }
            }

            return false; // only null MX records: domain accepts no mail
        }

        $a = @dns_get_record($domain, DNS_A | DNS_AAAA);

        return is_array($a) && $a !== [];
    }
}
