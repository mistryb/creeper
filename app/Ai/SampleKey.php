<?php

namespace App\Ai;

use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * The key a landing page sample spends: the newest one for the configured
 * provider on the keyring of the account named in SAMPLE_KEY_OWNER.
 *
 * The environment names an account and not a key, so this keeps the rule that
 * keys only ever live, encrypted, on a keyring.
 */
class SampleKey
{
    public function find(): ?ApiKey
    {
        $owner = config('sample.key_owner');

        if (! is_string($owner) || trim($owner) === '') {
            return null;
        }

        return User::query()
            ->where('email', Str::lower(trim($owner)))
            ->first()
            ?->apiKeys()
            ->where('provider', config('sample.provider'))
            ->reorder()
            ->latest('id')
            ->first();
    }

    /**
     * Whether this install offers a sample at all.
     */
    public function isAvailable(): bool
    {
        return config('marketing.enabled') && $this->find() !== null;
    }
}
