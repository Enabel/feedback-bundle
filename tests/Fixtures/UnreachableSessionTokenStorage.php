<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Feedback\Tests\Fixtures;

use Symfony\Component\Security\Csrf\TokenStorage\TokenStorageInterface;

/**
 * The CSRF token storage of a host whose session store is down (Redis unreachable, say): every read fails.
 * The test kernel cannot break its mock session storage at read time without also breaking the response.
 */
final class UnreachableSessionTokenStorage implements TokenStorageInterface
{
    public function getToken(string $tokenId): string
    {
        throw new \RuntimeException('The session store is unreachable.');
    }

    public function setToken(string $tokenId, #[\SensitiveParameter] string $token): void
    {
        throw new \RuntimeException('The session store is unreachable.');
    }

    public function removeToken(string $tokenId): ?string
    {
        throw new \RuntimeException('The session store is unreachable.');
    }

    public function hasToken(string $tokenId): bool
    {
        throw new \RuntimeException('The session store is unreachable.');
    }
}
