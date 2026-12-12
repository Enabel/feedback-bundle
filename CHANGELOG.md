# Changelog

## Unreleased

- Bundle skeleton, `enabel_feedback.dsn` configuration, Feedback API client, requester resolver and context collector.
- Same-origin widget endpoints under `/_feedback`.
- Widget: `<twig:Enabel:Feedback:Widget />` component, Stimulus controller `enabel--feedback--widget`, self-contained styles, `en` and `fr` labels. Off, without container error, when the host lacks SecurityBundle or CSRF protection.
- Error page: `<twig:Enabel:Feedback:StandaloneAssets />` loads the widget on a page without import map (the `head` block of `enabel/ux`'s ErrorPage), with the host's own Stimulus, no inline script; renders nothing rather than fail. In error mode the widget stays hidden until its controller connects. The controller module is split into `widget.js` (no imports) and `widget_controller.js`.
- The `autoimport` of the stylesheet uses its logical path, `@enabel/feedback-bundle/feedback-widget.css`.
