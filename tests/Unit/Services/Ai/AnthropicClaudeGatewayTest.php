<?php

namespace Tests\Unit\Services\Ai;

use App\Services\Ai\AiImage;
use App\Services\Ai\AnthropicClaudeGateway;
use App\Services\Ai\ClaudeApiError;
use App\Services\Ai\ClaudeRequest;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/**
 * The SDK talks to a mock HTTP handler: no request leaves the machine.
 */
class AnthropicClaudeGatewayTest extends TestCase
{
    /**
     * @var array<int, array<string, mixed>>
     */
    private array $history = [];

    public function test_sends_a_structured_output_request_with_the_site_key(): void
    {
        $gateway = $this->gateway([$this->messageResponse('end_turn', '{"fr":{"text":"Bonjour"}}')]);

        $response = $gateway->send($this->fakeKey(), $this->request());

        $this->assertSame('end_turn', $response->stopReason);
        $this->assertSame('{"fr":{"text":"Bonjour"}}', $response->text);
        $this->assertSame([120, 40, 10, 5], [$response->usage->inputTokens, $response->usage->outputTokens, $response->usage->cacheReadTokens, $response->usage->cacheWriteTokens]);
        $this->assertSame(0, $response->interruptedAttempts);

        $sent = $this->history[0]['request'];
        $body = json_decode((string) $sent->getBody(), true);

        $this->assertSame('https://api.anthropic.com/v1/messages', (string) $sent->getUri());
        $this->assertStringContainsString($this->fakeKey(), $sent->getHeaderLine('Authorization').$sent->getHeaderLine('X-Api-Key'));
        $this->assertSame('claude-haiku-5-5', $body['model']);
        $this->assertSame(1500, $body['max_tokens']);
        $this->assertSame('Consignes', $body['system']);
        $this->assertSame(['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => $this->schema()]], $body['output_config']);
        $this->assertArrayNotHasKey('thinking', $body);
        $this->assertSame('image', $body['messages'][0]['content'][0]['type']);
        $this->assertSame(['type' => 'base64', 'media_type' => 'image/png', 'data' => base64_encode('png-bytes')], $body['messages'][0]['content'][0]['source']);
        $this->assertSame(['type' => 'text', 'text' => 'Texte'], $body['messages'][0]['content'][1]);
        $this->assertFalse($sent->hasHeader('anthropic-user-profile-id'));
    }

    public function test_gateway_customer_request_is_attributed_to_its_user_profile(): void
    {
        $gateway = $this->gateway([$this->messageResponse('end_turn', '{"fr":{"text":"Bonjour"}}')]);

        $gateway->send($this->fakeKey(), $this->request(userProfileId: 'uprof_01Test'));

        $this->assertSame('uprof_01Test', $this->history[0]['request']->getHeaderLine('anthropic-user-profile-id'));
    }

    public function test_creates_a_user_profile_once_without_retrying(): void
    {
        $gateway = $this->gateway([new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'type' => 'user_profile',
            'id' => 'uprof_01Test',
            'access_type' => 'application',
            'created_at' => '2026-12-05T10:00:00Z',
            'updated_at' => '2026-12-05T10:00:00Z',
            'enforcement_actions' => [],
            'enforcement_status' => 'active',
            'external_user_details' => ['entity_type' => 'business', 'reference_id' => 'netmobile-client-7'],
            'metadata' => [],
            'name' => 'Restaurant Le Lavoir',
            'programs' => [],
        ]))]);

        $this->assertSame('uprof_01Test', $gateway->createUserProfile($this->fakeKey(), 'Restaurant Le Lavoir', 'netmobile-client-7'));

