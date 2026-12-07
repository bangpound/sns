<?php

declare(strict_types=1);

namespace Bangpound\Sns\RemoteEvent;

use Bangpound\Sns\Message;
use Symfony\Component\RemoteEvent\RemoteEvent as BaseRemoteEvent;

/**
 * Base for the three SNS events. getId() is the MessageId (use it for
 * idempotency) and getName() the SNS Type. Fields outside the signature
 * (UnsubscribeURL, MessageAttributes, extra keys) are untrusted.
 */
abstract class RemoteEvent extends BaseRemoteEvent implements \JsonSerializable
{
    use SignedMessage;

    public const string NOTIFICATION = 'Notification';
    public const string SUBSCRIPTION_CONFIRMATION = 'SubscriptionConfirmation';
    public const string UNSUBSCRIBE_CONFIRMATION = 'UnsubscribeConfirmation';

    public function __construct(
        public readonly Message $message,
    ) {
        parent::__construct($message['Type'], $message['MessageId'], $message->toArray());
    }

    /**
     * Signed. Any AWS account can subscribe your endpoint to its own topic, so
     * allowlist this value before acting on the event.
     */
    public function getTopicArn(): string
    {
        return $this->message['TopicArn'];
    }

    /**
     * Signed.
     */
    public function getMessage(): string
    {
        return $this->message['Message'];
    }

    /**
     * Signed. SNS publish time; there is no replay window, so do not treat
     * it as proof of freshness.
     */
    public function getTimestamp(): \DateTimeInterface
    {
        return new \DateTimeImmutable($this->message['Timestamp']);
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->message->toArray();
    }
}
