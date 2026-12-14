<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Feedback\Tests\Fixtures;

use Symfony\Component\Security\Core\User\UserInterface;

/**
 * A host application's user that has an e-mail, a display name and a locale of its own.
 */
final class UserWithProfile implements UserInterface
{
    public function __construct(
        private readonly string $email,
        private readonly string $displayName,
        private readonly string $locale,
    ) {
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getDisplayName(): string
    {
        return $this->displayName;
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    public function getRoles(): array
    {
        return ['ROLE_USER', 'ROLE_ADMIN'];
    }

    public function getUserIdentifier(): string
    {
        return 'login-'.$this->email;
    }
}
