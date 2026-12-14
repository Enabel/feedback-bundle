# Changelog

## [v0.3.1](https://github.com/Enabel/feedback-bundle/tree/v0.3.1) (2026-12-14)

**Implemented enhancements:**

- `<twig:Enabel:Feedback:StandaloneAssets />` takes a `nonce`: its module script carries it, so the widget loads on the error page of a host with a nonce-based Content Security Policy (`'strict-dynamic'`).

## [v0.3.0](https://github.com/Enabel/feedback-bundle/tree/v0.3.0) (2026-12-14)

**Implemented enhancements:**

- "My requests" lists what is still being followed first, the last one that moved on top, and folds the closed requests (in production, resolved, refused, not a bug) under a "Closed (n)" block. The count on the tab is the number of requests still being followed.

## [v0.2.0](https://github.com/Enabel/feedback-bundle/tree/v0.2.0) (2026-12-14)

**Implemented enhancements:**

- New closing state `resolved` (the request was settled without development): `en` and `fr` labels, the badge colour of "In production", a short "Received → Resolved" path in the detail view, and its explanation shown in the thread like the reason of a refusal.
- A state the widget has no label for (a newer Feedback server) is shown as its raw value made readable (`some_state` → "Some state"), with the neutral badge and no progress path.

## [v0.1.0](https://github.com/Enabel/feedback-bundle/tree/v0.1.0) (2026-12-14)

**Implemented enhancements:**

- Bundle skeleton, `enabel_feedback.dsn` configuration, Feedback API client, requester resolver and context collector.
- Same-origin widget endpoints under `/_feedback`.
- Widget: `<twig:Enabel:Feedback:Widget />` component, Stimulus controller `enabel--feedback--widget`, self-contained styles, `en` and `fr` labels. Off, without container error, when the host lacks SecurityBundle or CSRF protection.
- Error page: `<twig:Enabel:Feedback:StandaloneAssets />` loads the widget on a page without import map (the `head` block of `enabel/ux`'s ErrorPage), with the host's own Stimulus, no inline script; renders nothing rather than fail. The widget stays hidden until its controller connects, in every mode; in error mode it renders nothing when the CSRF token cannot be read. The controller module is split into `widget.js` (no imports) and `widget_controller.js`.
- Under `switch_user` the requester is the original user; the context names the impersonated one.
- An expired session (firewall redirect, 401, 403, a login page) is reported as such, without retry. Calls to Feedback are capped in total duration and follow no redirect; a refused token logs a warning. A file refused by PHP's upload limits (`upload_max_filesize`, `post_max_size`) is reported as too large. Turbo: the panel is reset before the page is cached.