        $sent = $this->history[0]['request'];
        $body = json_decode((string) $sent->getBody(), true);
        $this->assertSame('https://api.anthropic.com/v1/user_profiles', (string) $sent->getUri());
        $this->assertSame('application', $body['access_type']);
        $this->assertSame('Restaurant Le Lavoir', $body['name']);
        $this->assertSame(['entity_type' => 'business', 'reference_id' => 'netmobile-client-7'], $body['external_user_details']);
    }

    public function test_user_profile_creation_is_not_retried_on_server_error(): void
    {
        $gateway = $this->gateway([
            new Response(529, ['Content-Type' => 'application/json'], json_encode(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']])),
            $this->messageResponse('end_turn', '{}'),
        ]);

        try {
            $gateway->createUserProfile($this->fakeKey(), 'Client', 'netmobile-client-1');
            $this->fail('A gateway error was expected.');
        } catch (ClaudeApiError) {
            $this->assertCount(1, $this->history);
        }
    }

    public function test_reads_the_refusal_category(): void
    {
        $gateway = $this->gateway([$this->messageResponse('refusal', '', ['type' => 'refusal', 'category' => 'cyber', 'explanation' => null])]);

        $response = $gateway->send($this->fakeKey(), $this->request());

        $this->assertSame('refusal', $response->stopReason);
        $this->assertSame('cyber', $response->refusalCategory);
    }

    public function test_counts_an_attempt_cut_off_in_transit_before_the_retry(): void
    {
        $gateway = $this->gateway([
            new NetworkTimeoutException('Operation timed out', new Request('POST', 'https://api.anthropic.com/v1/messages')),
            $this->messageResponse('end_turn', '{"fr":{"text":"Bonjour"}}'),
        ]);

        $response = $gateway->send($this->fakeKey(), $this->request());

        $this->assertSame(1, $response->interruptedAttempts);
        $this->assertCount(2, $this->history);
    }

    public function test_connection_failures_before_sending_are_not_counted(): void
    {
        $request = new Request('POST', 'https://api.anthropic.com/v1/messages');

        $this->assertFalse(AnthropicClaudeGateway::mayHaveReachedTheApi(new ConnectException('cURL error 6: Could not resolve host', $request)));
        $this->assertFalse(AnthropicClaudeGateway::mayHaveReachedTheApi(new ConnectTimeoutException('cURL error 28: Connection timed out', $request)));
        $this->assertTrue(AnthropicClaudeGateway::mayHaveReachedTheApi(new NetworkTimeoutException('cURL error 28: Operation timed out', $request)));
        $this->assertTrue(AnthropicClaudeGateway::mayHaveReachedTheApi(new NetworkException('cURL error 56: Recv failure', $request)));
    }

    public function test_api_error_becomes_a_technical_gateway_error(): void
    {
        $gateway = $this->gateway([
            new Response(400, ['Content-Type' => 'application/json'], json_encode([
                'type' => 'error',
                'error' => ['type' => 'invalid_request_error', 'message' => 'max_tokens: too large'],
            ])),
        ]);

        try {
            $gateway->send($this->fakeKey(), $this->request());
            $this->fail('A gateway error was expected.');
        } catch (ClaudeApiError $exception) {
            $this->assertStringContainsString('max_tokens: too large', $exception->getMessage());
            $this->assertStringNotContainsString($this->fakeKey(), $exception->getMessage());
            $this->assertSame(0, $exception->interruptedAttempts);
        }
    }

    /**
     * @param  array<int, mixed>  $queue
     */
    private function gateway(array $queue): AnthropicClaudeGateway
    {
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($this->history));

        return new AnthropicClaudeGateway('https://api.anthropic.com', 60, 1, new Client(['handler' => $stack]));
    }

    private function request(?string $userProfileId = null): ClaudeRequest
    {
        return new ClaudeRequest(
            model: 'claude-haiku-5-5',
            system: 'Consignes',
            text: 'Texte',
            images: [new AiImage('png-bytes', 'image/png', 200, 100)],
            schema: $this->schema(),
            maxTokens: 1500,
            effort: 'low',
            userProfileId: $userProfileId,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['fr' => ['type' => 'object', 'properties' => ['text' => ['type' => 'string']], 'required' => ['text'], 'additionalProperties' => false]],
            'required' => ['fr'],
            'additionalProperties' => false,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $stopDetails
     */
    private function messageResponse(string $stopReason, string $text, ?array $stopDetails = null): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_01Test',
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-haiku-5-5',
            'content' => $text === '' ? [] : [['type' => 'text', 'text' => $text]],
            'stop_reason' => $stopReason,
            'stop_sequence' => null,
            'stop_details' => $stopDetails,
            'usage' => [
                'input_tokens' => 120,
                'output_tokens' => 40,
                'cache_read_input_tokens' => 10,
                'cache_creation_input_tokens' => 5,
            ],
        ]));
    }

    /**
     * Built at runtime: a literal key-shaped string can be quarantined by the antivirus.
     */
    private function fakeKey(): string
    {
        return implode('-', ['sk', 'ant', 'test']).'-'.str_repeat('k', 32);
    }
}
