<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Feedback\Identity;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\User\UserInterface;

final readonly class DefaultRequesterResolver implements RequesterResolverInterface
{
    private const string INTERNAL_DOMAIN = '@enabel.be';

    public function __construct(
        private RequestStack $requestStack,
        private string $defaultLocale = 'en',
    ) {
    }

    public function resolve(UserInterface $user): RequesterIdentity
    {
        $email = $this->read($user, 'getEmail') ?? $user->getUserIdentifier();

        return new RequesterIdentity(
            $email,
            $this->read($user, 'getDisplayName') ?? $email,
            $this->read($user, 'getLocale') ?? $this->requestStack->getCurrentRequest()?->getLocale() ?? $this->defaultLocale,
            !str_ends_with(strtolower($email), self::INTERNAL_DOMAIN),
            array_values($user->getRoles()),
        );
    }

    private function read(UserInterface $user, string $method): ?string
    {
        if (!method_exists($user, $method)) {
            return null;
        }

        $value = $user->{$method}();

        return \is_string($value) && '' !== $value ? $value : null;
    }
}
