<?php

namespace Bangpound\Sns\RemoteEvent;

/**
 * Handshake sent when an endpoint is subscribed. Confirming it is what
 * activates the subscription; see the confirmation consumers.
 */
class SubscriptionConfirmation extends RemoteEvent
{
    use Subscribable;
}
