<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Feedback\Twig\Component;

use Enabel\Feedback\Context\LastSentryEventId;
use Enabel\Feedback\Controller\WidgetController;
use Enabel\Feedback\Twig\WidgetVisibility;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * <twig:Enabel:Feedback:Widget /> in the layout, <twig:Enabel:Feedback:Widget :error="true" /> in the
 * error template. Renders nothing when the bundle is disabled, when the host lacks the security services
 * or the routes, and for an anonymous visitor: the widget never breaks the host page. The widget is rendered
 * hidden and shows when its controller connects: never unstyled in the page flow (the stylesheet comes with the
 * lazy controller), and on an error page whose scripts fail, no dead button.
 */
final class Widget
{
    public const string DOMAIN = 'EnabelFeedback';

    /** Placeholder the browser replaces with the reference of a ticket. */
    public const string REFERENCE_PLACEHOLDER = WidgetVisibility::REFERENCE_PLACEHOLDER;

    /** Every label of the widget, rendered by Twig and handed to the Stimulus controller. */
    private const array LABELS = [
        'action.retry',
        'detail.not_found',
        'detail.progress',
        'detail.reply',
        'detail.reply_placeholder',
        'detail.send',
        'detail.state_changed',
        'detail.you',
        'error.attachment_unavailable',
        'error.bad_request',
        'error.file_too_large',
        'error.invalid',
        'error.kept',
        'error.notice',
        'error.reference_unknown',
        'error.session',
        'error.unavailable',
        'error.upload_failed',
        'form.context',
        'form.files',
        'form.files.remove',
        'form.files.too_big',
        'form.files.too_many',
        'form.files.type',
        'form.optional',
        'form.required',
        'form.sending',
        'form.submit',
        'form.title',
        'mine.back',
        'mine.closed',
        'mine.empty',
        'mine.loading',
        'mine.none_open',
        'question.bug.doing',
        'question.bug.expected',
        'question.bug.happened',
        'question.improvement.blocker',
        'question.improvement.goal',
        'question.improvement.idea',
        'sent.again',
        'sent.attachment_failed',
        'sent.mine',
        'sent.text',
        'sent.title',
        'sent.title_unknown',
        'state.accepted',
        'state.in_prod',
        'state.in_progress',
        'state.later',
        'state.new',
        'state.not_a_bug',
        'state.refused',
        'state.resolved',
        'state.to_test',
        'state.validated',
        'tab.declare',
        'tab.mine',
        'type.bug',
        'type.improvement',
        'type.improvement.short',
        'type.legend',
        'widget.close',
        'widget.title',
    ];

    public bool $error = false;

    /** @var array{declare: string, list: string, ticket: string}|false|null */
    private array|false|null $urls = null;

    private ?string $csrfToken = null;

    public function __construct(
        private readonly WidgetVisibility $visibility,
        private readonly RequestStack $requestStack,
        private readonly LastSentryEventId $lastSentryEventId,
        private readonly ?TranslatorInterface $translator = null,
        private readonly ?CsrfTokenManagerInterface $csrfTokenManager = null,
    ) {
    }

    public function isVisible(): bool
    {
        if (!$this->visibility->isVisible()) {
            return false;
        }
        if (!$this->error) {
            return true;
        }

        // The error page must render even when the session store that holds the CSRF token has failed
        // (Twig cannot catch): read the token now, and render nothing rather than break the page.
        try {
            $this->getCsrfToken();
        } catch (\Throwable) {
            return false;
        }

        return true;
    }

    /**
     * @return array{declare: string, list: string, ticket: string}|false false when the host did not import the routes
     */
    public function getUrls(): array|false
    {
        return $this->urls ??= $this->visibility->urls();
    }

    public function getCsrfToken(): string
    {
        return $this->csrfToken ??= $this->csrfTokenManager?->getToken(WidgetController::CSRF_TOKEN_ID)->getValue() ?? '';
    }

    public function getRoute(): string
    {
        $route = $this->requestStack->getMainRequest()?->attributes->get('_route');

        return \is_string($route) ? $route : '';
    }

    public function getLocale(): string
    {
        return $this->requestStack->getCurrentRequest()?->getLocale() ?? 'en';
    }

    public function getSentryEventId(): ?string
    {
        return $this->error ? $this->lastSentryEventId->get() : null;
    }

    /**
     * @return array<string, string>
     */
    public function getLabels(): array
    {
        $labels = [];
        foreach (self::LABELS as $key) {
            $labels[$key] = $this->translator?->trans($key, [], self::DOMAIN) ?? $key;
        }

        return $labels;
    }
}
