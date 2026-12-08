<?php

namespace App\Actions;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Pixelforge\ProviderGeneration;
use App\Pricing\PriceCalculator;
use App\Pricing\Rates;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

/**
 * The single place where a generation's status changes and its cost is recorded.
 * Webhooks, polling and the submit job all go through here.
 */
class ApplyProviderUpdate
{
    public function __construct(private readonly PriceCalculator $calculator) {}

    public function handle(ProviderGeneration $update): ?Generation
    {
        return DB::transaction(function () use ($update) {
            $generation = $this->findLocked($update);

            if ($generation === null) {
                return null; // not one of ours
            }

            $generation->provider_id ??= $update->id;
            $generation->rates ??= $update->rates;
            $generation->submitted_at ??= now();

            if (! $generation->status->canTransitionTo($update->status)) {
                $generation->save(); // duplicate or out-of-order: status and money untouched

                return $generation;
            }

            match ($update->status) {
                GenerationStatus::Succeeded => $this->recordSuccess($generation, $update),
                GenerationStatus::Failed => $this->recordFailure($generation, $update),
                default => $generation->status = $update->status,
            };

            $generation->save();

            return $generation;
        });
    }

    private function findLocked(ProviderGeneration $update): ?Generation
    {
        return Generation::query()
            ->lockForUpdate()
            ->when(
                $update->localId !== null,
                fn ($query) => $query->whereKey($update->localId),
                fn ($query) => $query->where('provider_id', $update->id),
            )
            ->first();
    }

    private function recordSuccess(Generation $generation, ProviderGeneration $update): void
    {
        if ($update->usage === null) {
            throw new UnexpectedValueException("Succeeded generation {$update->id} has no usage.");
        }

        // The rates frozen on this generation at creation: exactly what Pixelforge billed.
        $providerCost = $this->calculator->providerCost($update->usage, Rates::fromUsdPerMillion($update->rates));

        $generation->fill([
            'status' => GenerationStatus::Succeeded,
            'input_text_tokens' => $update->usage->inputText,
            'input_image_tokens' => $update->usage->inputImage,
            'output_tokens' => $update->usage->output,
            'reasoning_tokens' => $update->usage->reasoning,
            'rates' => $update->rates,
            'provider_cost_nanos' => $providerCost,
            'price_nanos' => $this->calculator->userPrice($providerCost),
            'image_url' => $update->imageUrl,
            'image_url_expires_at' => $update->imageUrlExpiresAt,
            'completed_at' => $update->completedAt ?? now(), // Pixelforge's time: /v1/usage bills by this UTC day
        ]);
    }

    private function recordFailure(Generation $generation, ProviderGeneration $update): void
    {
        $generation->fill([
            'status' => GenerationStatus::Failed,
            'error_code' => $update->errorCode,
            'error_message' => $update->errorMessage,
            'completed_at' => $update->completedAt ?? now(),
        ]);
    }
}
