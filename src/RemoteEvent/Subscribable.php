<?php

declare(strict_types=1);

namespace Bangpound\Sns\RemoteEvent;

/**
 * Subscription handshake fields, present on SubscriptionConfirmation and
 * UnsubscribeConfirmation. Both are signed, so they are authentic, but they
 * come from whichever AWS account owns the topic.
 *
 * Requires a `$message` property (Bangpound\Sns\Message).
 */
trait Subscribable
{
    /**
     * Signed. Fetching it confirms the subscription; check the host first.
     */
    public function getSubscribeUrl(): string
    {
        return $this->message['SubscribeURL'] ?? $this->message['SubscribeUrl'];
    }

    /**
     * Signed token for ConfirmSubscription.
     */
    public function getToken(): string
    {
        return $this->message['Token'];
    }
}
