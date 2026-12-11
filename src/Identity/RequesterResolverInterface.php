<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Feedback\Identity;

use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Maps the host application's user to the requester sent to Feedback. An application with another
 * user model aliases its own implementation to this interface.
 */
interface RequesterResolverInterface
{
    public function resolve(UserInterface $user): RequesterIdentity;
}
