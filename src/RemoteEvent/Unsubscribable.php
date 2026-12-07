<?php

declare(strict_types=1);

namespace Bangpound\Sns\RemoteEvent;

/**
 * Requires a `$message` property (Bangpound\Sns\Message).
 */
trait Unsubscribable
{
    /**
     * The link a subscriber can use to unsubscribe.
     *
     * NOT signed: an attacker replaying a captured message can change it.
     * Never fetch it without checking the host (https, sns.<region>.amazonaws.com).
     * Returns null when the sender omitted it.
     */
    public function getUnsubscribeUrl(): ?string
    {
        return $this->message['UnsubscribeURL'] ?? $this->message['UnsubscribeUrl'];
    }
}
