<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Feedback\Twig;

use Enabel\Feedback\Client\FeedbackClient;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Whether the widget is shown on the current request: the bundle is enabled, the host has the security services
 * and imported the routes, and someone is logged in. Shared by the widget and its standalone assets, so that
 * neither renders without the other.
 */
final readonly class WidgetVisibility
{
    /** Placeholder the browser replaces with the reference of a ticket. */
    public const string REFERENCE_PLACEHOLDER = '__reference__';

    public function __construct(
        private FeedbackClient $client,
        private UrlGeneratorInterface $urlGenerator,
        private ?TokenStorageInterface $tokenStorage = null,
        private ?CsrfTokenManagerInterface $csrfTokenManager = null,
    ) {
    }

    public function isVisible(): bool
    {
        return $this->client->isEnabled()
            && null !== $this->csrfTokenManager
            && $this->tokenStorage?->getToken()?->getUser() instanceof UserInterface
            && false !== $this->urls();
    }

    /**
     * @return array{declare: string, list: string, ticket: string}|false false when the host did not import the routes
     */
    public function urls(): array|false
    {
        try {
            return [
                'declare' => $this->urlGenerator->generate('enabel_feedback_declare'),
                'list' => $this->urlGenerator->generate('enabel_feedback_list'),
                'ticket' => $this->urlGenerator->generate('enabel_feedback_show', ['reference' => self::REFERENCE_PLACEHOLDER]),
            ];
        } catch (RoutingException) {
            return false;
        }
    }
}
