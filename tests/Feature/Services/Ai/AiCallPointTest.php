<?php

namespace Tests\Feature\Services\Ai;

use App\Enums\AiCallStatus;
use App\Enums\Role;
use App\Models\AiCall;
use App\Models\AiConnection;
use App\Models\User;
use App\Services\Ai\AiAssistant;
use App\Services\Ai\AiRequestFailed;
use App\Services\Ai\AiTask;
use App\Services\Ai\ClaudeApiError;
use App\Services\Ai\ClaudeGateway;
use App\Services\Ai\ClaudeRequest;
use App\Services\Ai\ClaudeResponse;
use App\Services\Ai\TokenUsage;
use Database\Factories\AiCustomerFactory;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Log;
use Mockery\MockInterface;
use Tests\TestCase;

class AiCallPointTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_successful_call_returns_every_language_and_records_the_real_cost(): void
    {
        $this->connect(toneCharter: 'Ton chaleureux.', allowedFacts: 'Agence fondée en 2015');
        $editor = $this->user(Role::Editor);

        $this->mock(ClaudeGateway::class, function (MockInterface $gateway): void {
            $gateway->shouldReceive('send')->once()->withArgs(function (string $apiKey, ClaudeRequest $request): bool {
                return $apiKey === AiConnection::query()->sole()->api_key
                    && $request->model === 'claude-opus-5-5'
                    && $request->maxTokens === config('ai.features.seo.max_tokens')
                    && $request->effort === 'low'
                    && str_contains($request->system, 'Charte Netmobile')
                    && str_contains($request->system, config('ai.agency_charter')[0])
                    && str_contains($request->system, 'Ton chaleureux.')
                    && str_contains($request->system, 'Agence fondée en 2015')
                    && str_contains($request->text, "<donnees>\nCréation de sites\n</donnees>")
                    && $request->schema['required'] === ['fr'];
            })->andReturn($this->answer('{"fr":{"text":"  Proposition  "}}', new TokenUsage(1_000, 500)));
        });

        $answer = app(AiAssistant::class)->run($editor, $this->task());

        $this->assertSame(['fr' => ['text' => 'Proposition']], $answer);

        $call = AiCall::query()->sole();
        $this->assertSame(AiCallStatus::Succeeded, $call->status);
        $this->assertTrue($call->user->is($editor));
        // 1000 × $4 + 500 × $20 = $0.014 → 0.01288 €
        $this->assertSame('0.014000', $call->cost_usd);
        $this->assertSame('0.012880', $call->cost_eur);
    }

    public function test_call_beyond_the_cap_is_refused_before_reaching_claude(): void
    {
        $this->connect(capEur: 0.01);

        $this->mock(ClaudeGateway::class)->shouldNotReceive('send');

        $this->expectExceptionMessage('Budget IA du mois insuffisant');

        try {
            app(AiAssistant::class)->run($this->user(Role::Editor), $this->task());
        } finally {
            $this->assertSame(0, AiCall::query()->count());
        }
    }

    public function test_api_error_releases_the_reservation_and_hides_the_detail(): void
    {
        $this->connect();
        Log::spy();

        $this->mock(ClaudeGateway::class)->shouldReceive('send')->once()
            ->andThrow(new ClaudeApiError('Anthropic\Core\Exceptions\OverloadedException: Overloaded'));

        try {
            app(AiAssistant::class)->run($this->user(Role::Editor), $this->task());
            $this->fail('The request should have failed.');
        } catch (AiRequestFailed $exception) {
            $this->assertSame('Le service IA est momentanément indisponible. Réessayez dans quelques minutes.', $exception->getMessage());
        }

        $call = AiCall::query()->sole();
        $this->assertSame(AiCallStatus::Failed, $call->status);
        $this->assertSame('0.000000', $call->cost_eur);
        $this->assertStringContainsString('OverloadedException', $call->error_message);
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context): bool => $context['ai_call_id'] === $call->id && str_contains($context['error'], 'Overloaded'),
        );
    }

    public function test_attempts_cut_off_in_transit_keep_their_maximum_cost(): void
    {
        $this->connect();

        $this->mock(ClaudeGateway::class)->shouldReceive('send')->once()
            ->andThrow(new ClaudeApiError('APITimeoutException: timed out', interruptedAttempts: 2));

        try {
            app(AiAssistant::class)->run($this->user(Role::Editor), $this->task());
        } catch (AiRequestFailed) {
        }

        $call = AiCall::query()->sole();
        $this->assertSame(AiCallStatus::Failed, $call->status);
        $this->assertGreaterThan(0, (float) $call->cost_eur);
    }

    public function test_refusal_is_recorded_as_refused_with_its_real_cost(): void
    {
        $this->connect();

        $this->mock(ClaudeGateway::class)->shouldReceive('send')->once()
            ->andReturn(new ClaudeResponse('refusal', '', new TokenUsage(800, 3), refusalCategory: 'cyber'));

        try {
            app(AiAssistant::class)->run($this->user(Role::Editor), $this->task());
            $this->fail('The request should have failed.');
        } catch (AiRequestFailed $exception) {
            $this->assertSame('Claude a refusé de traiter cette demande. Reformulez le contenu ou rédigez ce texte vous-même.', $exception->getMessage());
        }

        $call = AiCall::query()->sole();
        $this->assertSame(AiCallStatus::Refused, $call->status);
        $this->assertSame('0.003260', $call->cost_usd);
        $this->assertStringContainsString('cyber', $call->error_message);
    }

    public function test_truncated_answer_asks_to_try_again(): void
    {
        $this->connect();

        $this->mock(ClaudeGateway::class)->shouldReceive('send')->once()
            ->andReturn($this->answer('{"fr":{"text":"Propos', new TokenUsage(800, 2000), 'max_tokens'));

        try {
            app(AiAssistant::class)->run($this->user(Role::Editor), $this->task());
            $this->fail('The request should have failed.');
        } catch (AiRequestFailed $exception) {
            $this->assertSame('La réponse de l’IA a été interrompue avant la fin. Relancez la demande.', $exception->getMessage());
        }

        $call = AiCall::query()->sole();
        $this->assertSame(AiCallStatus::Failed, $call->status);
        $this->assertSame(2000, $call->output_tokens);
    }

    public function test_unreadable_json_is_an_error(): void
    {
        $this->connect();

        $this->mock(ClaudeGateway::class)->shouldReceive('send')->once()
            ->andReturn($this->answer('{"fr":{"autre":"x"}}', new TokenUsage(800, 20)));

        $this->expectExceptionMessage('La réponse de l’IA est illisible. Relancez la demande.');

        try {
            app(AiAssistant::class)->run($this->user(Role::Editor), $this->task());
        } finally {
            $this->assertSame(AiCallStatus::Failed, AiCall::query()->sole()->status);
        }
    }

    public function test_user_without_the_ai_permission_is_refused_server_side(): void
    {
        $this->connect();
        $this->seed(RolesAndPermissionsSeeder::class);
        $editor = $this->user(Role::Editor);
        $editor->roles->first()->revokePermissionTo('ai.use');

        $this->mock(ClaudeGateway::class)->shouldNotReceive('send');

        $this->expectExceptionMessage('Vous n’avez pas accès aux fonctions IA.');

        app(AiAssistant::class)->run($editor->fresh(), $this->task());
    }

    public function test_inactive_user_is_refused(): void
    {
        $this->connect();
        $this->mock(ClaudeGateway::class)->shouldNotReceive('send');

        $this->expectExceptionMessage('Vous n’avez pas accès aux fonctions IA.');

        app(AiAssistant::class)->run($this->user(Role::Admin, active: false), $this->task());
    }

    public function test_site_without_connection_cannot_call(): void
    {
        AiConnection::factory()->withoutApiKey()->create();
        AiCustomerFactory::readyInternal();
        $this->mock(ClaudeGateway::class)->shouldNotReceive('send');

        $this->expectExceptionMessage('L’IA n’est pas raccordée');

        app(AiAssistant::class)->run($this->user(Role::Editor), $this->task());
    }

    public function test_too_long_content_is_refused_before_any_reservation(): void
    {
        $this->connect();
        $this->mock(ClaudeGateway::class)->shouldNotReceive('send');

        $this->expectExceptionMessage('Le contenu à traiter est trop long pour l’IA.');

        try {
            app(AiAssistant::class)->run($this->user(Role::Editor), $this->task(str_repeat('a', config('ai.features.seo.max_input_bytes') + 1)));
        } finally {
            $this->assertSame(0, AiCall::query()->count());
        }
    }

    private function connect(float $capEur = 2.0, ?string $toneCharter = null, ?string $allowedFacts = null): void
    {
        AiConnection::factory()->create();
        AiCustomerFactory::readyInternal([
            'monthly_cap_eur' => $capEur,
            'features' => ['seo' => 'claude-opus-5-5', 'excerpt' => 'claude-haiku-5-5', 'alt_text' => 'claude-haiku-5-5'],
            'tone_charter' => $toneCharter,
            'allowed_facts' => $allowedFacts,
        ]);
    }

    private function user(Role $role, bool $active = true): User
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        return User::factory()->state(['is_active' => $active])->withRole($role)->create();
    }

    private function task(string $data = 'Création de sites'): AiTask
    {
        return new AiTask(
            feature: 'seo',
            instructions: 'Rédige une phrase.',
            data: $data,
            localeSchema: [
                'type' => 'object',
                'properties' => ['text' => ['type' => 'string']],
                'required' => ['text'],
                'additionalProperties' => false,
            ],
        );
    }

    private function answer(string $json, TokenUsage $usage, string $stopReason = 'end_turn'): ClaudeResponse
    {
        return new ClaudeResponse($stopReason, $json, $usage);
    }
}
