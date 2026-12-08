<?php

namespace App\Actions;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Pixelforge\Exceptions\RejectedException;
use App\Pixelforge\PixelforgeClient;
use Illuminate\Support\Facades\DB;

class SubmitGeneration
{
    public function __construct(
        private readonly PixelforgeClient $client,
        private readonly ApplyProviderUpdate $apply,
    ) {}

    public function handle(Generation $generation): void
    {
        if ($generation->status !== GenerationStatus::Pending) {
            return;
        }

        try {
            $result = $this->client->createGeneration($generation);
        } catch (RejectedException $e) {
            $this->fail($generation, $e->errorCode, $e->getMessage());

            return;
        }

        $this->apply->handle($result);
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
