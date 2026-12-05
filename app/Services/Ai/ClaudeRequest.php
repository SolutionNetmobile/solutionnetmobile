<?php

namespace App\Services\Ai;

/**
 * One structured-output request to Claude (without the API key). The user
 * profile attributes a gateway customer's request to that customer.
 */
final readonly class ClaudeRequest
{
    /**
     * @param  array<int, AiImage>  $images
     * @param  array<string, mixed>  $schema  JSON Schema of the expected answer
     */
    public function __construct(
        public string $model,
        public string $system,
        public string $text,
        public array $images,
        public array $schema,
        public int $maxTokens,
        public string $effort,
        public ?string $userProfileId = null,
    ) {}
}
