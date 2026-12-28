<?php

namespace App\Fetching;

/**
 * Reads a company's own website, to learn what it sells before looking for
 * whoever else sells it.
 */
class Homepage
{
    /**
     * What the site says about itself, or null when it could not be read or
     * said too little to be worth a model's time. Never a reason to fail:
     * there is still the web to search.
     */
    public function read(string $url): ?PageDigest
    {
        /** @var array<string, mixed> $fetching */
        $fetching = config('digest.fetch', []);

        try {
            $page = (new PageFetcher($fetching))->fetch($url);
        } catch (PageFetchFailed) {
            return null;
        }

        $digest = PageDigest::fromHtml(
            $page->html,
            (int) ($fetching['max_characters'] ?? 8000),
            DigestProfile::homepage(),
        );

        return $digest->isThin() ? null : $digest;
    }
}
