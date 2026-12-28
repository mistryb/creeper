<?php

namespace App\Fetching;

/**
 * Whether a domain exists, so a typo is caught while the visitor is still
 * looking at the form and before anything is spent on it.
 */
class DomainLookup
{
    public function exists(string $host): bool
    {
        return gethostbynamel($host) !== false
            || (@dns_get_record($host, DNS_AAAA) ?: []) !== [];
    }
}
