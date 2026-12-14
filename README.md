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
                "@enabel/feedback-bundle/feedback-widget.css": true
            }
        }
    }
    ```

    The bundle maps its `assets/dist` directory in AssetMapper under `@enabel/feedback-bundle`, so the logical paths have no `dist/` (`bin/console debug:asset-map | grep feedback`); the stylesheet comes with the controller, nothing to import in `app.js`. The controller module imports `widget.js` (its body, shared with the error page), so a normal page loads one more small module than the controller itself.
5. Place the component in the base layout:

    ```twig
    {# templates/base.html.twig, at the end of the body #}
    <twig:Enabel:Feedback:Widget />
    ```

6. Add it to the error page (see [Error page](#error-page)).

## Error page

The error page of an Enabel application is `<twig:Enabel:Ux:ErrorPage>`: a self-contained page that loads no import map and no Stimulus on purpose (it must keep working when the asset pipeline is broken; `importmap()` throws at render time when an entrypoint or a mapped file is missing). The widget therefore comes with its own assets, through a second component, one line in each block of the error page. This needs `enabel/ux` 2.12.0 or later, the release that added the ErrorPage `head` and `body_end` blocks.

```twig
{# templates/bundles/TwigBundle/Exception/error.html.twig #}
<twig:Enabel:Ux:ErrorPage
    :statusCode="status_code"
    title="{{ 'app.error.title'|trans }}"
    message="{{ 'app.error.message'|trans }}"
>
    <twig:block name="head">{% if status_code >= 500 %}<twig:Enabel:Feedback:StandaloneAssets />{% endif %}</twig:block>
    <twig:block name="body_end">{% if status_code >= 500 %}<twig:Enabel:Feedback:Widget :error="true" />{% endif %}</twig:block>
</twig:Enabel:Ux:ErrorPage>
```

The template serves every status, and error mode (alert button, "bug" preselected) only fits a server error: below 500 (a 403, or a 404 raised after the firewall) render nothing. The normal mode is not an option on this page: its controller comes from the application's import map, which the error page does not load, so the widget would never show.

- `<twig:Enabel:Feedback:StandaloneAssets />` renders the widget's stylesheet and one module script, `standalone.js`. That script imports the application's own Stimulus (the file behind `@hotwired/stimulus` in `importmap.php`, no second copy) and the widget by URL, then starts the widget. Every URL is resolved by AssetMapper on the server and digested; there is no import map and no inline script, so a Content Security Policy needs no `'unsafe-inline'`: `'self'` in `script-src` and `style-src` (and `connect-src`, as on every page) is enough when the assets are served from the application's origin, unless `script-src` is nonce-based (next point). An application that serves its assets from another origin (`framework.assets.base_urls`, a CDN) must allow that origin in `script-src` and `style-src`, as it already does for its other pages.
- **Nonce-based Content Security Policy.** When `script-src` has `'strict-dynamic'` (or no `'self'`), the browser blocks a script without the page's nonce: pass it, `<twig:Enabel:Feedback:StandaloneAssets nonce="{{ csp_nonce('script') }}" />` with NelmioSecurityBundle. The modules `standalone.js` imports are trusted through it. The stylesheet needs `'self'` in `style-src`.
- `:error="true"`: the button draws attention, "bug" is preselected and the Sentry event of the error is attached to the declaration.
- **Fail-soft.** The error page never fails because of the widget. `StandaloneAssets` renders nothing when the widget is off (empty DSN, anonymous visitor, no security services or routes), when AssetMapper or the Asset component is absent, when `importmap.php` has no `@hotwired/stimulus` or cannot be read, or when any of the files is missing; it never throws. In error mode the widget also renders nothing when the CSRF token cannot be read (a session store that fails while the error page renders). The widget is rendered hidden and only shows once its controller connects, so a script that is missing, blocked or failing leaves a complete error page without a dead button.
- On a page that has an import map, `standalone.js` does nothing (StimulusBundle starts the widget there). On a page without one where Stimulus already runs (an error page rendered by Turbo, whose previous application keeps observing the document; an application built with Encore), `standalone.js` starts a second Stimulus application that registers only the widget: the controller then connects twice to the same element, and only the first one connected acts. The other ignores every action and takes over only if the first one disconnects, so a click is handled once and a declaration is sent once.
- An error raised before the firewall (a 404 on an unknown URL, for instance) has no logged-in user: no widget there.

## Widget

- The component renders nothing when the widget is disabled (empty DSN), when the host lacks the security services or the routes, and for an anonymous visitor.
- The widget is rendered `hidden` and shows when its Stimulus controller connects: the stylesheet is loaded with the (lazy) controller, so the button never sits unstyled in the page.
- With Turbo, the panel is closed and its transient state reset before Turbo caches the page (`turbo:before-cache`), so a page restored from the cache never shows an open panel with dead buttons. Without Turbo this does nothing.
- Attachments go through the host's PHP before they are relayed: set `upload_max_filesize` to at least `10M` and `post_max_size` above it, for example `12M` (the widget accepts files up to 10 MB, and the request carries a little more than the file). A file PHP refuses is reported to the user as too large.
- It renders `data-*` attributes for the controller `enabel--feedback--widget`: the endpoint URLs, the CSRF token (id `enabel_feedback`), the current route, `error` and, on an error page, the id of the last Sentry event.
- The styles are self-contained (classes prefixed with `fbk-`, the host's element styles reverted inside the widget), above Bootstrap modals (`z-index: 1100`), with the main colour read from `--bs-primary`.
- A link to the host application with `?feedback=<reference>` (as in the e-mails sent to external requesters) opens the widget on that request.
- Do not list `enabel_feedback` in `framework.csrf_protection.stateless_token_ids`: the token is a session token.

## Configuration

One variable, on the model of `SENTRY_DSN`: the token is the user part of the URL, the host is the one of Feedback, the path is the application key. The application key is informative (it says which application the DSN is for, and is checked to be present): the token alone selects the application on the Feedback side.

``` bash
FEEDBACK_DSN=https://<token>@feedback.enabel.be/impala
```

``` yaml
# config/packages/enabel_feedback.yaml
enabel_feedback:
    dsn: '%env(FEEDBACK_DSN)%' # the default
```

An empty or unset `FEEDBACK_DSN` disables the widget, without any container error. A malformed DSN written literally in the configuration stops the container build. A malformed `FEEDBACK_DSN` is only known at runtime: the widget is then disabled, and an error (without the DSN) is logged when the client is built. A token that Feedback refuses (401 or 403: a wrong DSN, or a token rotated or revoked) logs a warning without the DSN, once per client (under PHP-FPM, once per request that reaches Feedback; with a long-running runtime, once per worker); users see "Feedback is not responding".

Calls to Feedback time out after 5 seconds without data, last at most 15 seconds (30 for an attachment) and follow no redirect.

**Never set a real DSN in a debug environment** (`APP_DEBUG=1`): the Symfony profiler records the environment variables and the options of every HTTP client request, bearer token included, and the bundle cannot hide them. The DSN belongs to the production environment only; previews and local copies keep it empty.

## Requester (identity resolver)

`Enabel\Feedback\Identity\DefaultRequesterResolver` reads `getEmail()` (else `getUserIdentifier()`), `getDisplayName()` and `getLocale()` on the user when they exist. A user whose e-mail does not end with `@enabel.be` is external. An application with another user model aliases its own implementation:

```yaml
# config/services.yaml
services:
    Enabel\Feedback\Identity\RequesterResolverInterface: '@App\Feedback\RequesterResolver'
```

The resolver's e-mail is the requester's address at Feedback, which requires an e-mail: a host whose user identifier is not an e-mail (and whose user has no `getEmail()`) must provide its own resolver, or Feedback refuses its declarations and its lists.

**Impersonation (`switch_user`).** While an administrator impersonates someone, the requester is the administrator, the person actually at the keyboard: the widget is shown for them, "My requests" lists their requests, and declarations, replies and attachments are sent in their name, so that Feedback never mails a person who wrote nothing. The declaration's context gains `impersonating`, the identifier of the impersonated user, to tell what the administrator was looking at (a Feedback server that does not know the key ignores it). This is resolved in one place, `Enabel\Feedback\Identity\RequesterUser`, before the resolver is called: a custom resolver receives the original user too.

## Routes

Import the routes in the host application, in YAML (`config/routes/enabel_feedback.yaml`):

```yaml
enabel_feedback:
    resource: '@EnabelFeedbackBundle/config/routes.php'
```

or in PHP (`config/routes/enabel_feedback.php`):

```php
return static function (RoutingConfigurator $routes): void {
    $routes->import('@EnabelFeedbackBundle/config/routes.php');
};
```

The resource is the bundle's PHP route file in both cases.

They live under `/_feedback` and need `symfony/security-bundle` with a firewall covering that path, and `framework.csrf_protection`. Every endpoint answers 404 when the widget is disabled, 401 to an anonymous user and 403 without a valid `X-CSRF-Token` header (token id `enabel_feedback`).

The 401 is what a host gives when its firewall has no redirecting entry point. Most hosts redirect an expired session to their login page before the bundle's controller runs: the widget does not follow that redirect, and treats it, like a 401, a 403 or a success whose body is not the expected JSON (a login page), as an expired session ("Your session has expired. Reload the page"), with no retry and without losing what the user typed.

## Sentry

`sentry/sentry` is optional: when installed, the error page renders the id of its Sentry event and the widget sends it with the declaration.

## License

MIT License (MIT): see the [License File](LICENSE) for more details.
