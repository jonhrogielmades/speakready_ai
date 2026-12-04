<?php

namespace Tests\Unit;

use App\Services\AIService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use ReflectionMethod;
use Tests\TestCase;

class StructuredProviderSamplingTest extends TestCase
{
    use RefreshDatabase;

    public function test_structured_calls_request_zero_temperature_where_the_model_supports_it(): void
    {
        $cases = [
            ['openai', 'gpt-4o-mini', 'callOpenAI'],
            ['gemini', 'gemini-2.0-flash', 'callGemini'],
            ['cohere', 'command-a', 'callCohere'],
            ['groq', 'openai/gpt-oss-120b', 'callGroq'],
        ];

        foreach ($cases as [$provider, $model, $method]) {
            Http::fake(fn () => Http::response($this->providerResponse(), 200));
            config()->set("services.{$provider}.api_key", 'test-key');
            config()->set("services.{$provider}.model", $model);
            $key = strtoupper($provider).'_MODEL';
            $original = getenv($key);
            $originalEnv = $_ENV[$key] ?? null;
            $originalServer = $_SERVER[$key] ?? null;
            putenv($key.'='.$model);
            $_ENV[$key] = $model;
            $_SERVER[$key] = $model;

            try {
                (new ReflectionMethod(AIService::class, $method))->invoke(null, 'Return {"ok":true}.');
            } finally {
                $original === false ? putenv($key) : putenv($key.'='.$original);
                if ($originalEnv === null) { unset($_ENV[$key]); } else { $_ENV[$key] = $originalEnv; }
                if ($originalServer === null) { unset($_SERVER[$key]); } else { $_SERVER[$key] = $originalServer; }
            }

            $request = Http::recorded()->last()[0];
            $this->assertSame(0.0, $request->data()['temperature']
                ?? $request->data()['generationConfig']['temperature']
                ?? null, $provider.' structured request did not use zero temperature.');
        }
    }

    public function test_structured_calls_omit_unsupported_temperature_parameter(): void
    {
        foreach ([['openai', 'gpt-6-luna', 'callOpenAI'], ['gemini', 'gemini-4-argon', 'callGemini']] as [$provider, $model, $method]) {
            Http::fake(fn () => Http::response($this->providerResponse(), 200));
            config()->set("services.{$provider}.api_key", 'test-key');
            config()->set("services.{$provider}.model", $model);
            $key = strtoupper($provider).'_MODEL';
            $original = getenv($key);
            $originalEnv = $_ENV[$key] ?? null;
            $originalServer = $_SERVER[$key] ?? null;
            putenv($key.'='.$model);
            $_ENV[$key] = $model;
            $_SERVER[$key] = $model;

            try {
                (new ReflectionMethod(AIService::class, $method))->invoke(null, 'Return {"ok":true}.');
            } finally {
                $original === false ? putenv($key) : putenv($key.'='.$original);
                if ($originalEnv === null) { unset($_ENV[$key]); } else { $_ENV[$key] = $originalEnv; }
                if ($originalServer === null) { unset($_SERVER[$key]); } else { $_SERVER[$key] = $originalServer; }
            }

            $request = Http::recorded()->last()[0];
            $this->assertArrayNotHasKey('temperature', $request->data());
            $this->assertArrayNotHasKey('temperature', $request->data()['generationConfig'] ?? []);
        }
    }

    /** @return array<string, mixed> */
    private function providerResponse(): array
    {
        return [
            'choices' => [['message' => ['content' => '{"ok":true}'], 'finish_reason' => 'stop']],
            'candidates' => [['content' => ['parts' => [['text' => '{"ok":true}']]], 'finishReason' => 'STOP']],
            'message' => ['content' => [['text' => '{"ok":true}']]],
        ];
    }
}
