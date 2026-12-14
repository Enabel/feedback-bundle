<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Feedback\Tests\Identity;

use Enabel\Feedback\Identity\DefaultRequesterResolver;
use Enabel\Feedback\Identity\RequesterResolverInterface;
use Enabel\Feedback\Tests\App\TestKernel;
use Enabel\Feedback\Tests\Fixtures\UserWithProfile;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class DefaultRequesterResolverTest extends TestCase
{
    public function testResolverFallsBackToUserIdentifier(): void
    {
        $request = Request::create('/');
        $request->setLocale('nl');
        $stack = new RequestStack();
        $stack->push($request);

        $identity = (new DefaultRequesterResolver($stack))->resolve(new InMemoryUser('jane.doe@enabel.be', null, ['ROLE_USER']));

        self::assertSame('jane.doe@enabel.be', $identity->email);
        self::assertSame('jane.doe@enabel.be', $identity->displayName);
        self::assertSame('nl', $identity->locale);
        self::assertSame(['ROLE_USER'], $identity->roles);
    }

    public function testUserMethodsWinWhenTheyExist(): void
    {
        $identity = (new DefaultRequesterResolver(new RequestStack()))->resolve(new UserWithProfile('a@enabel.be', 'A B', 'fr'));

        self::assertSame('a@enabel.be', $identity->email);
        self::assertSame('A B', $identity->displayName);
        self::assertSame('fr', $identity->locale);
        self::assertSame(['ROLE_USER', 'ROLE_ADMIN'], $identity->roles);
    }

    public function testLocaleFallsBackToTheDefaultOutsideARequest(): void
    {
        $identity = (new DefaultRequesterResolver(new RequestStack(), 'fr'))->resolve(new InMemoryUser('a@enabel.be', null));

        self::assertSame('fr', $identity->locale);
    }

    public function testNonEnabelEmailIsExternal(): void
    {
        $resolver = new DefaultRequesterResolver(new RequestStack());

        self::assertTrue($resolver->resolve(new InMemoryUser('visitor@example.org', null))->external);
        self::assertTrue($resolver->resolve(new InMemoryUser('x@enabel.be.evil.org', null))->external);
        self::assertFalse($resolver->resolve(new InMemoryUser('a@enabel.be', null))->external);
        self::assertFalse($resolver->resolve(new InMemoryUser('A@Enabel.BE', null))->external);
    }

    public function testDefaultResolverIsTheInterfaceAlias(): void
    {
        $kernel = new TestKernel();
        $kernel->boot();

        $resolver = $kernel->getContainer()->get('test.requester_resolver');

        self::assertInstanceOf(RequesterResolverInterface::class, $resolver);
        self::assertInstanceOf(DefaultRequesterResolver::class, $resolver);
    }
}
