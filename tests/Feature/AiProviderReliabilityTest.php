<?php

namespace Tests\Feature;

use App\Exceptions\AiProviderSemanticValidationException;
use App\Models\AiProvider;
use App\Models\AiProviderLog;
use App\Models\User;
use App\Services\AIService;
use App\Services\AiProviderReliabilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiProviderReliabilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_cannot_store_untrusted_or_duplicate_provider_configuration(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'status' => 'active']);

        $this->actingAs($admin)
            ->post(route('admin.ai.providers.store'), [
                'name' => 'OpenAI',
                'api_endpoint' => 'https://api.groq.com/openai/v1',
                'api_key' => 'secret-key',
                'status' => 'active',
            ])
            ->assertSessionHasErrors('api_endpoint');

        $this->assertDatabaseCount('ai_providers', 0);

        AiProvider::create([
            'name' => 'OpenAI',
            'api_endpoint' => 'https://api.openai.com/v1',
            'api_key' => Crypt::encryptString('existing-key'),
            'status' => 'active',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.ai.providers.store'), [
                'name' => 'GPT',
                'api_endpoint' => 'https://api.openai.com/v1',
                'api_key' => 'second-key',
                'status' => 'active',
            ])
            ->assertSessionHasErrors('name');

        $this->assertDatabaseCount('ai_providers', 1);
    }

    public function test_connection_test_requires_a_schema_validated_nonce_response(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'status' => 'active']);
        $provider = AiProvider::create([
            'name' => 'OpenAI',
            'api_endpoint' => 'https://api.openai.com/v1',
            'api_key' => Crypt::encryptString('test-key'),
            'status' => 'active',
        ]);

        Http::fake(function ($request) {
            $prompt = (string) data_get($request->data(), 'messages.1.content', '');
            preg_match('/nonce ([a-z0-9]+)/', $prompt, $match);

            return Http::response([
                'choices' => [[
                    'finish_reason' => 'stop',
                    'message' => ['content' => json_encode([
                        'status' => 'ready',
                        'nonce' => $match[1] ?? 'wrong',
                    ])],
                ]],
            ], 200);
        });

        $this->actingAs($admin)
            ->post(route('admin.ai.providers.test', $provider))
            ->assertRedirect()
            ->assertSessionHas('message');

        $this->assertDatabaseHas('ai_provider_logs', [
            'provider_id' => $provider->id,
            'module' => 'provider_connection_test',
            'status' => 'success',
        ]);
    }

    public function test_connection_test_rejects_a_well_formed_response_with_the_wrong_nonce(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'status' => 'active']);
        $provider = AiProvider::create([
            'name' => 'OpenAI',
            'api_endpoint' => 'https://api.openai.com/v1',
            'api_key' => Crypt::encryptString('test-key'),
            'status' => 'active',
        ]);

        Http::fake(Http::response([
            'choices' => [[
                'finish_reason' => 'stop',
                'message' => ['content' => json_encode([
                    'status' => 'ready',
                    'nonce' => 'wrong-nonce',
                ])],
            ]],
        ], 200));

        $this->actingAs($admin)
            ->post(route('admin.ai.providers.test', $provider))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertDatabaseHas('ai_provider_logs', [
            'provider_id' => $provider->id,
            'module' => 'provider_connection_test',
            'status' => 'failed',
        ]);
    }

    public function test_circuit_breaker_opens_after_consecutive_failures_and_closes_after_success(): void
    {
        config()->set('services.ai_providers.circuit_breaker_enabled', true);
        config()->set('services.ai_providers.circuit_failure_threshold', 3);
        config()->set('services.ai_providers.circuit_cooldown_seconds', 120);

        foreach (range(1, 3) as $index) {
            AiProviderLog::create([
                'module' => 'feedback_generation',
                'endpoint' => 'openai',
                'response_time_ms' => 500 + $index,
                'status' => 'failed',
                'created_at' => now(),
            ]);
        }

        $policy = app(AiProviderReliabilityService::class);
        $this->assertTrue($policy->circuitState('openai', 'feedback_generation')['open']);

        AiProviderLog::create([
            'module' => 'feedback_generation',
            'endpoint' => 'openai',
            'response_time_ms' => 450,
            'status' => 'success',
            'created_at' => now(),
        ]);

        $this->assertFalse($policy->circuitState('openai', 'feedback_generation')['open']);
    }

    public function test_semantic_feedback_rejections_allow_correction_but_invalid_json_opens_the_circuit(): void
    {
        config()->set('services.ai_providers.circuit_breaker_enabled', true);
        config()->set('services.ai_providers.circuit_breaker_in_tests', true);
        config()->set('services.ai_providers.circuit_failure_threshold', 3);
        config()->set('services.ai_providers.circuit_cooldown_seconds', 120);
        AiProvider::create([
            'name' => 'OpenAI',
            'api_endpoint' => 'https://api.openai.com/v1',
            'api_key' => Crypt::encryptString('test-key'),
            'status' => 'active',
        ]);

        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;
            $content = $calls <= 4
                ? json_encode(['valid' => $calls === 4])
                : '{invalid json';

            return Http::response([
                'choices' => [[
                    'finish_reason' => 'stop',
                    'message' => ['content' => $content],
                ]],
            ]);
        });

        $call = new \ReflectionMethod(AIService::class, 'callStructuredProvider');
        $options = [
            'module' => 'feedback_smoke',
            'attempts' => 1,
            'require_finish_reason' => true,
            'response_validator' => static fn (array $response): bool => ($response['valid'] ?? false) === true,
        ];
        $policy = app(AiProviderReliabilityService::class);

        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                $call->invoke(null, 'openai', 'Return valid JSON.', $options);
                $this->fail('Semantically rejected feedback should fail validation.');
            } catch (AiProviderSemanticValidationException) {
                // A complete provider response failed the evidence gate.
            }
        }

        $this->assertDatabaseCount('ai_provider_logs', 3);
        $this->assertSame(3, AiProviderLog::where('module', 'feedback_smoke')->where('status', 'rejected')->count());
        $this->assertSame(0, $policy->circuitState('openai', 'feedback_smoke')['failure_count']);
        $this->assertFalse($policy->circuitState('openai', 'feedback_smoke')['open']);
        $this->assertSame(['valid' => true], $call->invoke(null, 'openai', 'Return valid JSON.', $options));

        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                $call->invoke(null, 'openai', 'Return valid JSON.', $options);
                $this->fail('Invalid provider JSON should fail.');
            } catch (\RuntimeException $error) {
                $this->assertStringContainsString('empty or invalid JSON', $error->getMessage());
            }
        }

        $this->assertSame(3, AiProviderLog::where('module', 'feedback_smoke')->where('status', 'failed')->count());
        $this->assertTrue($policy->circuitState('openai', 'feedback_smoke')['open']);
        $this->assertSame(7, $calls);
    }

    public function test_circuit_breaker_does_not_treat_empty_results_as_failures(): void
    {
        config()->set('services.ai_providers.circuit_breaker_enabled', true);
        config()->set('services.ai_providers.circuit_failure_threshold', 3);
        config()->set('services.ai_providers.circuit_cooldown_seconds', 120);

        foreach (range(1, 3) as $index) {
            AiProviderLog::create([
                'module' => 'speech_transcription',
                'endpoint' => 'openai',
                'response_time_ms' => 200 + $index,
                'status' => 'empty',
                'created_at' => now(),
            ]);
        }

        $state = app(AiProviderReliabilityService::class)
            ->circuitState('openai', 'speech_transcription');

        $this->assertFalse($state['open']);
        $this->assertSame(0, $state['failure_count']);
    }

    public function test_circuit_breaker_counts_only_newest_consecutive_explicit_failures(): void
    {
        config()->set('services.ai_providers.circuit_breaker_enabled', true);
        config()->set('services.ai_providers.circuit_failure_threshold', 3);
        config()->set('services.ai_providers.circuit_cooldown_seconds', 120);

        foreach (['failed', 'empty', 'failed', 'failed'] as $index => $status) {
            AiProviderLog::create([
                'module' => 'speech_transcription',
                'endpoint' => 'openai',
                'response_time_ms' => 300 + $index,
                'status' => $status,
                'created_at' => now(),
            ]);
        }

        $state = app(AiProviderReliabilityService::class)
            ->circuitState('openai', 'speech_transcription');

        $this->assertFalse($state['open']);
        $this->assertSame(2, $state['failure_count']);
    }
}
