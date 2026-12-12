<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Feedback\Identity;

use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * The person at the keyboard, the one place every path of the widget asks who the requester is. Under
 * switch_user an administrator impersonates someone to reproduce their problem: the requests are the
 * administrator's (list, detail, declaration, replies, attachments), and the declaration's context names
 * the impersonated user.
 */
final readonly class RequesterUser
{
    public function __construct(
        private ?TokenStorageInterface $tokenStorage = null,
    ) {
    }

    /**
     * Whether the host has the security services at all; without them the widget is off.
     */
    public function isAvailable(): bool
    {
        return null !== $this->tokenStorage;
    }

    /**
     * The logged-in user, or the original one while impersonating; null for an anonymous visitor.
     */
    public function get(): ?UserInterface
    {
        $token = $this->tokenStorage?->getToken();
        if ($token instanceof SwitchUserToken) {
            $token = $token->getOriginalToken();
        }

        $user = $token?->getUser();

        return $user instanceof UserInterface ? $user : null;
    }

    /**
     * The identifier of the impersonated user, null when nobody is impersonated.
     */
    public function impersonated(): ?string
    {
        $token = $this->tokenStorage?->getToken();

        return $token instanceof SwitchUserToken ? $token->getUserIdentifier() : null;
    }
}
