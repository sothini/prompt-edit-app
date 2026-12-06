<?php

namespace Tests\Unit;

use App\Enums\GenerationStatus as Status;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class GenerationStatusTest extends TestCase
{
    /**
     * @return array<string, array{S, S, bool}>
     */
    public static function transitions(): array
    {
        return [
            'pending to queued' => [Status::Pending, Status::Queued, true],
            'pending to failed (rejected on submit)' => [Status::Pending, Status::Failed, true],
            'queued to processing' => [Status::Queued, Status::Processing, true],
            'queued to succeeded (processing event lost)' => [Status::Queued, Status::Succeeded, true],
            'processing to failed' => [Status::Processing, Status::Failed, true],
            'late processing after queued again' => [Status::Processing, Status::Queued, false],
            'same status twice (duplicate event)' => [Status::Processing, Status::Processing, false],
            'late processing after success' => [Status::Succeeded, Status::Processing, false],
            'duplicate success' => [Status::Succeeded, Status::Succeeded, false],
            'success then failure' => [Status::Succeeded, Status::Failed, false],
            'failure then success' => [Status::Failed, Status::Succeeded, false],
        ];
    }

    #[DataProvider('transitions')]
    public function test_status_transitions(Status $from, Status $to, bool $allowed): void
    {
        $this->assertSame($allowed, $from->canTransitionTo($to));
    }
}
