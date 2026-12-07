<?php

namespace Bangpound\Sns\Webhook;

use Aws\Sns\Exception\InvalidSnsMessageException;
use Aws\Sns\MessageValidator;
use Bangpound\Sns\Message;
use Bangpound\Sns\RemoteEvent\PayloadConverter;
use Bangpound\Sns\RequestMatcher\SnsHeaderRequestMatcher;
use Psr\Clock\ClockInterface;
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
 * Validly signed messages are accepted only from topics matching the required
 * TopicArn allowlist, and optionally only with SignatureVersion 2 and a recent
 * Timestamp. All of these checks run after signature validation.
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
     * Control character delimiter, so patterns containing `/`, `#` and so on
     * need no escaping (same convention as MessageDecoder).
     */
    private const string DELIMITER = "\x01";

    /** @var list<string> compiled topic ARN patterns */
    private readonly array $topicArnPatterns;

    /**
     * @param MessageValidator    $messageValidator         should be built with CertificateClient as its certificate client
     * @param array<mixed>        $topicArns                Allowlist of topic ARNs (a list of strings, validated here): regex bodies without delimiters, each of which must match the whole
     *                                                      TopicArn. A message whose TopicArn matches none is rejected. An empty list rejects every message;
     *                                                      use ['.*'] to accept any topic explicitly (not recommended).
     * @param bool                $requireSignatureVersion2 reject messages signed with SignatureVersion 1 (SHA1); off by default because
     *                                                      topics may still sign with version 1
     * @param int|null            $maxAgeSeconds            reject messages whose signed Timestamp differs from now by more than this many seconds, in
     *                                                      either direction (so a far-future Timestamp is rejected too); null disables the check
     * @param ClockInterface|null $clock                    time source for the age check; the system clock when null
     *
     * @throws \InvalidArgumentException if an entry is not a string or not a valid regex
     */
    public function __construct(
        private readonly MessageValidator $messageValidator,
        #[Autowire(service: PayloadConverter::class)]
        private readonly PayloadConverterInterface $payloadConverter,
        #[Autowire(param: 'bangpound_sns.topic_arns')]
        array $topicArns,
        private readonly bool $requireSignatureVersion2 = false,
        private readonly ?int $maxAgeSeconds = null,
        private readonly ?ClockInterface $clock = null,
    ) {
        $patterns = [];
        foreach ($topicArns as $index => $pattern) {
            if (!\is_string($pattern)) {
                throw new \InvalidArgumentException(\sprintf('SNS topic ARN pattern #%s must be a string.', $index));
            }
            $regex = self::DELIMITER.'^(?:'.$pattern.')$'.self::DELIMITER.'D';
            if (false === @preg_match($regex, '')) {
                throw new \InvalidArgumentException(\sprintf('SNS topic ARN pattern #%s "%s" is not a valid regex: %s', $index, $pattern, preg_last_error_msg()));
            }
            $patterns[] = $regex;
        }
        $this->topicArnPatterns = $patterns;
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
            $this->assertAllowedTopic($message);
            $this->assertSignatureVersion($message);
            $this->assertFresh($message);
        } catch (InvalidSnsMessageException|\InvalidArgumentException|\RuntimeException|\TypeError $e) {
            // \RuntimeException covers \JsonException, non-object JSON, and
            // certificate fetch failures from HTTP clients. The vendor message
            // stays on the previous exception and is not echoed to the sender.
            throw new RejectWebhookException(406, self::REJECTION_REASON, $e);
        }

        return $message;
    }

    /**
     * Runs after signature validation, so TopicArn is the signed value.
     */
    private function assertAllowedTopic(Message $message): void
    {
        $topicArn = $message['TopicArn'];
        foreach ($this->topicArnPatterns as $pattern) {
            if (\is_string($topicArn) && 1 === preg_match($pattern, $topicArn)) {
                return;
            }
        }

        throw new \InvalidArgumentException('SNS message TopicArn is not allowed.');
    }

    private function assertSignatureVersion(Message $message): void
    {
        if ($this->requireSignatureVersion2 && '2' !== $message['SignatureVersion']) {
            throw new \InvalidArgumentException('SNS message SignatureVersion 2 is required.');
        }
    }

    private function assertFresh(Message $message): void
    {
        if (null === $this->maxAgeSeconds) {
            return;
        }

        try {
            $sent = new \DateTimeImmutable((string) $message['Timestamp']);
        } catch (\DateMalformedStringException $e) {
            throw new \InvalidArgumentException('SNS message Timestamp is not a valid date.', 0, $e);
        }

        $now = ($this->clock?->now() ?? new \DateTimeImmutable())->getTimestamp();
        if (abs($now - $sent->getTimestamp()) > $this->maxAgeSeconds) {
            throw new \InvalidArgumentException('SNS message Timestamp is outside the allowed age.');
        }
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
