# Enabel Feedback Bundle

[![CI](https://github.com/Enabel/feedback-bundle/actions/workflows/ci.yml/badge.svg)](https://github.com/Enabel/feedback-bundle/actions/workflows/ci.yml)

Feedback widget for Enabel Symfony applications. A same-origin controller of the host application relays the user's declaration to the central Feedback application through its server-to-server API.

The widget is a floating button and a panel, present on every page for a logged-in user: declare a bug or propose an improvement (with pasted screenshots or dropped files), then follow one's own requests and answer in their thread. On an error page the button draws attention and the Sentry event is attached to the declaration.

## Requirements

- Symfony 8 with `symfony/security-bundle` (a firewall covering `/_feedback`) and `framework.csrf_protection`. Without them the widget is simply off: the component renders nothing and the endpoints answer 404.
- Twig, `symfony/ux-twig-component`, `symfony/stimulus-bundle` and AssetMapper, as in every Enabel application built on `enabel/ux`.
- The translator, for the labels (`en`, `fr`, domain `EnabelFeedback`).

## Installation

``` bash
composer require enabel/feedback-bundle
```

1. Register the bundle if Flex did not (`config/bundles.php`): `Enabel\Feedback\EnabelFeedbackBundle::class => ['all' => true]`.
2. Declare `FEEDBACK_DSN=` (empty) in `.env`, and the real value in the production environment only (see below).
3. Import the routes (see [Routes](#routes)).
4. Enable the Stimulus controller. Flex adds it to `assets/controllers.json` (the package has the `symfony-ux` keyword); otherwise add it by hand:

    ```json
    "@enabel/feedback-bundle": {
        "widget": {
            "enabled": true,
            "fetch": "lazy",
            "autoimport": {
                "@enabel/feedback-bundle/dist/feedback-widget.css": true
            }
        }
    }
    ```

    The bundle maps its `assets/dist` directory in AssetMapper under `@enabel/feedback-bundle`; the stylesheet comes with the controller, nothing to import in `app.js`.
5. Place the component in the base layout, and in the error template with `error`:

    ```twig
    {# templates/base.html.twig, at the end of the body #}
    <twig:Enabel:Feedback:Widget />

    {# templates/bundles/TwigBundle/Exception/error.html.twig #}
    <twig:Enabel:Feedback:Widget :error="true" />
    ```

## Widget

- The component renders nothing when the widget is disabled (empty DSN), when the host lacks the security services or the routes, and for an anonymous visitor.
- It renders `data-*` attributes for the controller `enabel--feedback--widget`: the endpoint URLs, the CSRF token (id `enabel_feedback`), the current route, `error` and, on an error page, the id of the last Sentry event.
- The styles are self-contained (classes prefixed with `fbk-`, the host's element styles reverted inside the widget), above Bootstrap modals (`z-index: 1100`), with the main colour read from `--bs-primary`.
- A link to the host application with `?feedback=<reference>` (as in the e-mails sent to external requesters) opens the widget on that request.
- Do not list `enabel_feedback` in `framework.csrf_protection.stateless_token_ids`: the token is a session token.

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

## Requester (identity resolver)

`Enabel\Feedback\Identity\DefaultRequesterResolver` reads `getEmail()` (else `getUserIdentifier()`), `getDisplayName()` and `getLocale()` on the user when they exist. A user whose e-mail does not end with `@enabel.be` is external. An application with another user model aliases its own implementation:

```yaml
# config/services.yaml
services:
    Enabel\Feedback\Identity\RequesterResolverInterface: '@App\Feedback\RequesterResolver'
```

## Routes

Import the routes in the host application (`config/routes/enabel_feedback.php`):

```php
return static function (RoutingConfigurator $routes): void {
    $routes->import('@EnabelFeedbackBundle/config/routes.php');
};
```

They live under `/_feedback` and need `symfony/security-bundle` with a firewall covering that path, and `framework.csrf_protection`. Every endpoint answers 404 when the widget is disabled, 401 to an anonymous user and 403 without a valid `X-CSRF-Token` header (token id `enabel_feedback`).

## Sentry

`sentry/sentry` is optional: when installed, the error page renders the id of its Sentry event and the widget sends it with the declaration.

## License

MIT License (MIT): see the [License File](LICENSE) for more details.
