<?php

namespace App\Mcp\Portfolio\Records;

/**
 * Hides who a person is. Always three stars, whatever the length, and whole
 * characters rather than bytes. An empty value is null.
 */
final class Masker
{
    /**
     * @param  'none'|'name'|'email'|'phone'|'text'  $how
     */
    public static function mask(string $how, string $value): ?string
    {
        if ($how === 'none') {
            return $value;
        }

        // Invisible characters would count as the "first character" of a name.
        $value = $how === 'text' ? $value : self::trim((string) preg_replace('/(?!\s)\p{C}/u', '', $value));

        if (self::trim($value) === '') {
            return null;
        }

        return match ($how) {
            'name' => self::name($value),
            'email' => self::email($value),
            'phone' => self::phone($value),
            'text' => self::text($value),
        };
    }

    /**
     * Jane van Doe -> J*** D***
     */
    private static function name(string $value): string
    {
        $words = preg_split('/[\s\p{Z}]+/u', $value) ?: [];
        $first = self::initial($words[0]);

        return count($words) > 1 ? $first.' '.self::initial($words[count($words) - 1]) : $first;
    }

    /**
     * jane@bbc.co.uk -> j***@b***.uk
     */
    private static function email(string $value): string
    {
        if (preg_match('/^([^\s\p{Z}@]+)@([^\s\p{Z}@]+)$/Du', $value, $parts) !== 1) {
            return '***';
        }

        $labels = array_values(array_filter(explode('.', $parts[2]), fn (string $label) => $label !== ''));

        if ($labels === []) {
            return '***';
        }

        return self::initial($parts[1]).'@'.self::initial($labels[0]).(count($labels) > 1 ? '.'.$labels[count($labels) - 1] : '');
    }

    /**
     * +1 416 555 0134 -> ***34
     */
    private static function phone(string $value): string
    {
        $digits = (string) preg_replace('/[^0-9]/', '', $value);

        return strlen($digits) < 7 ? '***' : '***'.substr($digits, -2);
    }

    /**
     * Free text, with emails and anything that looks like a phone number
     * taken out. Long numbers go too: hiding too much is fine, too little isn't.
     */
    private static function text(string $value): string
    {
        $value = (string) preg_replace('/[^\s\p{Z}@<>()\[\]{}"\',;:]+@[^\s\p{Z}@<>()\[\]{}"\',;:]*[^\s\p{Z}@<>()\[\]{}"\',;:.!?]/u', '[email]', $value);

        return (string) preg_replace('/\+?\(?\d(?:[\s\p{Z}().\/\p{Pd}]{0,3}\d){6,}/u', '[phone]', $value);
    }

    private static function initial(string $word): string
    {
        return mb_substr($word, 0, 1).'***';
    }

    private static function trim(string $value): string
    {
        return (string) preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $value);
    }
}
