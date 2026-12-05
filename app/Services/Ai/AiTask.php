<?php

namespace App\Services\Ai;

use Illuminate\Database\Eloquent\Model;

/**
 * What a feature asks Claude: instructions, data (from the database for the
 * agency site, from the request for the gateway), the JSON Schema of the answer
 * for one language, and the languages wanted (the site's by default).
 */
final readonly class AiTask
{
    /**
     * @param  array<string, mixed>  $localeSchema  object schema of the answer in one language
     * @param  array<int, AiImage>  $images
     * @param  array<string, string>|null  $locales  code => label; null for the site's languages
     */
    public function __construct(
        public string $feature,
        public string $instructions,
        public string $data,
        public array $localeSchema,
        public array $images = [],
        public ?Model $subject = null,
        public ?array $locales = null,
    ) {}
}
