<?php

namespace App\Http\Controllers;

use App\Actions\ApplyProviderUpdate;
use App\Models\WebhookEvent;
use App\Pixelforge\ProviderGeneration;
use App\Pixelforge\WebhookSignature;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * @phpstan-import-type GenerationPayload from ProviderGeneration
 */
class PixelforgeWebhookController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(Request $request, WebhookSignature $signature, ApplyProviderUpdate $apply): Response
    {
        $body = $request->getContent(); // raw bytes: the signature covers these, not re-encoded JSON

        abort_unless($signature->isValid($request->header('Pixelforge-Signature'), $body), 400, 'Invalid signature.');

        $event = json_decode($body, true);
        abort_unless(is_array($event) && is_string($event['id'] ?? null) && is_string($event['type'] ?? null), 400, 'Malformed event.');

        $attempt = $request->header('Pixelforge-Delivery-Attempt');

        DB::transaction(function () use ($event, $attempt, $apply) {
            // The unique index on event_id makes this the duplicate check. A concurrent
            // duplicate waits on the index, then finds the committed row.
            $record = WebhookEvent::query()->createOrFirst(
                ['event_id' => $event['id']],
                [
                    'type' => $event['type'],
                    'payload' => $event,
                    'delivery_attempt' => is_numeric($attempt) ? (int) $attempt : null,
                ],
            );

            if (! $record->wasRecentlyCreated) {
                return; // already handled: never apply the same event twice
            }

            $object = $event['data']['object'] ?? null;

            if (str_starts_with($event['type'], 'generation.') && is_array($object)) {
                /** @var GenerationPayload $object */
                $generation = $apply->handle(ProviderGeneration::fromApi($object));

                if ($generation === null) {
                    Log::warning('Pixelforge webhook for an unknown generation.', [
                        'event_id' => $event['id'],
                        'provider_id' => $object['id'],
                    ]);
                }

                $record->generation_id = $generation?->id;
            }

            // ping and unknown types: recorded, nothing else to do
            $record->processed_at = now();
            $record->save();
        });

        return response()->noContent(); // any 2xx counts as delivered
    }
}
