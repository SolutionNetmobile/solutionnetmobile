<?php

namespace App\Services\Ai;

/**
 * Prepares the data sent to Claude: plain text without HTML, e-mail addresses
 * and phone numbers always removed, amounts removed unless the function keeps
 * them (translations, social posts), names removed on request.
 */
class AiDataCleaner
{
    public const string EMAIL_PLACEHOLDER = '[e-mail retiré]';

    public const string PHONE_PLACEHOLDER = '[téléphone retiré]';

    public const string AMOUNT_PLACEHOLDER = '[montant retiré]';

    public const string NAME_PLACEHOLDER = '[nom retiré]';

    /**
     * Labelled plain-text fields; empty fields are left out.
     *
     * @param  array<string, string|null>  $fields
     */
    public function fields(array $fields, bool $keepPrices = false): string
    {
        return collect($fields)
            ->map(fn (?string $value): string => $this->clean($value, $keepPrices))
            ->filter(fn (string $value): bool => $value !== '')
            ->map(fn (string $value, string $label): string => "{$label} :\n{$value}")
            ->implode("\n\n");
    }

    public function clean(?string $value, bool $keepPrices = false): string
    {
        // Real tags only: strip_tags() would cut a review at « <3 ».
        $text = str_replace(['</p>', '<br>', '<br/>', '<br />', '</li>', '</h2>', '</h3>'], "\n", (string) $value);
        $text = (string) preg_replace(['~<!--.*?-->~s', '~<(script|style)\b[^>]*>.*?</\1\s*>~is', '~</?[a-z][a-z0-9-]*(?:\s[^<>]*)?/?>~i'], '', $text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $text = (string) preg_replace([
            '/[\w.+-]+@[\w-]+(\.[\w-]+)+/u',
            '/\+\d{1,3}[\s.-]?(?:\(0\)[\s.-]?)?\d(?:[\s.-]?\d){7,12}(?!\d)/u',
            '/(?<!\d)0[1-9](?:[\s.-]?\d{2}){4}(?!\d)/u',
        ], [self::EMAIL_PLACEHOLDER, self::PHONE_PLACEHOLDER, self::PHONE_PLACEHOLDER], $text);

        if (! $keepPrices) {
            $text = (string) preg_replace([
                '/\d[\d\s.,\x{202F}\x{A0}]*\s?(?:€|euros?|EUR|\$|HT|TTC)(?![\p{L}])/iu',
                '/(?:€|\$)\s?\d+(?:[.,]\d+)*/u',
            ], self::AMOUNT_PLACEHOLDER, $text);
        }

        return trim((string) preg_replace(["/[ \t]+/", "/\n{3,}/"], [' ', "\n\n"], $text));
    }

    /**
     * Remove a person's name from a text: the full name, then each part of
     * three letters or more, whole words only, case ignored.
     */
    public function withoutName(string $text, ?string $name): string
    {
        $name = trim((string) $name);

        if ($name === '') {
            return $text;
        }

        // Longest first: « Jean-Marc » is replaced whole before « Jean » and « Marc ».
        $parts = array_unique([
            $name,
            ...preg_split('/\s+/u', $name) ?: [],
            ...preg_split('/[\s.\-\']+/u', $name) ?: [],
        ]);
        $parts = array_filter($parts, fn (string $part): bool => mb_strlen($part) >= 3);
        usort($parts, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        foreach ($parts as $part) {
            $text = (string) preg_replace('/(?<![\p{L}\p{N}])'.preg_quote($part, '/').'(?![\p{L}\p{N}])/iu', self::NAME_PLACEHOLDER, $text);
        }

        return $text;
    }
}
