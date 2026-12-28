<?php

namespace App\Http\Requests;

use App\Fetching\DomainLookup;
use App\Rules\PublicUrl;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A visitor's website, typed however they type it. Whatever page of it they
 * pasted, the company is at the front, so only the address of the site is
 * kept — which also keeps anything private in a pasted link out of the
 * database and out of analytics.
 */
class StoreSampleCreepRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $typed = $this->input('website');

        if (! is_string($typed) || trim($typed) === '') {
            return;
        }

        $typed = trim($typed);
        $parts = parse_url(preg_match('#^[a-z][a-z0-9+.-]*://#i', $typed) === 1 ? $typed : "https://{$typed}");

        if ($parts === false || ! isset($parts['host'])) {
            return;
        }

        $scheme = strtolower($parts['scheme'] ?? 'https');

        $this->merge(['website' => $scheme.'://'.rtrim(mb_strtolower($parts['host']), '.')]);
    }

    /**
     * @return array<string, array<int, ValidationRule|Closure|string>>
     */
    public function rules(DomainLookup $domains): array
    {
        return [
            'website' => [
                'bail',
                'required',
                'string',
                'max:255',
                // A real site has a name with a dot in it. An IP address is
                // public enough to fetch but nobody's company.
                'regex:#^https?://([^\s/.:@]+\.)+[^\s/.:@\d][^\s/.:@]+$#iu',
                new PublicUrl,
                function (string $attribute, mixed $value, Closure $fail) use ($domains): void {
                    if (! $domains->exists((string) parse_url((string) $value, PHP_URL_HOST))) {
                        $fail('We could not find that website. Check the spelling?');
                    }
                },
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'website.required' => 'Type in your website first.',
            'website.regex' => 'That does not look like a website. Try something like acme.com.',
        ];
    }
}
