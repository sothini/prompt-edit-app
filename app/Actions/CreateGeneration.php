<?php

namespace App\Actions;

use App\Enums\GenerationStatus;
use App\Enums\ImageQuality;
use App\Enums\ImageSize;
use App\Jobs\SubmitGenerationJob;
use App\Models\Generation;
use App\Models\User;
use App\Pixelforge\PixelforgePricing;
use App\Pricing\PriceCalculator;

class CreateGeneration
{
    public function __construct(
        private readonly PixelforgePricing $pricing,
        private readonly PriceCalculator $calculator,
    ) {}

    /**
     * @param  list<string>  $referenceImages
     */
    public function handle(User $user, string $prompt, ImageSize $size, ImageQuality $quality, array $referenceImages): Generation
    {
        $estimate = $this->calculator->estimate(
            $this->pricing->current(),
            mb_strlen($prompt),
            $size,
            $quality,
            count($referenceImages),
        );

        $generation = $user->generations()->create([
            'status' => GenerationStatus::Pending,
            'prompt' => $prompt,
            'size' => $size,
            'quality' => $quality,
            'reference_images' => $referenceImages,
            'estimated_min_price_nanos' => $estimate->minPrice,
            'estimated_max_price_nanos' => $estimate->maxPrice,
        ]);

        SubmitGenerationJob::dispatch($generation);

        return $generation;
    }
}
