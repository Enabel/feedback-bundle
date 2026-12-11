# Enabel Feedback Bundle

[![CI](https://github.com/Enabel/feedback-bundle/actions/workflows/ci.yml/badge.svg)](https://github.com/Enabel/feedback-bundle/actions/workflows/ci.yml)

Feedback widget for Enabel Symfony applications. A same-origin controller of the host application relays the user's declaration to the central Feedback application through its server-to-server API.

This version provides the configuration, the API client, the requester identity and the context collection. The widget itself comes next.

## Installation

``` bash
composer require enabel/feedback-bundle
```

## Configuration

One variable, on the model of `SENTRY_DSN`: the token is the user part of the URL, the host is the one of Feedback, the path is the application key.

``` bash
FEEDBACK_DSN=https://<token>@feedback.enabel.be/impala
```

``` yaml
# config/packages/enabel_feedback.yaml
enabel_feedback:
    dsn: '%env(FEEDBACK_DSN)%' # the default
```

An empty or unset `FEEDBACK_DSN` disables the widget, without any container error. A malformed DSN written literally in the configuration stops the container build. A malformed `FEEDBACK_DSN` is only known at runtime: the widget is then disabled, and an error (without the DSN) is logged when the client is built.

## Requester

`Enabel\Feedback\Identity\DefaultRequesterResolver` reads `getEmail()` (else `getUserIdentifier()`), `getDisplayName()` and `getLocale()` on the user when they exist. A user whose e-mail does not end with `@enabel.be` is external. An application with another user model aliases its own `RequesterResolverInterface` implementation.

## Routes

Import the routes in the host application (`config/routes/enabel_feedback.php`):

```php
return static function (RoutingConfigurator $routes): void {
    $routes->import('@EnabelFeedbackBundle/config/routes.php');
};
```

They live under `/_feedback` and need `symfony/security-bundle` with a firewall covering that path, and `framework.csrf_protection`. Every endpoint answers 404 when the widget is disabled, 401 to an anonymous user and 403 without a valid `X-CSRF-Token` header (token id `enabel_feedback`).

## Sentry

`sentry/sentry` is optional: when installed, the id of the last Sentry event is attached to the declaration.

## License

MIT License (MIT): see the [License File](LICENSE) for more details.
