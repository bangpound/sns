<?php

declare(strict_types=1);

namespace Bangpound\Sns\RequestMatcher;

use Bangpound\Sns\RemoteEvent\RemoteEvent;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;

/**
 * Cheap pre-filter on the x-amz-sns-* headers.
 *
 * Requires the message type (one of the three known types), message id and
 * topic ARN headers, plus the subscription ARN header except on
 * SubscriptionConfirmation. Headers are attacker-controlled, so this is not
 * authentication; the signature check in RequestParser is.
 */
class SnsHeaderRequestMatcher implements RequestMatcherInterface
{
    public function matches(Request $request): bool
    {
        return $request->headers->has('x-amz-sns-message-type')
            && $request->headers->has('x-amz-sns-message-id')
            && $request->headers->has('x-amz-sns-topic-arn')
            && in_array($request->headers->get('x-amz-sns-message-type'), [
                RemoteEvent::SUBSCRIPTION_CONFIRMATION,
                RemoteEvent::NOTIFICATION,
                RemoteEvent::UNSUBSCRIBE_CONFIRMATION,
            ])
            && (
                $request->headers->has('x-amz-sns-subscription-arn')
                || RemoteEvent::SUBSCRIPTION_CONFIRMATION === $request->headers->get('x-amz-sns-message-type')
            );
    }
}
