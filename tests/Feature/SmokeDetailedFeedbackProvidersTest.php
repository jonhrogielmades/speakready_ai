<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SmokeDetailedFeedbackProvidersTest extends TestCase
{
    use RefreshDatabase;

    private array $originalEnvironment = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'OPENAI_API_KEY' => 'openai_test_token',
            'GEMINI_API_KEY' => 'gemini_test_token',
            'GROQ_API_KEY' => '',
            'COHERE_API_KEY' => '',
            'AI_DETAILED_REVIEW_PROVIDER_PRIORITY' => 'openai,gemini,groq,cohere',
            'AI_DETAILED_REVIEW_MAX_PROVIDERS' => '1',
        ] as $key => $value) {
            $this->originalEnvironment[$key] = getenv($key);
            putenv("{$key}={$value}");
            $_ENV[$key] = $_SERVER[$key] = $value;
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->originalEnvironment as $key => $value) {
            if ($value === false) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
            } else {
                putenv("{$key}={$value}");
                $_ENV[$key] = $_SERVER[$key] = $value;
            }
        }

        parent::tearDown();
    }

    public function test_capped_cascade_names_excluded_configured_providers_without_exposing_keys(): void
    {
        Http::fake(fn () => Http::response(['error' => ['message' => 'Unavailable']], 503));

        $exitCode = Artisan::call('ai:smoke-detailed-feedback', ['--answer-only' => true]);
        $output = Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Selected providers: openai', $output);
        $this->assertStringContainsString('Provider cascade capped at 1; excluded configured providers: gemini', $output);
        $this->assertStringContainsString('Set AI_DETAILED_REVIEW_MAX_PROVIDERS=0 in Dokploy and redeploy', $output);
        $this->assertStringNotContainsString('openai_test_token', $output);
        $this->assertStringNotContainsString('gemini_test_token', $output);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'api.openai.com'));
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'generativelanguage.googleapis.com'));
    }

    public function test_explicit_provider_check_does_not_warn_about_the_cascade_cap(): void
    {
        Http::fake(fn () => Http::response(['error' => ['message' => 'Unavailable']], 503));

        Artisan::call('ai:smoke-detailed-feedback', ['--provider' => 'gemini', '--answer-only' => true]);
        $output = Artisan::output();

        $this->assertStringContainsString('Selected providers: gemini', $output);
        $this->assertStringNotContainsString('Provider cascade capped at', $output);
    }
}
