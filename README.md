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
parameters:
    # REQUIRED. Allowlist of topic ARNs RequestParser accepts: regex bodies
    # without delimiters, each full-match (anchored). Pin the account ID.
    # An empty list rejects every message. ['.*'] accepts any topic (unsafe).
    bangpound_sns.topic_arns:
        - 'arn:aws:sns:us-east-1:123456789012:my-topic'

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

    # Autowires MessageValidator and, by #[Autowire], PayloadConverter and the
    # bangpound_sns.topic_arns parameter. The remaining arguments are optional
    # hardening: $requireSignatureVersion2 (bool), $maxAgeSeconds (int) and
    # $clock (a Psr\Clock\ClockInterface; the system clock when omitted).
    Bangpound\Sns\Webhook\RequestParser: ~
    # To opt in to the optional checks (both off by default):
    #     arguments:
    #         $requireSignatureVersion2: true   # only once every topic signs with v2
    #         $maxAgeSeconds: 86400             # generous: SNS retries for a long time

    # Registered as the `sns` consumer; collects services tagged bangpound_sns.handler,
    # indexed by their `type` attribute.
    Bangpound\Sns\RemoteEvent\Consumer: ~

    # Handlers: one per event type. Types without a handler are ignored.
    Bangpound\Sns\RemoteEvent\SubscriptionConfirmationHttpGetConsumer:
        tags: [{ name: bangpound_sns.handler, type: SubscriptionConfirmation }]

    Bangpound\Sns\RemoteEvent\UnsubscribeConfirmationConsumer:
        tags: [{ name: bangpound_sns.handler, type: UnsubscribeConfirmation }]

    App\Sns\MyNotificationHandler:   # your ConsumerInterface implementation
        tags: [{ name: bangpound_sns.handler, type: Notification }]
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
      tags: [{ name: bangpound_sns.handler, type: SubscriptionConfirmation }]
  ```

- `UnsubscribeConfirmationConsumer` logs the unsubscribe confirmation.

Register one subscription-confirmation handler, and write your own handler for `Notification`. Both shipped confirmation consumers confirm any validly signed request: see Security before using them in production.

### Event API

All three events extend `RemoteEvent\RemoteEvent` and expose:

- `getTopicArn()`, `getMessage()` and `getTimestamp()` (signed fields).
- `getSignatureVersion()`, `getSignature()` and `getSigningCertUrl()`.
- `getSubject()` on `Notification` (signed when present; `null` if absent).
- `getSubscribeUrl()` and `getToken()` on `SubscriptionConfirmation` and `UnsubscribeConfirmation` (signed).
- `getUnsubscribeUrl()` on `Notification` (**not signed**; `null` if absent).
- `getId()` (the `MessageId`), `getName()` (the SNS `Type`) and `getPayload()` from Symfony's `RemoteEvent`.

The underlying `Bangpound\Sns\Message` is available as `$event->message`, which also holds unsigned fields such as `MessageAttributes`.

### Certificate client and caching

`CertificateClient` downloads the SNS signing certificate with `verify_peer` and `verify_host` on, no redirects (`max_redirects: 0`), a 5 second timeout and a 10 second `max_duration`. On any HTTP error, transport error or non-certificate body it returns `false`, which `Aws\Sns\MessageValidator` turns into an `InvalidSnsMessageException` (so the request gets `406`). The validator itself only accepts certificate URLs on SNS hosts.

It takes an optional `Symfony\Contracts\Cache\CacheInterface` and a TTL in seconds (default 86400). Only `200` responses whose body contains `-----BEGIN CERTIFICATE-----` are cached; failures never are. Without a cache, every validation fetches the certificate. This needs `symfony/cache-contracts` (and an implementation such as `symfony/cache`).

## Security

- **The signature is the only authentication.** `RequestParser` validates it against the raw request body, parsed once; the converter only ever sees the verified data. The `x-amz-sns-*` headers are a pre-filter to cheaply reject unrelated traffic, not proof of origin. The webhook `secret` is unused: SNS does not sign requests with a shared secret.
- **Any AWS account can send your endpoint validly signed messages**, because anyone can subscribe your URL to a topic in their own account. `RequestParser` therefore requires a topic allowlist, the `bangpound_sns.topic_arns` parameter (constructor argument `$topicArns`): a list of regex bodies, each of which must match the whole `TopicArn` (as if wrapped in `^(?:...)$`, no delimiters, `/` and `#` need no escaping). It is checked after the signature, so the ARN is the signed one, and applies to all three message types, so subscription confirmations from foreign topics are rejected with `406` too. Pin the account ID. An empty list rejects every message; `['.*']` is the explicit (unsafe) allow-all. An invalid or non-string pattern throws an `InvalidArgumentException` when the parser is constructed.
- **Optional `$requireSignatureVersion2`** (default `false`): when `true`, messages signed with `SignatureVersion` 1 (SHA1) are rejected. Enable it if your topics sign with version 2 (check the topic's `SignatureVersion` attribute).
- **Optional `$maxAgeSeconds`** (default `null`, off): rejects messages whose signed `Timestamp` differs from the current time by more than this many seconds. The comparison is symmetric, so a `Timestamp` further in the future than the limit is rejected too, as is an unparseable one. Time comes from the optional `$clock` (`Psr\Clock\ClockInterface`), or the system clock when omitted. Keep it generous: SNS retries deliveries for a long time and your clock may drift. It limits replay of captured messages but does not prevent it.
- **Unsigned fields are untrusted.** The signature covers `Message`, `MessageId`, `Subject`, `Timestamp`, `TopicArn`, `Type` and, for confirmations, `SubscribeURL` and `Token`. `UnsubscribeURL`, `MessageAttributes` and any extra keys are not covered, so an attacker who replays a captured message can change them. Never fetch `getUnsubscribeUrl()` without checking the host (the way `SubscriptionConfirmationHttpGetConsumer` does for `SubscribeURL`), and never trust `MessageAttributes`.
- **Handlers must be idempotent on `MessageId`.** SNS delivers at least once, so it retries and may deliver duplicates, and a captured message can be replayed within the optional `$maxAgeSeconds` window (or at any time without it). The library does not deduplicate: handlers must.
- **`SignatureVersion` 1 (SHA1) is accepted by default** as well as 2 (SHA256), because SNS topics may still sign with version 1; see `$requireSignatureVersion2`.
- **Raw message delivery is not supported.** The body must be the SNS JSON envelope; anything else is rejected with `406`.

## Upgrading from 0.1

- **Topic allowlist required:** `RequestParser` now requires the `bangpound_sns.topic_arns` parameter, a list of full-match regexes for the topic ARNs you accept (pin the account ID). Without it the container fails to compile; messages from other topics are rejected with `406`.
- **`getUnsubscribeURL()` renamed to `getUnsubscribeUrl()`**, matching `getSubscribeUrl()` and `getSigningCertUrl()`. PHP method names are case-insensitive, so existing calls keep working; update them for consistency.
- **Handler tag renamed:** `app.sns.handler` is now `bangpound_sns.handler`. Update the tags on your handler services; the `type` attribute is unchanged.
- **`Messenger\MessageDecoder` removed**, together with the `sns_router` parameter and the `app.sns.message_factory` tag. Remove them from your configuration and route notifications in your own `Notification` handler.
- **Caching helpers removed:** `HttpClient\FakeCacheHeaderClient`, `FakeCacheHeaderResponse` and the `certificate_client.http_client.caching` service are gone. Pass a cache to `CertificateClient` instead.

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
