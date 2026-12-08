<?php

namespace App\Pixelforge;

use App\Enums\GenerationStatus;
use App\Pricing\TokenUsage;
use Carbon\CarbonImmutable;

/**
 * A generation as Pixelforge returns it (POST/GET /generations and webhook data.object).
 *
 * @phpstan-type GenerationPayload array{
 *     id: string,
 *     status: string,
 *     metadata: array<string, string>,
 *     rates: array{input_text_tokens: string, input_image_tokens: string, output_tokens: string, reasoning_tokens: string},
 *     usage: array{input_text_tokens: int, input_image_tokens: int, output_tokens: int, reasoning_tokens: int}|null,
 *     image_url: string|null,
 *     image_url_expires_at: string|null,
 *     error: array{code: string, message: string}|null,
 *     completed_at: string|null,
 * }
 */
final readonly class ProviderGeneration
{
    /**
     * @param  array{input_text_tokens: string, input_image_tokens: string, output_tokens: string, reasoning_tokens: string}  $rates
     */
    public function __construct(
        public string $id,
        public GenerationStatus $status,
        public ?string $localId,
        public array $rates,
        public ?TokenUsage $usage,
        public ?string $imageUrl,
        public ?CarbonImmutable $imageUrlExpiresAt,
        public ?string $errorCode,
        public ?string $errorMessage,
        public ?CarbonImmutable $completedAt,
    ) {}

    /**
     * @param  GenerationPayload  $data
     */
    public static function fromApi(array $data): self
    {
        return new self(
            id: $data['id'],
            status: GenerationStatus::from($data['status']),
            localId: $data['metadata']['generation_id'] ?? null,
            rates: $data['rates'],
            usage: $data['usage'] !== null ? TokenUsage::fromApi($data['usage']) : null,
            imageUrl: $data['image_url'],
            imageUrlExpiresAt: self::date($data['image_url_expires_at']),
            errorCode: $data['error']['code'] ?? null,
            errorMessage: $data['error']['message'] ?? null,
            completedAt: self::date($data['completed_at']),
        );
    }

    private static function date(?string $value): ?CarbonImmutable
    {
        return $value !== null ? CarbonImmutable::parse($value) : null;
    }
}
