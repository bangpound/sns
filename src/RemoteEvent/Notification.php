<?php

declare(strict_types=1);

namespace Bangpound\Sns\RemoteEvent;

/**
 * A message published to the topic. The payload is the publisher's, so
 * validate it as untrusted input.
 */
class Notification extends RemoteEvent
{
    use Unsubscribable;

    /**
     * Signed when present; null if the publisher set no subject.
     */
    public function getSubject(): ?string
    {
        return $this->message['Subject'];
    }
}
