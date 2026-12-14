<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Feedback\Identity;

final readonly class RequesterIdentity
{
    /**
     * @param list<string> $roles
     */
    public function __construct(
        public string $email,
        public string $displayName,
        public string $locale,
        public bool $external,
        public array $roles,
    ) {
    }
}
