<?php

namespace App\Pixelforge;

use App\Models\Generation;
use App\Pixelforge\Exceptions\PixelforgeException;
use App\Pixelforge\Exceptions\RejectedException;
use App\Pixelforge\Exceptions\RetryableException;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class PixelforgeClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $apiKey,
    ) {}

    /**
     * Submit a generation. Our generation id is the idempotency key, so retrying this call
     * can never create (or bill) a second generation.
     */
    public function createGeneration(Generation $generation): ProviderGeneration
    {
        $response = $this->send(fn () => $this->http()
            ->withHeaders(['Idempotency-Key' => $generation->id])
            ->post('generations', [
                'prompt' => $generation->prompt,
                'size' => $generation->size->value,
                'quality' => $generation->quality->value,
                'reference_images' => $generation->reference_images,
                'metadata' => ['generation_id' => $generation->id],
            ]));

        return ProviderGeneration::fromApi($response->json());
    }

    public function getGeneration(string $providerId): ProviderGeneration
    {
        $response = $this->send(fn () => $this->http()->get("generations/{$providerId}"));

        return ProviderGeneration::fromApi($response->json());
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->withToken($this->apiKey)
            ->acceptJson()
            ->asJson()
            ->connectTimeout(5)
            ->timeout(15);
    }

    /**
     * @param  Closure(): Response  $call
     */
    private function send(Closure $call): Response
    {
        try {
            $response = $call();
        } catch (ConnectionException $e) {
            throw new RetryableException('connection_failed', 'Could not reach Pixelforge.', previous: $e);
        }

        if ($response->successful()) {
            return $response;
        }

        throw $this->toException($response);
    }

    private function toException(Response $response): PixelforgeException
    {
        $code = (string) $response->json('error.code', 'http_'.$response->status());
        $message = (string) $response->json('error.message', 'Pixelforge returned HTTP '.$response->status().'.');
        $retryAfter = $response->header('Retry-After') !== '' ? (int) $response->header('Retry-After') : null;

        return match (true) {
            $code === 'daily_limit_exceeded' => new RejectedException($code, 'The daily generation limit has been reached. Please try again tomorrow.'),
            $response->status() === 429, $response->serverError() => new RetryableException($code, $message, $retryAfter),
            default => new RejectedException($code, $message),
        };
    }
}
