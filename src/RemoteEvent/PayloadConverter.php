<?php

declare(strict_types=1);

namespace Bangpound\Sns\RemoteEvent;

use Bangpound\Sns\Message;
use Bangpound\Sns\RemoteEvent\RemoteEvent as SnsRemoteEvent;
use Symfony\Component\RemoteEvent\PayloadConverterInterface;
use Symfony\Component\RemoteEvent\RemoteEvent;

/**
 * Converts a signature-verified SNS payload into a typed RemoteEvent.
 *
 * Does no verification itself: only pass payloads that have been validated.
 */
class PayloadConverter implements PayloadConverterInterface
{
    /**
     * @param array<string, mixed> $payload
     *
     * @throws \UnexpectedValueException if `Type` is missing or not one of the three SNS types
     * @throws \InvalidArgumentException if the AWS Message rejects the payload (required keys missing)
     */
    public function convert(array $payload): RemoteEvent
    {
        // Check the type before building the Message: newer versions of the AWS
        // validator reject unknown types in the Message constructor with their own
        // exception, which would make this converter's behavior version-dependent.
        $type = $payload['Type'] ?? null;
        $eventClass = match ($type) {
            SnsRemoteEvent::SUBSCRIPTION_CONFIRMATION => SubscriptionConfirmation::class,
            SnsRemoteEvent::NOTIFICATION => Notification::class,
            SnsRemoteEvent::UNSUBSCRIBE_CONFIRMATION => UnsubscribeConfirmation::class,
            default => throw new \UnexpectedValueException(sprintf('Unknown SNS message type "%s".', is_string($type) ? $type : get_debug_type($type))),
        };

        return new $eventClass(new Message($payload));
    }
}
