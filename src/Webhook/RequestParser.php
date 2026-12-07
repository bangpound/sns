<?php

namespace Bangpound\Sns\Webhook;

use Aws\Sns\Exception\InvalidSnsMessageException;
use Aws\Sns\MessageValidator;
use Bangpound\Sns\Message;
use Bangpound\Sns\RemoteEvent\PayloadConverter;
use Bangpound\Sns\RequestMatcher\SnsHeaderRequestMatcher;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\ChainRequestMatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\IsJsonRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\MethodRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;
use Symfony\Component\RemoteEvent\PayloadConverterInterface;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Client\AbstractRequestParser;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

/**
 * Webhook request parser for AWS SNS HTTP(S) deliveries.
 *
 * Rejects with a 406 RejectWebhookException: requests that are not POST, whose
 * body is not valid JSON, or that lack the x-amz-sns-* headers; bodies that are
 * not a well-formed SNS envelope (including raw message delivery); non-string
 * signed fields; and messages whose signature fails validation or whose
 * certificate cannot be fetched, and verified payloads the converter cannot
 * convert (unknown Type). The vendor error is attached as the previous
 * exception and not echoed to the sender.
 *
 * The signature is the only authentication. The webhook `secret` is ignored.
 * Validly signed messages from any AWS account are accepted: authorize the
 * TopicArn in your consumers.
 */
class RequestParser extends AbstractRequestParser
{
    private const string REJECTION_REASON = 'Invalid SNS message.';

    /**
     * Fields that are part of the signed string or drive signature checking.
     * Each must be a string when present.
     */
    private const array STRING_FIELDS = [
        'Type', 'Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Token',
        'SubscribeURL', 'SubscribeUrl', 'UnsubscribeURL', 'UnsubscribeUrl',
        'Signature', 'SignatureVersion', 'SigningCertURL', 'SigningCertUrl',
    ];

    /**
     * @param MessageValidator $messageValidator should be built with CertificateClient as its certificate client
     */
    public function __construct(
        private readonly MessageValidator $messageValidator,
        #[Autowire(service: PayloadConverter::class)]
        private readonly PayloadConverterInterface $payloadConverter,
    ) {
    }

    protected function getRequestMatcher(): RequestMatcherInterface
    {
        return new ChainRequestMatcher([
            new MethodRequestMatcher(['POST']),
            new IsJsonRequestMatcher(),
            new SnsHeaderRequestMatcher(),
        ]);
    }

    /**
     * Parses the raw request body once, verifies its signature, and converts
     * exactly the verified data. The payload is never read from another
     * source (such as the form bag behind Request::getPayload()), so nothing
     * unsigned can reach the converter.
     */
    protected function doParse(Request $request, #[\SensitiveParameter] string $secret): ?RemoteEvent
    {
        $message = $this->createVerifiedMessage($request);

        try {
            return $this->payloadConverter->convert($message->toArray());
        } catch (\UnexpectedValueException $e) {
            // An unconvertible (e.g. unknown Type) payload is a bad request, not a server error.
            throw new RejectWebhookException(406, self::REJECTION_REASON, $e);
        }
    }

    /**
     * @throws RejectWebhookException if the body is not a well-formed SNS message with a valid signature
     */
    private function createVerifiedMessage(Request $request): Message
    {
        try {
            $message = Message::fromSymfonyRequest($request);
            $this->assertStringFields($message);
            $this->messageValidator->validate($message);
        } catch (InvalidSnsMessageException|\InvalidArgumentException|\RuntimeException|\TypeError $e) {
            // \RuntimeException covers \JsonException, non-object JSON, and
            // certificate fetch failures from HTTP clients. The vendor message
            // stays on the previous exception and is not echoed to the sender.
            throw new RejectWebhookException(406, self::REJECTION_REASON, $e);
        }

        return $message;
    }

    /**
     * Rejects non-string signed fields up front, so the AWS validator never
     * sees them (it would raise TypeErrors or "Array to string" warnings).
     */
    private function assertStringFields(Message $message): void
    {
        foreach (self::STRING_FIELDS as $field) {
            if (isset($message[$field]) && !\is_string($message[$field])) {
                throw new \InvalidArgumentException(\sprintf('SNS message field "%s" must be a string.', $field));
            }
        }
    }
}
