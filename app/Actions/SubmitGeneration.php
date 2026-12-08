<?php

namespace App\Actions;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Pixelforge\Exceptions\RejectedException;
use App\Pixelforge\PixelforgeClient;
use Illuminate\Support\Facades\DB;

class SubmitGeneration
{
    public function __construct(private readonly PixelforgeClient $client) {}

    /**
     * Send a pending generation to Pixelforge. A RetryableException is left for the job to handle.
     */
    public function handle(Generation $generation): void
    {
        if ($generation->status !== GenerationStatus::Pending) {
            return; // already accepted (e.g. a webhook beat us to it): never submit twice
        }

        try {
            $result = $this->client->createGeneration($generation);
        } catch (RejectedException $e) {
            $this->fail($generation, $e->errorCode, $e->getMessage());

            return;
        }

        DB::transaction(function () use ($generation, $result) {
            $locked = Generation::query()->lockForUpdate()->findOrFail($generation->id);

            $locked->provider_id ??= $result->id;
            $locked->rates ??= $result->rates;
            $locked->submitted_at ??= now();

            if ($locked->status === GenerationStatus::Pending) {
                $locked->status = GenerationStatus::Queued;
            }

            $locked->save();
        });
    }

    public function fail(Generation $generation, string $code, string $message): void
    {
        DB::transaction(function () use ($generation, $code, $message) {
            $locked = Generation::query()->lockForUpdate()->findOrFail($generation->id);

            if (! $locked->status->canTransitionTo(GenerationStatus::Failed)) {
                return;
            }

            $locked->update([
                'status' => GenerationStatus::Failed,
                'error_code' => $code,
                'error_message' => $message,
                'completed_at' => now(),
            ]);
        });
    }
}
