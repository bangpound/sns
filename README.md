# bangpound/sns

Receive AWS SNS HTTP(S) notifications in a Symfony application using the [Webhook](https://symfony.com/doc/current/webhook.html) and RemoteEvent components.

The library checks that a request comes from SNS, verifies the message signature against AWS's signing certificate, and turns the payload into one of three typed remote events. It also ships consumers that confirm subscriptions, plus an optional decoder that maps notifications to your own message objects.

## Requirements

- PHP >= 8.4
- Symfony 7.1+ or 8.x: `webhook`, `remote-event`, `http-foundation`, `http-client`, `dependency-injection`
- `aws/aws-sdk-php` and `aws/aws-php-sns-message-validator`

The Symfony components are dev dependencies of this library, so your application must require them itself.

## Installation

```bash
composer require bangpound/sns
```

## How it works

1. `RequestMatcher\SnsHeaderRequestMatcher` only accepts requests that carry the `x-amz-sns-message-type`, `x-amz-sns-message-id` and `x-amz-sns-topic-arn` headers. It also requires `x-amz-sns-subscription-arn`, except on subscription confirmations.
2. `Webhook\RequestParser` accepts only JSON `POST` requests that pass that header check. It validates the signature with the AWS `MessageValidator` and answers `406` if validation fails.
3. `RemoteEvent\PayloadConverter` maps the SNS `Type` field to a `Notification`, `SubscriptionConfirmation` or `UnsubscribeConfirmation` event.
4. `RemoteEvent\Consumer` (registered as the `sns` remote event consumer) passes each event to the handler registered for its type. Types without a handler are ignored.

## Wiring it up

The library has no bundle. Your application registers the services. Each class declares its dependencies with autowiring attributes, so with autowiring enabled you supply these pieces:

| What | Name the library expects |
|---|---|
| Webhook route | Point a `framework.webhook.routing` entry at `Bangpound\Sns\Webhook\RequestParser`. The `Consumer` is registered under the name `sns`. |
| Signature validator | An `Aws\Sns\MessageValidator` service, built with `Bangpound\Sns\CertificateClient` as its certificate client |
| Certificate HTTP client | A service named `certificate_client.http_client.caching` (see below) |
| Event handlers | Services tagged `app.sns.handler`, each with a `type` attribute: `Notification`, `SubscriptionConfirmation` or `UnsubscribeConfirmation` |

An example `config/packages/webhook.yaml`:

```yaml
framework:
    webhook:
        routing:
            sns:
                service: Bangpound\Sns\Webhook\RequestParser
```

SNS then posts to `/webhook/sns` if you use Symfony's default webhook route prefix.

### Handlers

Each handler implements Symfony's `ConsumerInterface`. The library provides:

- `SubscriptionConfirmationApiConsumer` confirms a subscription through the SNS API (`ConfirmSubscription` with `AuthenticateOnUnsubscribe`). Unsubscribing then requires an authenticated request. Needs an `Aws\Sns\SnsClient`.
- `SubscriptionConfirmationHttpGetConsumer` confirms a subscription by sending a `GET` to the message's `SubscribeURL`. Needs a Symfony HTTP client.
- `UnsubscribeConfirmationConsumer` logs the unsubscribe confirmation.

Register one subscription-confirmation handler, and write your own handler for `Notification`.

```yaml
services:
    Bangpound\Sns\RemoteEvent\SubscriptionConfirmationHttpGetConsumer:
        tags: [{ name: app.sns.handler, type: SubscriptionConfirmation }]

    Bangpound\Sns\RemoteEvent\UnsubscribeConfirmationConsumer:
        tags: [{ name: app.sns.handler, type: UnsubscribeConfirmation }]

    App\Sns\MyNotificationHandler:
        tags: [{ name: app.sns.handler, type: Notification }]
```

The events give typed access to the message: `getTopicArn()`, `getMessage()` and `getTimestamp()` on all three; `getSubject()` on `Notification`; `getSubscribeUrl()` and `getToken()` on the confirmation events. The underlying `Bangpound\Sns\Message` is available as `$event->message`.

### Certificate caching

`CertificateClient` fetches the SNS signing certificate with `verify_peer` and `verify_host` turned on. AWS certificate responses don't reliably carry cache headers. `HttpClient\FakeCacheHeaderClient` is an HTTP client decorator that sets `Cache-Control: public, max-age=2592000` (30 days) on every response. To make certificates cacheable, put it under a caching HTTP client and register the result as `certificate_client.http_client.caching`.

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

CI runs the tests on PHP 8.4 and 8.5 against the lowest and highest allowed dependencies, runs the linters plus `composer validate` and `composer audit`, and posts a code coverage summary on each pull request.

Changes are made test-first and go through pull requests. See [AGENTS.md](AGENTS.md) for contributor and agent guidelines.

## License

MIT. See [LICENSE](LICENSE).
