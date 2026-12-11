<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Feedback\Tests;

use Enabel\Feedback\Dsn;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DsnTest extends TestCase
{
    public function testDsnIsParsedIntoBaseUrlTokenAndKey(): void
    {
        $dsn = Dsn::parse('https://t0k3n@feedback.enabel.be/impala');

        self::assertNotNull($dsn);
        self::assertSame('https://feedback.enabel.be', $dsn->baseUrl);
        self::assertSame('t0k3n', $dsn->token);
        self::assertSame('impala', $dsn->applicationKey);
    }

    public function testPortIsKeptInBaseUrl(): void
    {
        self::assertSame('http://localhost:8080', Dsn::parse('http://t@localhost:8080/owl')?->baseUrl);
    }

    public function testEmptyDsnDisables(): void
    {
        self::assertNull(Dsn::parse(''));
        self::assertNull(Dsn::parse('  '));
    }

    #[DataProvider('malformed')]
    public function testMalformedDsnIsRejected(string $dsn): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid Feedback DSN');

        Dsn::parse($dsn);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformed(): iterable
    {
        yield 'not a url' => ['nonsense'];
        yield 'no token' => ['https://feedback.enabel.be/impala'];
        yield 'no application key' => ['https://t0k3n@feedback.enabel.be'];
        yield 'nested key' => ['https://t0k3n@feedback.enabel.be/a/b'];
        yield 'password' => ['https://t0k3n:secret@feedback.enabel.be/impala'];
        yield 'bad scheme' => ['ftp://t0k3n@feedback.enabel.be/impala'];
    }
}
