<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Feedback\Twig\Component;

use Enabel\Feedback\Client\FeedbackClient;
use Enabel\Feedback\Context\LastSentryEventId;
use Enabel\Feedback\Controller\WidgetController;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * <twig:Enabel:Feedback:Widget /> in the layout, <twig:Enabel:Feedback:Widget :error="true" /> in the
 * error template. Renders nothing when the bundle is disabled, when the host lacks the security services
 * or the routes, and for an anonymous visitor: the widget never breaks the host page.
 */
final class Widget
{
    public const string DOMAIN = 'EnabelFeedback';

    /** Placeholder the browser replaces with the reference of a ticket. */
    public const string REFERENCE_PLACEHOLDER = '__reference__';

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
        'error.invalid',
        'error.notice',
        'error.reference_unknown',
        'error.session',
        'error.unavailable',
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
        'mine.empty',
        'mine.loading',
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

    public function __construct(
        private readonly FeedbackClient $client,
        private readonly RequestStack $requestStack,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly LastSentryEventId $lastSentryEventId,
        private readonly ?TranslatorInterface $translator = null,
        private readonly ?TokenStorageInterface $tokenStorage = null,
        private readonly ?CsrfTokenManagerInterface $csrfTokenManager = null,
    ) {
    }

    public function isVisible(): bool
    {
        return $this->client->isEnabled()
            && null !== $this->csrfTokenManager
            && $this->tokenStorage?->getToken()?->getUser() instanceof UserInterface
            && \is_array($this->getUrls());
    }

    /**
     * @return array{declare: string, list: string, ticket: string}|false false when the host did not import the routes
     */
    public function getUrls(): array|false
    {
        if (null !== $this->urls) {
            return $this->urls;
        }

        try {
            return $this->urls = [
                'declare' => $this->urlGenerator->generate('enabel_feedback_declare'),
                'list' => $this->urlGenerator->generate('enabel_feedback_list'),
                'ticket' => $this->urlGenerator->generate('enabel_feedback_show', ['reference' => self::REFERENCE_PLACEHOLDER]),
            ];
        } catch (RoutingException) {
            return $this->urls = false;
        }
    }

    public function getCsrfToken(): string
    {
        return $this->csrfTokenManager?->getToken(WidgetController::CSRF_TOKEN_ID)->getValue() ?? '';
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
