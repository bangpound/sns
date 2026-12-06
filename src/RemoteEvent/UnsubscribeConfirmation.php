<?php

namespace Bangpound\Sns\RemoteEvent;

/**
 * Sent after the subscription is removed. Carries a SubscribeURL to
 * re-subscribe, which the shipped consumers do not follow.
 */
class UnsubscribeConfirmation extends RemoteEvent
{
    use Subscribable;
}
