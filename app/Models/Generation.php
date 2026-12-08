<?php

namespace App\Models;

use App\Enums\GenerationStatus;
use App\Enums\ImageQuality;
use App\Enums\ImageSize;
use Carbon\CarbonImmutable;
use Database\Factories\GenerationFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property GenerationStatus $status
 * @property ImageSize $size
 * @property ImageQuality $quality
 * @property list<string> $reference_images
 * @property array{input_text_tokens: string, input_image_tokens: string, output_tokens: string, reasoning_tokens: string}|null $rates
 * @property int $estimated_min_price_nanos
 * @property int $estimated_max_price_nanos
 * @property int|null $provider_cost_nanos
 * @property int|null $price_nanos
 * @property CarbonImmutable|null $image_url_expires_at
 * @property CarbonImmutable|null $submitted_at
 * @property CarbonImmutable|null $completed_at
 */
class Generation extends Model
{
    /** @use HasFactory<GenerationFactory> */
    use HasFactory, HasUuids;

    protected $fillable = [
        'user_id', 'provider_id', 'status', 'prompt', 'size', 'quality', 'reference_images',
        'estimated_min_price_nanos', 'estimated_max_price_nanos', 'provider_cost_nanos', 'price_nanos',
        'input_text_tokens', 'input_image_tokens', 'output_tokens', 'reasoning_tokens', 'rates',
        'image_url', 'image_url_expires_at', 'error_code', 'error_message',
        'submitted_at', 'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => GenerationStatus::class,
            'size' => ImageSize::class,
            'quality' => ImageQuality::class,
            'reference_images' => 'array',
            'rates' => 'array',
            'estimated_min_price_nanos' => 'integer',
            'estimated_max_price_nanos' => 'integer',
            'provider_cost_nanos' => 'integer',
            'price_nanos' => 'integer',
            'image_url_expires_at' => 'datetime',
            'submitted_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<WebhookEvent, $this> */
    public function webhookEvents(): HasMany
    {
        return $this->hasMany(WebhookEvent::class);
    }
}
