<?php

namespace App\Services\Ai;

/**
 * The application's only door to the Claude API (replaced by a fake in tests).
 */
interface ClaudeGateway
{
    /**
     * @throws ClaudeApiError when the API does not answer
     */
    public function send(#[\SensitiveParameter] string $apiKey, ClaudeRequest $request): ClaudeResponse;

    /**
     * Create an Anthropic user profile for a customer (not idempotent: call once
     * and store the id).
     *
     * @return string the profile id (uprof_…)
     *
     * @throws ClaudeApiError
     */
    public function createUserProfile(#[\SensitiveParameter] string $apiKey, string $name, string $referenceId): string;
}
