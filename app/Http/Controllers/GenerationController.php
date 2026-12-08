<?php

namespace App\Http\Controllers;

use App\Actions\CreateGeneration;
use App\Enums\GenerationStatus;
use App\Enums\ImageQuality;
use App\Enums\ImageSize;
use App\Http\Requests\EstimateGenerationRequest;
use App\Http\Requests\StoreGenerationRequest;
use App\Models\Generation;
use App\Models\User;
use App\Pixelforge\PixelforgePricing;
use App\Pricing\PriceCalculator;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class GenerationController extends Controller
{
    public function index(#[CurrentUser()] User $user): Response
    {
        $generations = $user->generations()
            ->latest()
            ->paginate(12)
            ->through(fn (Generation $generation) => [
                'id' => $generation->id,
                'prompt' => $generation->prompt,
                'size' => $generation->size->label(),
                'width' => $generation->size->width(),
                'height' => $generation->size->height(),
                'quality' => $generation->quality->label(),
                'status' => $generation->status->value,
                'estimatedMinNanos' => $generation->estimated_min_price_nanos,
                'estimatedMaxNanos' => $generation->estimated_max_price_nanos,
                'priceNanos' => $generation->price_nanos,
                // Pixelforge image links die 24h after completion: don't render a broken image
                'imageUrl' => $generation->image_url_expires_at?->isFuture() ? $generation->image_url : null,
                'imageExpired' => $generation->image_url !== null && ! $generation->image_url_expires_at?->isFuture(),
                'error' => $generation->error_message,
                'createdAt' => $generation->created_at?->toIso8601String(),
            ]);

        return Inertia::render('generations/Index', [
            'generations' => $generations,
            // The page polls only while something is still running
            'hasActive' => $user->generations()
                ->whereNotIn('status', [GenerationStatus::Succeeded, GenerationStatus::Failed])
                ->exists(),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('generations/Create', [
            'sizes' => array_map(fn (ImageSize $size) => [
                'value' => $size->value,
                'label' => $size->label(),
                'width' => $size->width(),
                'height' => $size->height(),
            ], ImageSize::cases()),
            'qualities' => array_map(fn (ImageQuality $quality) => [
                'value' => $quality->value,
                'label' => $quality->label(),
                'description' => $quality->description(),
            ], ImageQuality::cases()),
            'maxPromptLength' => StoreGenerationRequest::MAX_PROMPT_LENGTH,
            'maxReferenceImages' => StoreGenerationRequest::MAX_REFERENCE_IMAGES,
        ]);
    }

    public function store(StoreGenerationRequest $request, #[CurrentUser()] User $user, CreateGeneration $create): RedirectResponse
    {
        try {
            $create->handle(
                $user,
                $request->string('prompt')->value(),
                ImageSize::from($request->string('size')->value()),
                ImageQuality::from($request->string('quality')->value()),
                array_values($request->collect('reference_images')->map(fn ($url) => (string) $url)->all()),
            );
        } catch (ConnectionException|RequestException) {
            Inertia::flash('toast', ['type' => 'error', 'message' => 'Pricing is unavailable right now, so nothing was submitted. Please try again.']);

            return back();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Generation submitted.']);

        return to_route('generations.index');
    }

    public function estimate(
        EstimateGenerationRequest $request,
        PixelforgePricing $pricing,
        PriceCalculator $calculator,
    ): JsonResponse {
        try {
            $prices = $pricing->current();
        } catch (ConnectionException|RequestException) {
            return response()->json(['message' => 'Pricing is temporarily unavailable.'], 503);
        }

        $estimate = $calculator->estimate(
            $prices,
            $request->integer('characters'),
            ImageSize::from($request->string('size')->value()),
            ImageQuality::from($request->string('quality')->value()),
            $request->integer('reference_images'),
        );

        return response()->json([
            'min_price' => $estimate->minPrice,
            'max_price' => $estimate->maxPrice,
            'markup_percent' => (int) config('services.pixelforge.markup_percent'),
            'tokens' => [
                'input_text' => ['min' => $estimate->minTokens->inputText, 'max' => $estimate->maxTokens->inputText],
                'input_image' => $estimate->maxTokens->inputImage,
                'output' => $estimate->maxTokens->output,
                'reasoning' => ['min' => $estimate->minTokens->reasoning, 'max' => $estimate->maxTokens->reasoning],
            ],
        ]);
    }
}
