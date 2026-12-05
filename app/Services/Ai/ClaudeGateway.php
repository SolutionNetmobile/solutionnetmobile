<?php

namespace App\Services\Ai;

/**
 * The site's only door to the Claude API (replaced by a fake in tests).
 */
interface ClaudeGateway
{
    /**
     * @throws ClaudeApiError when the API does not answer
     */
    public function send(#[\SensitiveParameter] string $apiKey, ClaudeRequest $request): ClaudeResponse;
}
