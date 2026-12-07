# bangpound/sns

Receive AWS SNS HTTP(S) notifications in a Symfony application using the [Webhook](https://symfony.com/doc/current/webhook.html) and RemoteEvent components.

The library checks that a request comes from SNS, verifies the message signature against AWS's signing certificate, and turns the payload into one of three typed remote events. It also ships consumers that confirm subscriptions, plus an optional decoder that maps notifications to your own message objects.

## Requirements

- PHP >= 8.3
- Symfony 7.1+ or 8.x

The Symfony components and `aws/aws-php-sns-message-validator` are installed with the library. `symfony/http-client` (for `CertificateClient` and `SubscriptionConfirmationHttpGetConsumer`; only the contracts are required) and `aws/aws-sdk-php` (only for `SubscriptionConfirmationApiConsumer`) are optional and not installed with the library.

## Installation

```bash
composer require bangpound/sns
```

## How it works

1. `RequestMatcher\SnsHeaderRequestMatcher` only accepts requests that carry the `x-amz-sns-message-type` (one of the three known types), `x-amz-sns-message-id` and `x-amz-sns-topic-arn` headers. It also requires `x-amz-sns-subscription-arn`, except on subscription confirmations. This is a cheap pre-filter, not authentication: anyone can send these headers.
2. `Webhook\RequestParser` accepts only `POST` requests whose body is valid JSON (the `Content-Type` is not checked; SNS sends `text/plain`) and that pass the header check. It then parses the raw body into a `Message`, validates the signature with the AWS `MessageValidator`, and converts exactly the verified data. A request that does not match, or whose body is not a well-formed, validly signed SNS message, is rejected with `406`.
3. `RemoteEvent\PayloadConverter` maps the SNS `Type` field to a `Notification`, `SubscriptionConfirmation` or `UnsubscribeConfirmation` event.
4. `RemoteEvent\Consumer` (registered as the `sns` remote event consumer) passes each event to the handler registered for its type. Types without a handler are ignored.

Only the standard SNS JSON envelope is supported. Subscriptions with **raw message delivery** enabled send the bare message body, which cannot be verified, so such requests are rejected with `406`. Leave raw message delivery off.

## Wiring it up

The library has no bundle. Your application registers the services. The example below is a complete `config/services.yaml` fragment, assuming `_defaults: { autowire: true, autoconfigure: true }`. `autoconfigure` matters: it is what registers `Consumer` as the `sns` remote event consumer (via `#[AsRemoteEventConsumer]`) and injects a logger into the consumers (they implement `LoggerAwareInterface`).

```yaml
services:
    _defaults:
        autowire: true
        autoconfigure: true

    # Fetches (and caches) SNS signing certificates. Needs symfony/http-client
    # for the `http_client` service; $cache is optional.
    Bangpound\Sns\CertificateClient:
        arguments:
            $httpClient: '@http_client'
            $cache: '@cache.app'   # or a dedicated pool; omit to fetch on every request
            $ttl: 86400

    # The validator MUST be given the CertificateClient. Autowired bare, its
    # optional $certClient argument is skipped and the AWS library silently
    # falls back to file_get_contents(): no timeout, no caching, no error handling.
    Aws\Sns\MessageValidator:
        arguments:
            $certClient: '@Bangpound\Sns\CertificateClient'

    Bangpound\Sns\RemoteEvent\PayloadConverter: ~

    # Autowires MessageValidator and (by #[Autowire]) PayloadConverter.
    Bangpound\Sns\Webhook\RequestParser: ~

    # Registered as the `sns` consumer; collects services tagged app.sns.handler,
    # indexed by their `type` attribute.
    Bangpound\Sns\RemoteEvent\Consumer: ~

    # Handlers: one per event type. Types without a handler are ignored.
    Bangpound\Sns\RemoteEvent\SubscriptionConfirmationHttpGetConsumer:
        tags: [{ name: app.sns.handler, type: SubscriptionConfirmation }]

    Bangpound\Sns\RemoteEvent\UnsubscribeConfirmationConsumer:
        tags: [{ name: app.sns.handler, type: UnsubscribeConfirmation }]

    App\Sns\MyNotificationHandler:   # your ConsumerInterface implementation
        tags: [{ name: app.sns.handler, type: Notification }]
```

`config/packages/webhook.yaml`:

```yaml
framework:
    webhook:
        routing:
            sns:    # also the name of the remote event consumer
                service: Bangpound\Sns\Webhook\RequestParser
                secret: ~   # not used by this library; see Security
```

Symfony's webhook recipe normally adds the route import for you (`@FrameworkBundle/Resources/config/routing/webhook.php` with prefix `/webhook`). SNS then posts to `/webhook/sns`; give that HTTPS URL to the SNS subscription.

### Handlers

Each handler implements Symfony's `ConsumerInterface`. The library provides:

- `SubscriptionConfirmationHttpGetConsumer` confirms a subscription by sending a `GET` (no redirects) to the message's `SubscribeURL`. It refuses, and only logs a warning for, URLs that are not `https` on an `sns.<region>.amazonaws.com` (or `.com.cn`) host without credentials or port. Needs a Symfony `HttpClientInterface`.
- `SubscriptionConfirmationApiConsumer` confirms through the SNS API (`ConfirmSubscription` with `AuthenticateOnUnsubscribe`), so unsubscribing then requires an authenticated request. Requires `aws/aws-sdk-php` and an `Aws\Sns\SnsClient` service **configured for the region of the topic**; the call fails for topics in other regions, so you need one client per region you accept. It replaces the HTTP GET consumer rather than complementing it:

  ```yaml
  Aws\Sns\SnsClient:
      arguments:
          - { region: 'us-west-2', version: '2010-03-31' }

  Bangpound\Sns\RemoteEvent\SubscriptionConfirmationApiConsumer:
      tags: [{ name: app.sns.handler, type: SubscriptionConfirmation }]
  ```

- `UnsubscribeConfirmationConsumer` logs the unsubscribe confirmation.

Register one subscription-confirmation handler, and write your own handler for `Notification`. Both shipped confirmation consumers confirm any validly signed request: see Security before using them in production.

### Event API

All three events extend `RemoteEvent\RemoteEvent` and expose:

- `getTopicArn()`, `getMessage()` and `getTimestamp()` (signed fields).
- `getSignatureVersion()`, `getSignature()` and `getSigningCertUrl()`.
- `getSubject()` on `Notification` (signed when present; `null` if absent).
- `getSubscribeUrl()` and `getToken()` on `SubscriptionConfirmation` and `UnsubscribeConfirmation` (signed).
- `getUnsubscribeURL()` on `Notification` (**not signed**; `null` if absent).
- `getId()` (the `MessageId`), `getName()` (the SNS `Type`) and `getPayload()` from Symfony's `RemoteEvent`.

The underlying `Bangpound\Sns\Message` is available as `$event->message`, which also holds unsigned fields such as `MessageAttributes`.

### Certificate client and caching

`CertificateClient` downloads the SNS signing certificate with `verify_peer` and `verify_host` on, no redirects (`max_redirects: 0`), a 5 second timeout and a 10 second `max_duration`. On any HTTP error, transport error or non-certificate body it returns `false`, which `Aws\Sns\MessageValidator` turns into an `InvalidSnsMessageException` (so the request gets `406`). The validator itself only accepts certificate URLs on SNS hosts.

It takes an optional `Symfony\Contracts\Cache\CacheInterface` and a TTL in seconds (default 86400). Only `200` responses whose body contains `-----BEGIN CERTIFICATE-----` are cached; failures never are. Without a cache, every validation fetches the certificate. This needs `symfony/cache-contracts` (and an implementation such as `symfony/cache`).

> **Upgrading:** `HttpClient\FakeCacheHeaderClient` and `FakeCacheHeaderResponse` were removed (breaking change), as was the `certificate_client.http_client.caching` service they were meant to feed. Pass a cache to `CertificateClient` instead.

## Security

- **The signature is the only authentication.** `RequestParser` validates it against the raw request body, parsed once; the converter only ever sees the verified data. The `x-amz-sns-*` headers are a pre-filter to cheaply reject unrelated traffic, not proof of origin. The webhook `secret` is unused: SNS does not sign requests with a shared secret.
- **Any AWS account can send your endpoint validly signed messages.** Anyone can subscribe your URL to a topic in their own account, and the signature will be valid. The shipped confirmation consumers confirm every such request, and your `Notification` handler will receive anything those topics publish. Consumers should check `getTopicArn()` against an allowlist of topics (or at least of account IDs) before acting. A built-in allowlist is under consideration and tracked separately; until then, do it in your handlers.
- **`MessageDecoder` patterns** are full-match. Pin the account ID in `topic_arn` patterns, or a same-named topic in another account matches.
- **Unsigned fields are untrusted.** The signature covers `Message`, `MessageId`, `Subject`, `Timestamp`, `TopicArn`, `Type` and, for confirmations, `SubscribeURL` and `Token`. `UnsubscribeURL`, `MessageAttributes` and any extra keys are not covered, so an attacker who replays a captured message can change them. Never fetch `getUnsubscribeURL()` without checking the host (the way `SubscriptionConfirmationHttpGetConsumer` does for `SubscribeURL`), and never trust `MessageAttributes`.
- **Handlers must be idempotent on `MessageId`.** There is no timestamp or replay check, so a captured message can be replayed, and SNS itself retries deliveries and may deliver duplicates.
- **`SignatureVersion` 1 (SHA1) is accepted** as well as 2 (SHA256), because SNS topics may still sign with version 1.
- **Raw message delivery is not supported.** The body must be the SNS JSON envelope; anything else is rejected with `406`.

## Routing notifications to messages (optional)

`Messenger\MessageDecoder` turns a `Notification` into an object of your choosing, typically a Symfony Messenger message. It matches the topic ARN, and optionally the subject, against regex patterns. It reads its routing table from the `sns_router` container parameter and finds factories in services tagged `app.sns.message_factory`.

```yaml
parameters:
    sns_router:
        -   factory: App\Sns\DonationMessageFactory
            topic_arn:
                - 'arn:aws:sns:(?<region>[\w-]+):123456789012:donation_notifications'
            subject:
                - '(?<subject>.+) Notification'
```

Register the decoder and tag each factory (a callable service, referenced by its service id in `factory`):

```yaml
services:
    Bangpound\Sns\Messenger\MessageDecoder: ~   # reads %sns_router% and the app.sns.message_factory locator

    App\Sns\DonationMessageFactory:
        tags: [app.sns.message_factory]
```

```php
$message = $decoder($notification->getTopicArn(), $notification->getSubject(), $notification);
```

Patterns are regular expression bodies without delimiters, and each must match the whole topic ARN or subject (they are anchored, as if wrapped in `^(?:...)$`). Pin the account ID, as in the example, so a topic with the same name in another AWS account cannot match. A route applies when the topic ARN matches one of its `topic_arn` patterns and, if the route has `subject` patterns, the subject is not null and matches one of them. `subject` is optional; a route without it applies to any subject, including none. Exactly one route must apply. Otherwise the decoder throws a `RuntimeException`. Invalid routes or patterns throw an `InvalidArgumentException` when the decoder is constructed.

The factory is called with the `Notification`, then one array of named captures for each matching `topic_arn` pattern, then one for each matching `subject` pattern.

## Development

```bash
composer install
vendor/bin/phpunit                 # Tests
vendor/bin/phpstan analyse         # Static analysis (level 8)
vendor/bin/php-cs-fixer check      # Code style (@Symfony); `fix` to apply
```

PHPUnit runs in strict mode: every test class needs coverage metadata (`#[CoversClass]`), and risky tests and warnings fail the run. Sample SNS payloads for all three message types live in `tests/fixtures/sns/`.

CI runs the tests on PHP 8.3, 8.4 and 8.5 against the lowest and highest allowed dependencies, runs the linters plus `composer validate` and `composer audit`, and posts a code coverage summary on each pull request.

Changes are made test-first and go through pull requests. See [AGENTS.md](AGENTS.md) for contributor and agent guidelines.

## License

MIT. See [LICENSE](LICENSE).
