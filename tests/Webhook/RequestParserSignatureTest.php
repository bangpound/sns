<?php

declare(strict_types=1);

namespace Bangpound\Sns\Tests\Webhook;

use Aws\Sns\Message as AwsMessage;
use Aws\Sns\MessageValidator;
use Bangpound\Sns\Message;
use Bangpound\Sns\RemoteEvent\Notification;
use Bangpound\Sns\RemoteEvent\PayloadConverter;
use Bangpound\Sns\RemoteEvent\RemoteEvent;
use Bangpound\Sns\RemoteEvent\SubscriptionConfirmation;
use Bangpound\Sns\RemoteEvent\UnsubscribeConfirmation;
use Bangpound\Sns\RequestMatcher\SnsHeaderRequestMatcher;
use Bangpound\Sns\Webhook\RequestParser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

/**
 * End-to-end tests of RequestParser against the real AWS MessageValidator,
 * using a test-generated key pair and self-signed certificate in place of the
 * certificate AWS would serve from SigningCertURL.
 */
#[CoversClass(RequestParser::class)]
#[UsesClass(Message::class)]
#[UsesClass(Notification::class)]
#[UsesClass(PayloadConverter::class)]
#[UsesClass(RemoteEvent::class)]
#[UsesClass(SnsHeaderRequestMatcher::class)]
#[UsesClass(SubscriptionConfirmation::class)]
#[UsesClass(UnsubscribeConfirmation::class)]
class RequestParserSignatureTest extends TestCase
{
    private const string SIGNED_TOPIC_ARN = 'arn:aws:sns:us-east-1:999999999999:sender';
    private const string FORGED_TOPIC_ARN = 'arn:aws:sns:us-east-1:111111111111:victim';

    private static \OpenSSLAsymmetricKey $privateKey;
    private static string $certificatePem;

    public static function setUpBeforeClass(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertInstanceOf(\OpenSSLAsymmetricKey::class, $key);
        $csr = openssl_csr_new(['commonName' => 'sns.test'], $key);
        self::assertNotFalse($csr);
        self::assertNotTrue($csr);
        $certificate = openssl_csr_sign($csr, null, $key, 1);
        self::assertNotFalse($certificate);
        self::assertTrue(openssl_x509_export($certificate, $pem));

        self::$privateKey = $key;
        self::$certificatePem = $pem;
    }

    public function testAcceptsValidSignedMessage(): void
    {
        $event = $this->createParser()->parse($this->createJsonRequest(self::json(self::signedNotification())), '');

        $this->assertInstanceOf(Notification::class, $event);
        $this->assertSame(self::SIGNED_TOPIC_ARN, $event->getTopicArn());
        $this->assertSame('benign', $event->getMessage());
    }

    public function testRejectsTamperedSignedField(): void
    {
        $payload = self::signedNotification();
        $payload['Message'] = 'tampered';

        $this->expectException(RejectWebhookException::class);
        $this->createParser()->parse($this->createJsonRequest(self::json($payload)), '');
    }

