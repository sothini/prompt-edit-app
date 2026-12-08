<?php

namespace Tests\Feature;

use App\Actions\SubmitGeneration;
use App\Enums\GenerationStatus;
use App\Jobs\SubmitGenerationJob;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SubmitGenerationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function fixture(string $name): array
    {
        return json_decode((string) file_get_contents(base_path("tests/Fixtures/pixelforge/{$name}.json")), true);
    }

    private function fakePixelforge(int $status, array $body, array $headers = []): void
    {
        Http::fake([
            '*/pricing' => Http::response($this->fixture('pricing')),
            '*/generations' => Http::response($body, $status, $headers),
        ]);
    }

    public function test_submitting_the_form_stores_a_pending_generation_and_queues_it(): void
    {
        Queue::fake();
        $this->fakePixelforge(202, []);
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('generations.store'), [
                'prompt' => str_repeat('a', 400),
                'size' => '1536x1024',
                'quality' => 'high',
                'reference_images' => ['https://example.com/a.png', 'https://example.com/b.png'],
            ])
            ->assertRedirect(route('generations.create'));

        $generation = $user->generations()->sole();
        $this->assertSame(GenerationStatus::Pending, $generation->status);
        $this->assertSame(467_343_750, $generation->estimated_max_price_nanos); // docs example + 25%
        $this->assertNull($generation->price_nanos);
        Queue::assertPushed(SubmitGenerationJob::class, fn ($job) => $job->generation->is($generation));
    }

    public function test_nothing_is_created_when_pricing_is_unavailable(): void
    {
        Queue::fake();
        Http::fake(['*/pricing' => Http::response(null, 500)]);

        $this->actingAs(User::factory()->create())
            ->post(route('generations.store'), ['prompt' => 'A cat', 'size' => '1024x1024', 'quality' => 'low'])
            ->assertRedirect();

        $this->assertDatabaseCount('generations', 0);
        Queue::assertNothingPushed();
    }

    public function test_an_accepted_generation_becomes_queued(): void
    {
        $generation = Generation::factory()->create();
        $this->fakePixelforge(202, [
            'status' => 'queued',
            'usage' => null,
            'metadata' => ['generation_id' => $generation->id], // Pixelforge echoes the metadata we sent
        ] + $this->fixture('generation-succeeded'));

        (new SubmitGenerationJob($generation))->handle(app(SubmitGeneration::class));

        $generation->refresh();
        $this->assertSame(GenerationStatus::Queued, $generation->status);
        $this->assertSame('gen_test123', $generation->provider_id);
        $this->assertSame('12.50', $generation->rates['reasoning_tokens'] ?? null);
        $this->assertNotNull($generation->submitted_at);
    }

    public function test_a_rejected_prompt_fails_for_free_with_the_reason(): void
    {
        $generation = Generation::factory()->create(['prompt' => 'something [blocked]']);
        $this->fakePixelforge(400, ['error' => ['type' => 'invalid_request_error', 'code' => 'content_policy_violation', 'message' => 'The prompt was rejected.']]);

        (new SubmitGenerationJob($generation))->handle(app(SubmitGeneration::class));

        $generation->refresh();
        $this->assertSame(GenerationStatus::Failed, $generation->status);
        $this->assertSame('content_policy_violation', $generation->error_code);
        $this->assertSame('The prompt was rejected.', $generation->error_message);
        $this->assertNull($generation->price_nanos);
    }

    public function test_a_busy_pixelforge_releases_the_job_for_retry_after_seconds(): void
    {
        $generation = Generation::factory()->create();
        $this->fakePixelforge(429, ['error' => ['type' => 'rate_limit_error', 'code' => 'concurrency_limit_exceeded', 'message' => 'Busy']], ['Retry-After' => '5']);

        $job = (new SubmitGenerationJob($generation))->withFakeQueueInteractions();
        $job->handle(app(SubmitGeneration::class));

        $job->assertReleased(delay: 5);
        $this->assertSame(GenerationStatus::Pending, $generation->refresh()->status);
    }

    public function test_an_already_submitted_generation_is_never_sent_again(): void
    {
        Http::fake();
        $generation = Generation::factory()->create(['status' => GenerationStatus::Queued, 'provider_id' => 'gen_existing']);

        (new SubmitGenerationJob($generation))->handle(app(SubmitGeneration::class));

        Http::assertNothingSent();
    }

    public function test_giving_up_marks_the_generation_failed_and_free(): void
    {
        $generation = Generation::factory()->create();

        (new SubmitGenerationJob($generation))->failed(null);

        $generation->refresh();
        $this->assertSame(GenerationStatus::Failed, $generation->status);
        $this->assertSame('submission_failed', $generation->error_code);
        $this->assertNull($generation->price_nanos);
    }
}
