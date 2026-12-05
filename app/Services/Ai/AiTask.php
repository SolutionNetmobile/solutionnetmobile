<?php

namespace App\Services\Ai;

use Illuminate\Database\Eloquent\Model;

/**
 * What a site feature asks Claude: instructions, data taken from the database,
 * and the JSON Schema of the answer for one language.
 */
final readonly class AiTask
{
    /**
     * @param  array<string, mixed>  $localeSchema  object schema of the answer in one language
     * @param  array<int, AiImage>  $images
     */
    public function __construct(
        public string $feature,
        public string $instructions,
        public string $data,
        public array $localeSchema,
        public array $images = [],
        public ?Model $subject = null,
    ) {}
}
