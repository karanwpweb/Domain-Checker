<?php

namespace App\Services\Normalization;

/**
 * Pure function, no I/O — mirrors QualificationEngine's testability requirement.
 * Pipeline order matches task(20260819-055811).md §3 / PLAN.md §7 exactly.
 *
 * Subdomains always roll up to the registrable domain (blog.example.com -> example.com).
 * That's a default, not a spec requirement — PLAN.md §11 open question #5 flags this as
 * unresolved; change suffixLength()/slicing below if the answer turns out to be "no."
 */
final class DomainNormalizer
{
    public function __construct(
        private readonly PublicSuffixList $suffixList = new PublicSuffixList,
    ) {
    }

    public function normalize(string $raw): NormalizationResult
    {
        $value = $this->stripInvisibleCharsAndQuotes($raw);

        if ($value === '') {
            return NormalizationResult::rejected('empty_input');
        }

        if (str_contains($value, '@')) {
            return NormalizationResult::rejected('email_not_domain');
        }

        $value = mb_strtolower($value);
        $value = preg_replace('#^[a-z][a-z0-9+.\-]*://#', '', $value) ?? $value;

        $hostPart = preg_split('/[\/?#]/', $value, 2)[0];

        // Only a single colon means "host:port" — an IPv6 literal has several and
        // must be left alone so it still parses as an IP below, not mangled first.
        if (substr_count($hostPart, ':') === 1) {
            $hostPart = preg_replace('/:\d+$/', '', $hostPart) ?? $hostPart;
        }

        $hostPart = preg_replace('/^www\./', '', $hostPart) ?? $hostPart;
        $hostPart = rtrim($hostPart, '.');

        if ($hostPart === '') {
            return NormalizationResult::rejected('empty_input');
        }

        if ($this->isIpAddress($hostPart)) {
            return NormalizationResult::rejected('ip_address_not_domain');
        }

        if ($hostPart === 'localhost' || str_ends_with($hostPart, '.local')) {
            return NormalizationResult::rejected('non_public_host');
        }

        $ascii = idn_to_ascii($hostPart, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        if ($ascii === false) {
            return NormalizationResult::rejected('invalid_domain_syntax');
        }
        $hostPart = $ascii;

        if (! $this->isSyntacticallyValid($hostPart)) {
            return NormalizationResult::rejected('invalid_domain_syntax');
        }

        $labels = explode('.', $hostPart);

        if (count($labels) < 2) {
            return NormalizationResult::rejected('bare_tld_not_domain');
        }

        $suffixLength = $this->suffixList->suffixLength($labels);

        if (count($labels) <= $suffixLength) {
            return NormalizationResult::rejected('bare_tld_not_domain');
        }

        $registrable = implode('.', array_slice($labels, -($suffixLength + 1)));

        return NormalizationResult::ok($registrable);
    }

    private function stripInvisibleCharsAndQuotes(string $value): string
    {
        $value = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $value) ?? $value;

        return trim($value, " \t\n\r\0\x0B\"'");
    }

    private function isIpAddress(string $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_IP) !== false;
    }

    private function isSyntacticallyValid(string $hostPart): bool
    {
        if (strlen($hostPart) > 253) {
            return false;
        }

        foreach (explode('.', $hostPart) as $label) {
            if ($label === '' || strlen($label) > 63) {
                return false;
            }
            if (! preg_match('/^[a-z0-9]([a-z0-9\-]*[a-z0-9])?$/', $label)) {
                return false;
            }
        }

        return true;
    }
}
