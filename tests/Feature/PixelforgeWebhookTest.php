<?php

namespace Tests\Feature;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Models\WebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PixelforgeWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec_test';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.pixelforge.webhook_secret' => self::SECRET]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function generationObject(Generation $generation, array $overrides = []): array
    {
        $data = json_decode((string) file_get_contents(base_path('tests/Fixtures/pixelforge/generation-succeeded.json')), true);
        $data['metadata'] = ['generation_id' => $generation->id];

        return array_replace($data, $overrides);
    }

    /**
     * @param  array<string, mixed>  $object
     * @return array<string, mixed>
     */
    private function event(string $id, string $type, array $object = []): array
    {
        return ['id' => $id, 'object' => 'event', 'type' => $type, 'created_at' => now()->toIso8601String(), 'data' => ['object' => $object]];
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function deliver(array $event, ?int $signedAt = null, string $secret = self::SECRET): TestResponse
    {
        $body = json_encode($event, JSON_THROW_ON_ERROR);
        $t = $signedAt ?? now()->getTimestamp();
        $signature = "t={$t},v1=".hash_hmac('sha256', "{$t}.{$body}", $secret);

        return $this->call('POST', route('webhooks.pixelforge'), server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_PIXELFORGE_SIGNATURE' => $signature,
            'HTTP_PIXELFORGE_DELIVERY_ATTEMPT' => '1',
        ], content: $body);
    }

    public function test_a_succeeded_event_charges_the_generation(): void
    {
        $generation = Generation::factory()->create(['status' => GenerationStatus::Processing]);

        $this->deliver($this->event('evt_1', 'generation.succeeded', $this->generationObject($generation)))->assertNoContent();

        $generation->refresh();
        $this->assertSame(GenerationStatus::Succeeded, $generation->status);
        $this->assertSame(74_468_750, $generation->price_nanos);

        $record = WebhookEvent::query()->sole();
        $this->assertSame($generation->id, $record->generation_id);
        $this->assertNotNull($record->processed_at);
    }

    public function test_a_wrong_signature_is_rejected_and_nothing_is_recorded(): void
    {
        $generation = Generation::factory()->create(['status' => GenerationStatus::Processing]);

        $this->deliver($this->event('evt_1', 'generation.succeeded', $this->generationObject($generation)), secret: 'whsec_wrong')
            ->assertStatus(400);

        $this->assertDatabaseCount('webhook_events', 0);
        $this->assertSame(GenerationStatus::Processing, $generation->refresh()->status);
    }

    public function test_an_old_signature_is_rejected(): void
    {
        $generation = Generation::factory()->create(['status' => GenerationStatus::Processing]);

        $this->deliver(
            $this->event('evt_1', 'generation.succeeded', $this->generationObject($generation)),
            signedAt: now()->subSeconds(301)->getTimestamp(),
        )->assertStatus(400);

        $this->assertDatabaseCount('webhook_events', 0);
    }

    public function test_a_redelivered_event_is_recorded_once_and_charged_once(): void
    {
        $generation = Generation::factory()->create(['status' => GenerationStatus::Processing]);
        $event = $this->event('evt_1', 'generation.succeeded', $this->generationObject($generation));

        $this->deliver($event)->assertNoContent();
        $this->deliver($event)->assertNoContent(); // still 2xx, or Pixelforge keeps retrying

        $this->assertDatabaseCount('webhook_events', 1);
        $this->assertSame(74_468_750, $generation->refresh()->price_nanos);
    }

    public function test_a_late_processing_event_does_not_undo_success(): void
    {
        $generation = Generation::factory()->create(['status' => GenerationStatus::Queued]);

        $this->deliver($this->event('evt_2', 'generation.succeeded', $this->generationObject($generation)));
        $this->deliver($this->event('evt_1', 'generation.processing', $this->generationObject($generation, ['status' => 'processing', 'usage' => null])));

        $this->assertSame(GenerationStatus::Succeeded, $generation->refresh()->status);
        $this->assertDatabaseCount('webhook_events', 2);
    }

    public function test_an_event_can_arrive_before_the_submit_response(): void
    {
        // still pending and no provider_id yet: matched by our id in metadata
        $generation = Generation::factory()->create(['status' => GenerationStatus::Pending, 'provider_id' => null]);

        $this->deliver($this->event('evt_1', 'generation.succeeded', $this->generationObject($generation)))->assertNoContent();

        $generation->refresh();
        $this->assertSame(GenerationStatus::Succeeded, $generation->status);
        $this->assertSame('gen_test123', $generation->provider_id);
    }

    public function test_a_ping_is_acknowledged(): void
    {
        $this->deliver($this->event('evt_ping', 'ping'))->assertNoContent();

        $this->assertNull(WebhookEvent::query()->sole()->generation_id);
    }
}
