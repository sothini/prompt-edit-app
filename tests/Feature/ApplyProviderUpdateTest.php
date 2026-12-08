<?php

namespace Tests\Feature;

use App\Actions\ApplyProviderUpdate;
use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Pixelforge\ProviderGeneration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApplyProviderUpdateTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function update(Generation $generation, array $overrides = []): ProviderGeneration
    {
        $data = json_decode((string) file_get_contents(base_path('tests/Fixtures/pixelforge/generation-succeeded.json')), true);
        $data['metadata'] = ['generation_id' => $generation->id];

        return ProviderGeneration::fromApi(array_replace($data, $overrides));
    }

    private function apply(ProviderGeneration $update): ?Generation
    {
        return app(ApplyProviderUpdate::class)->handle($update);
    }

    public function test_success_records_the_exact_cost_and_price(): void
    {
        $generation = Generation::factory()->create(['status' => GenerationStatus::Queued]);

        $this->apply($this->update($generation));

        $generation->refresh();
        $this->assertSame(GenerationStatus::Succeeded, $generation->status);
        $this->assertSame(59_575_000, $generation->provider_cost_nanos); // 30*5000 + 1100*40000 + 1234*12500
        $this->assertSame(74_468_750, $generation->price_nanos);         // +25%
        $this->assertSame(1234, $generation->reasoning_tokens);
        $this->assertSame('gen_test123', $generation->provider_id);
        $this->assertSame('2026-12-08 10:00:30', $generation->completed_at?->utc()->format('Y-m-d H:i:s'));
    }

    public function test_a_duplicate_success_is_never_charged_twice(): void
    {
        $generation = Generation::factory()->create(['status' => GenerationStatus::Queued]);

        $this->apply($this->update($generation));
        $this->apply($this->update($generation, [
            'usage' => ['input_text_tokens' => 999, 'input_image_tokens' => 0, 'output_tokens' => 9999, 'reasoning_tokens' => 9999, 'total_tokens' => 0],
        ]));

        $this->assertSame(74_468_750, $generation->refresh()->price_nanos);
    }

    public function test_a_late_processing_event_does_not_undo_success(): void
    {
        $generation = Generation::factory()->create(['status' => GenerationStatus::Queued]);

        $this->apply($this->update($generation));
        $this->apply($this->update($generation, ['status' => 'processing', 'usage' => null]));

        $this->assertSame(GenerationStatus::Succeeded, $generation->refresh()->status);
    }

    public function test_success_can_arrive_without_a_processing_event(): void
    {
        $generation = Generation::factory()->create(['status' => GenerationStatus::Pending]);

        $this->apply($this->update($generation));

        $this->assertSame(GenerationStatus::Succeeded, $generation->refresh()->status);
    }

    public function test_a_failed_generation_is_free_and_keeps_the_reason(): void
    {
        $generation = Generation::factory()->create(['status' => GenerationStatus::Processing]);

        $this->apply($this->update($generation, [
            'status' => 'failed',
            'usage' => null,
            'image_url' => null,
            'error' => ['code' => 'generation_failed', 'message' => 'The model could not produce an image.'],
        ]));

        $generation->refresh();
        $this->assertSame(GenerationStatus::Failed, $generation->status);
        $this->assertSame('generation_failed', $generation->error_code);
        $this->assertNull($generation->price_nanos);
        $this->assertNull($generation->provider_cost_nanos);
    }

    public function test_cost_uses_the_rates_frozen_on_the_generation(): void
    {
        $generation = Generation::factory()->create(['status' => GenerationStatus::Queued]);

        $this->apply($this->update($generation, [
            'rates' => ['input_text_tokens' => '5.00', 'input_image_tokens' => '10.00', 'output_tokens' => '80.00', 'reasoning_tokens' => '12.50'],
        ]));

        // output at $80/1M instead of $40/1M: 1100 tokens * 40,000 extra nanodollars
        $this->assertSame(59_575_000 + 44_000_000, $generation->refresh()->provider_cost_nanos);
    }

    public function test_updates_for_unknown_generations_are_ignored(): void
    {
        $generation = Generation::factory()->make(); // never saved

        $this->assertNull($this->apply($this->update($generation)));
    }
}
