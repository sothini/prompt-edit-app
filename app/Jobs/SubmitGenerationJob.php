<?php

namespace App\Jobs;

use App\Actions\SubmitGeneration;
use App\Models\Generation;
use App\Pixelforge\Exceptions\RetryableException;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class SubmitGenerationJob implements ShouldQueue
{
    use Queueable;

    /**
     * Unexpected exceptions (bugs, DB down) fail the job after 3 attempts.
     * Pixelforge's own "try later" answers don't count towards this.
     */
    public int $maxExceptions = 3;

    public function __construct(public Generation $generation) {}

    /**
     * Keep retrying rate limits and overloads for up to 15 minutes.
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(15);
    }

    public function handle(SubmitGeneration $submit): void
    {
        try {
            $submit->handle($this->generation);
        } catch (RetryableException $e) {
            // Respect Pixelforge's Retry-After; otherwise back off: 2, 4, 8, 16, 32, 60, 60... seconds.
            $this->release($e->retryAfter ?? min(60, 2 ** $this->attempts()));
        }
    }

    /**
     * Called once the job gives up for good.
     */
    public function failed(?Throwable $exception): void
    {
        app(SubmitGeneration::class)->fail(
            $this->generation,
            'submission_failed',
            'We could not submit this generation to Pixelforge. You have not been charged.',
        );
    }
}
