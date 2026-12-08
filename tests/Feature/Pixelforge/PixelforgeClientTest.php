<?php

namespace Tests\Feature\Pixelforge;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Pixelforge\Exceptions\RejectedException;
use App\Pixelforge\Exceptions\RetryableException;
use App\Pixelforge\PixelforgeClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PixelforgeClientTest extends TestCase
{
    use RefreshDatabase;

    private function client(): PixelforgeClient
    {
        return new PixelforgeClient('https://pixelforge.test/v1', 'test-key');
    }

    /**
     * @return array<string, mixed>
     */
    private function fixture(string $name): array
    {
        return json_decode((string) file_get_contents(base_path("tests/Fixtures/pixelforge/{$name}.json")), true);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function fakeError(int $status, string $code, array $headers = []): void
    {
        Http::fake(['*' => Http::response(['error' => ['type' => 'x', 'code' => $code, 'message' => "Error {$code}"]], $status, $headers)]);
    }

    public function test_it_submits_only_documented_fields_with_an_idempotency_key(): void
    {
        $generation = Generation::factory()->create(['reference_images' => ['https://example.com/a.png']]);
        Http::fake(['*' => Http::response(['status' => 'queued', 'usage' => null] + $this->fixture('generation-succeeded'), 202)]);

        $this->client()->createGeneration($generation);

        Http::assertSent(fn (Request $request) => $request->url() === 'https://pixelforge.test/v1/generations'
            && $request->hasHeader('Authorization', 'Bearer test-key')
            && $request->hasHeader('Idempotency-Key', $generation->id)
            && array_keys($request->data()) === ['prompt', 'size', 'quality', 'reference_images', 'metadata']
            && $request['metadata'] === ['generation_id' => $generation->id]
            && $request['reference_images'] === ['https://example.com/a.png']);
    }

    public function test_it_parses_a_succeeded_generation(): void
    {
        Http::fake(['*' => Http::response($this->fixture('generation-succeeded'))]);

        $result = $this->client()->getGeneration('gen_test123');

        $this->assertSame(GenerationStatus::Succeeded, $result->status);
        $this->assertSame(1234, $result->usage?->reasoning);
        $this->assertSame('12.50', $result->rates['reasoning_tokens']);
        $this->assertSame('2026-12-08 10:00:30', $result->completedAt?->format('Y-m-d H:i:s'));
    }

    public function test_concurrency_limit_is_retryable_after_the_given_delay(): void
    {
        $this->fakeError(429, 'concurrency_limit_exceeded', ['Retry-After' => '5']);

        try {
            $this->client()->getGeneration('gen_x');
            $this->fail('Expected a RetryableException.');
        } catch (RetryableException $e) {
            $this->assertSame('concurrency_limit_exceeded', $e->errorCode);
            $this->assertSame(5, $e->retryAfter);
        }
    }

    public function test_overloaded_is_retryable(): void
    {
        $this->fakeError(503, 'overloaded', ['Retry-After' => '2']);

        $this->expectException(RetryableException::class);
        $this->client()->getGeneration('gen_x');
    }

    public function test_connection_failures_are_retryable(): void
    {
        Http::fake(['*' => Http::failedConnection()]);

        $this->expectException(RetryableException::class);
        $this->client()->getGeneration('gen_x');
    }

    public function test_content_policy_violation_is_rejected_with_its_message(): void
    {
        $this->fakeError(400, 'content_policy_violation');

        $this->expectException(RejectedException::class);
        $this->expectExceptionMessage('Error content_policy_violation');
        $this->client()->getGeneration('gen_x');
    }

    public function test_daily_limit_is_rejected_not_retried(): void
    {
        $this->fakeError(429, 'daily_limit_exceeded');

        $this->expectException(RejectedException::class);
        $this->expectExceptionMessage('daily generation limit');
        $this->client()->getGeneration('gen_x');
    }
}