    /**
     * A signed JSON body can carry an extra, unsigned key whose value looks like
     * form-encoded fields. Posted as application/x-www-form-urlencoded, those
     * fields must not be what the event is built from.
     */
    public function testFormEncodedSmugglingDoesNotOverrideSignedPayload(): void
    {
        $payload = self::signedNotification();
        $payload['Extra'] = '&'.http_build_query([
            'Type' => 'SubscriptionConfirmation',
            'MessageId' => 'forged',
            'TopicArn' => self::FORGED_TOPIC_ARN,
            'Message' => 'forged',
            'Timestamp' => 't',
            'SignatureVersion' => '1',
            'Signature' => 's',
            'SigningCertURL' => 'u',
            'Token' => 't',
            'SubscribeURL' => 'http://127.0.0.1/forged',
        ]).'&q=';
        $body = self::json($payload);

        parse_str($body, $formFields);
        $request = Request::create('/', 'POST', $formFields, [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], $body);
        $this->setSnsHeaders($request);
        // Precondition: the form bag really does carry the forged fields.
        $this->assertSame(self::FORGED_TOPIC_ARN, $request->getPayload()->get('TopicArn'));

        try {
            $event = $this->createParser()->parse($request, '');
        } catch (RejectWebhookException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->assertInstanceOf(Notification::class, $event);
        $this->assertSame(self::SIGNED_TOPIC_ARN, $event->getTopicArn());
        $this->assertSame('benign', $event->getMessage());
        $this->assertSame('m1', $event->getId());
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function malformedBodies(): iterable
    {
        yield 'scalar JSON' => ['1'];
        yield 'JSON string' => ['"Notification"'];
        yield 'JSON list' => ['[]'];
        yield 'empty object' => ['{}'];
        yield 'missing keys' => [self::json(['Type' => 'Notification'])];
        yield 'unknown type' => [self::json(['Type' => 'Unknown'] + self::signedNotification())];
        yield 'array SigningCertURL' => [self::json(['SigningCertURL' => ['a']] + self::signedNotification())];
        yield 'array SignatureVersion' => [self::json(['SignatureVersion' => ['2']] + self::signedNotification())];
        yield 'array Signature' => [self::json(['Signature' => ['a']] + self::signedNotification())];
        yield 'array Message' => [self::json(['Message' => ['a']] + self::signedNotification())];
    }

    #[DataProvider('malformedBodies')]
    public function testRejectsMalformedBodyWith406(string $body): void
    {
        $this->assertRejected(fn () => $this->createParser()->parse($this->createJsonRequest($body), ''));
    }

    public function testRejectsCertificateFetchFailureWith406(): void
    {
        $parser = new RequestParser(
            new MessageValidator(static fn (string $url): string => throw new TransportException('Could not fetch certificate.')),
            new PayloadConverter(),
            ['.*'],
        );

        $this->assertRejected(fn () => $parser->parse($this->createJsonRequest(self::json(self::signedNotification())), ''));
    }

    public function testRejectsInvalidCertificateWith406(): void
    {
        $parser = new RequestParser(new MessageValidator(static fn (string $url): string => 'not a certificate'), new PayloadConverter(), ['.*']);

        $this->assertRejected(fn () => $parser->parse($this->createJsonRequest(self::json(self::signedNotification())), ''));
    }

    public function testAcceptsTopicMatchingAllowlist(): void
    {
        $parser = $this->createParser(['arn:aws:sns:us-east-1:999999999999:sender']);

        $this->assertInstanceOf(Notification::class, $parser->parse($this->createJsonRequest(self::json(self::signedNotification())), ''));
    }

    public function testAcceptsTopicMatchingAnyAllowlistPattern(): void
    {
        $parser = $this->createParser(['arn:aws:sns:us-east-1:111111111111:.*', 'arn:aws:sns:[a-z0-9-]+:999999999999:sender']);

        $this->assertInstanceOf(Notification::class, $parser->parse($this->createJsonRequest(self::json(self::signedNotification())), ''));
    }

    public function testRejectsNotificationFromForeignTopic(): void
    {
        $parser = $this->createParser([self::FORGED_TOPIC_ARN]);

        $this->assertRejected(fn () => $parser->parse($this->createJsonRequest(self::json(self::signedNotification())), ''));
    }

    public function testRejectsSubscriptionConfirmationFromForeignTopic(): void
    {
        $payload = self::sign([
            'Type' => 'SubscriptionConfirmation',
            'MessageId' => 'm2',
            'TopicArn' => self::SIGNED_TOPIC_ARN,
            'Message' => 'confirm',
            'Timestamp' => '2026-01-01T00:00:00.000Z',
            'Token' => 'token',
            'SubscribeURL' => 'https://sns.us-east-1.amazonaws.com/?Action=ConfirmSubscription',
            'SignatureVersion' => '2',
            'SigningCertURL' => 'https://sns.us-east-1.amazonaws.com/SimpleNotificationService-test.pem',
        ]);
        $parser = $this->createParser([self::FORGED_TOPIC_ARN]);

        $this->assertRejected(fn () => $parser->parse($this->createJsonRequest(self::json($payload)), ''));
        $this->assertInstanceOf(SubscriptionConfirmation::class, $this->createParser()->parse($this->createJsonRequest(self::json($payload)), ''));
    }

    public function testAllowlistPatternsAreFullMatch(): void
    {
        $payload = self::signedNotification(['TopicArn' => self::SIGNED_TOPIC_ARN.'_evil']);

        $this->assertRejected(fn () => $this->createParser([self::SIGNED_TOPIC_ARN])->parse($this->createJsonRequest(self::json($payload)), ''));
        $this->assertRejected(fn () => $this->createParser(['sns:us-east-1:999999999999:sender'])->parse($this->createJsonRequest(self::json(self::signedNotification())), ''));
    }

    public function testEmptyAllowlistRejectsEverything(): void
    {
        $this->assertRejected(fn () => $this->createParser([])->parse($this->createJsonRequest(self::json(self::signedNotification())), ''));
    }

    public function testAllowlistPatternsNeedNoEscapingOfSlashes(): void
    {
        $payload = self::signedNotification(['TopicArn' => 'arn:aws:sns:us-east-1:999999999999:a/b#c']);

        $this->assertInstanceOf(Notification::class, $this->createParser(['arn:aws:sns:us-east-1:999999999999:a/b#c'])->parse($this->createJsonRequest(self::json($payload)), ''));
    }

    public function testRejectsInvalidAllowlistPattern(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->createParser(['(unclosed']);
    }

    public function testRejectsNonStringAllowlistEntry(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->createParser([42]);
    }

    public function testAcceptsSignatureVersion1ByDefault(): void
    {
        $request = $this->createJsonRequest(self::json(self::signedNotification(['SignatureVersion' => '1'])));

        $this->assertInstanceOf(Notification::class, $this->createParser()->parse($request, ''));
    }

    public function testRejectsSignatureVersion1WhenVersion2Required(): void
    {
        $request = $this->createJsonRequest(self::json(self::signedNotification(['SignatureVersion' => '1'])));

        $this->assertRejected(fn () => $this->createParser(['.*'], true)->parse($request, ''));
    }

    public function testAcceptsSignatureVersion2WhenVersion2Required(): void
    {
        $request = $this->createJsonRequest(self::json(self::signedNotification()));

        $this->assertInstanceOf(Notification::class, $this->createParser(['.*'], true)->parse($request, ''));
    }

    private static function clockAt(string $time): ClockInterface
    {
        return new class(new \DateTimeImmutable($time)) implements ClockInterface {
            public function __construct(private readonly \DateTimeImmutable $now)
            {
            }

            public function now(): \DateTimeImmutable
            {
                return $this->now;
            }
        };
    }

    /**
     * @return iterable<string, array{0: string, 1: bool}> now (signed Timestamp is 2026-01-01T00:00:00Z, maxAge 60), accepted
     */
    public static function messageAges(): iterable
    {
        yield 'fresh' => ['2026-01-01T00:00:30Z', true];
        yield 'exactly max age' => ['2026-01-01T00:01:00Z', true];
        yield 'older than max age' => ['2026-01-01T00:01:01Z', false];
        yield 'future within max age' => ['2025-12-31T23:59:00Z', true];
        yield 'future beyond max age' => ['2025-12-31T23:58:59Z', false];
    }

    #[DataProvider('messageAges')]
    public function testMaxAge(string $now, bool $accepted): void
    {
        $parser = $this->createParser(['.*'], false, 60, self::clockAt($now));
        $request = $this->createJsonRequest(self::json(self::signedNotification()));

        if ($accepted) {
            $this->assertInstanceOf(Notification::class, $parser->parse($request, ''));
        } else {
            $this->assertRejected(fn () => $parser->parse($request, ''));
        }
    }

    public function testMaxAgeRejectsUnparseableTimestamp(): void
    {
        $parser = $this->createParser(['.*'], false, 60, self::clockAt('2026-01-01T00:00:00Z'));
        $request = $this->createJsonRequest(self::json(self::signedNotification(['Timestamp' => 'yesterday-ish'])));

        $this->assertRejected(fn () => $parser->parse($request, ''));
    }

    public function testNoMaxAgeAcceptsOldMessages(): void
    {
        $parser = $this->createParser(['.*'], false, null, self::clockAt('2030-01-01T00:00:00Z'));

        $this->assertInstanceOf(Notification::class, $parser->parse($this->createJsonRequest(self::json(self::signedNotification())), ''));
    }

    public function testMaxAgeUsesSystemClockByDefault(): void
    {
        $parser = $this->createParser(['.*'], false, 60);
        $recent = gmdate('Y-m-d\TH:i:s.000\Z', time() - 10);

        $this->assertInstanceOf(Notification::class, $parser->parse($this->createJsonRequest(self::json(self::signedNotification(['Timestamp' => $recent]))), ''));
        $this->assertRejected(fn () => $parser->parse($this->createJsonRequest(self::json(self::signedNotification())), ''));
    }

    private function assertRejected(callable $parse): void
    {
        try {
            $parse();
        } catch (RejectWebhookException $e) {
            $this->assertSame(406, $e->getStatusCode());
            $this->assertSame('Invalid SNS message.', $e->getMessage());
            $this->assertNotNull($e->getPrevious());

            return;
        }

        $this->fail('Expected RejectWebhookException.');
    }

    /**
     * @param array<mixed> $topicArns
     */
    private function createParser(array $topicArns = ['.*'], bool $requireSignatureVersion2 = false, ?int $maxAgeSeconds = null, ?ClockInterface $clock = null): RequestParser
    {
        $pem = self::$certificatePem;

        return new RequestParser(new MessageValidator(static fn (string $url): string => $pem), new PayloadConverter(), $topicArns, $requireSignatureVersion2, $maxAgeSeconds, $clock);
    }

    private function createJsonRequest(string $body): Request
    {
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body);
        $this->setSnsHeaders($request);

        return $request;
    }

    private function setSnsHeaders(Request $request): void
    {
        $request->headers->set('x-amz-sns-message-type', 'Notification');
        $request->headers->set('x-amz-sns-message-id', 'm1');
        $request->headers->set('x-amz-sns-topic-arn', self::SIGNED_TOPIC_ARN);
        $request->headers->set('x-amz-sns-subscription-arn', self::SIGNED_TOPIC_ARN.':subscription');
    }

    /**
     * @param array<string, string> $overrides
     *
     * @return array<string, string>
     */
    private static function signedNotification(array $overrides = []): array
    {
        return self::sign($overrides + [
            'Type' => 'Notification',
            'MessageId' => 'm1',
            'TopicArn' => self::SIGNED_TOPIC_ARN,
            'Message' => 'benign',
            'Timestamp' => '2026-01-01T00:00:00.000Z',
            'SignatureVersion' => '2',
            'SigningCertURL' => 'https://sns.us-east-1.amazonaws.com/SimpleNotificationService-test.pem',
        ]);
    }

    /**
     * @param array<string, string> $payload
     *
     * @return array<string, string>
     */
    private static function sign(array $payload): array
    {
        if (!isset(self::$privateKey)) {
            // Data providers run before setUpBeforeClass(); an unsigned payload
            // is fine for cases that are rejected before signature checking.
            return $payload + ['Signature' => 'unsigned'];
        }

        $stringToSign = (new MessageValidator())->getStringToSign(new AwsMessage($payload + ['Signature' => '']));
        openssl_sign($stringToSign, $signature, self::$privateKey, '1' === $payload['SignatureVersion'] ? OPENSSL_ALGO_SHA1 : OPENSSL_ALGO_SHA256);
        $payload['Signature'] = base64_encode($signature);

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function json(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
