<?php

namespace App\Services\Ai;

use Anthropic\Client;
use Anthropic\Core\Exceptions\AnthropicException;
use Anthropic\Messages\Message;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Claude API through the official SDK: the caller's key, a bounded timeout,
 * the SDK's own retries, structured outputs only, and the customer's user
 * profile on gateway requests.
 */
class AnthropicClaudeGateway implements ClaudeGateway
{
    /**
     * @param  ClientInterface|null  $httpClient  replaces the Guzzle client (tests only)
     */
    public function __construct(
        private readonly string $baseUrl,
        private readonly float $timeoutSeconds,
        private readonly int $maxRetries,
        private readonly ?ClientInterface $httpClient = null,
    ) {}

    public function send(#[\SensitiveParameter] string $apiKey, ClaudeRequest $request): ClaudeResponse
    {
        $interruptedAttempts = 0;

        // Runs once per attempt: an attempt cut off after the request was sent may have been billed.
        $countInterruptedAttempts = function (RequestInterface $httpRequest, callable $next) use (&$interruptedAttempts): ResponseInterface {
            try {
                return $next($httpRequest);
            } catch (Throwable $exception) {
                if (self::mayHaveReachedTheApi($exception)) {
                    $interruptedAttempts++;
                }

                throw $exception;
            }
        };

        // Explicit key and base URL: no environment variable or local profile is ever used.
        $client = new Client(
            apiKey: $apiKey,
            baseUrl: $this->baseUrl,
            requestOptions: [
                'transporter' => $this->httpClient ?? new GuzzleClient(['timeout' => $this->timeoutSeconds, 'connect_timeout' => 10]),                'maxRetries' => $this->maxRetries,
                'middleware' => [$countInterruptedAttempts],
            ],
            openTelemetry: false,
        );

        try {
            $message = $client->messages->create(
                maxTokens: $request->maxTokens,
                messages: [['role' => 'user', 'content' => $this->content($request)]],
                model: $request->model,
                outputConfig: [
                    'effort' => $request->effort,
                    'format' => ['type' => 'json_schema', 'schema' => $request->schema],
                ],
                system: $request->system,
                userProfileID: $request->userProfileId,
            );
        } catch (AnthropicException $exception) {
            throw new ClaudeApiError($exception::class.': '.$exception->getMessage(), $interruptedAttempts, $exception);
        }

        return $this->toResponse($message, $interruptedAttempts);
    }

    public function createUserProfile(#[\SensitiveParameter] string $apiKey, string $name, string $referenceId): string
    {
        // No retry: creating a profile is not idempotent, a retry could create a second one.
        $client = new Client(
            apiKey: $apiKey,
            baseUrl: $this->baseUrl,
            requestOptions: [
                'transporter' => $this->httpClient ?? new GuzzleClient(['timeout' => 15, 'connect_timeout' => 10]),
                'maxRetries' => 0,
            ],
            openTelemetry: false,
        );

        try {
            // application: Netmobile sells a product built on the API (not raw resold inference).
            return $client->userProfiles->create(
                accessType: 'application',
                externalUserDetails: ['entityType' => 'business', 'referenceID' => $referenceId],
                name: $name,
            )->id;
        } catch (AnthropicException $exception) {
            throw new ClaudeApiError($exception::class.': '.$exception->getMessage(), 0, $exception);
        }
    }

    /**
     * False only when the failure happened before the request reached the API:
     * Guzzle raises ConnectException (and its ConnectTimeoutException) for DNS,
     * refused or timed-out connections and TLS handshakes. Any other cut-off
     * counts, since the API may have billed the generation.
     */
    public static function mayHaveReachedTheApi(Throwable $exception): bool
    {
        return ! $exception instanceof ConnectException;
    }

    /**
     * Images first, then the text (recommended order for vision).
     *
     * @return array<int, array<string, mixed>>
     */
    private function content(ClaudeRequest $request): array
    {
        $blocks = [];

        foreach ($request->images as $image) {
            $blocks[] = [
                'type' => 'image',
                'source' => ['type' => 'base64', 'mediaType' => $image->mediaType, 'data' => base64_encode($image->data)],
            ];
        }

        $blocks[] = ['type' => 'text', 'text' => $request->text];

        return $blocks;
    }

    private function toResponse(Message $message, int $interruptedAttempts): ClaudeResponse
    {
        $text = '';

        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $text .= $block->text;
            }
        }

        return new ClaudeResponse(
            stopReason: $message->stopReason,
            text: $text,
            usage: new TokenUsage(
                inputTokens: $message->usage->inputTokens,
                outputTokens: $message->usage->outputTokens,
                cacheReadTokens: $message->usage->cacheReadInputTokens ?? 0,
                cacheWriteTokens: $message->usage->cacheCreationInputTokens ?? 0,
            ),
            refusalCategory: $message->stopDetails?->category,
            interruptedAttempts: $interruptedAttempts,
        );
    }
}
