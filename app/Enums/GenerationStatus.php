<?php

namespace App\Enums;

enum GenerationStatus: string
{
    case Pending = 'pending';       // saved by us, not yet accepted by Pixelforge
    case Queued = 'queued';
    case Processing = 'processing';
    case Succeeded = 'succeeded';
    case Failed = 'failed';

    /**
     * How far along the lifecycle a status is. Both final statuses share the highest rank.
     */
    public function rank(): int
    {
        return match ($this) {
            self::Pending => 0,
            self::Queued => 1,
            self::Processing => 2,
            self::Succeeded, self::Failed => 3,
        };
    }

    public function isFinal(): bool
    {
        return $this === self::Succeeded || $this === self::Failed;
    }

    /**
     * Statuses only ever move forward, and a final status never changes. This is what makes
     * duplicate and out-of-order webhooks harmless.
     */
    public function canTransitionTo(self $next): bool
    {
        return ! $this->isFinal() && $next->rank() > $this->rank();
    }
}
