<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Feedback\Tests;

use Enabel\Feedback\Client\FeedbackClient;
use Enabel\Feedback\Tests\App\TestKernel;
use PHPUnit\Framework\TestCase;

final class ConfigurationTest extends TestCase
{
    public function testBundleBootsDisabledWithoutDsn(): void
    {
        // Neither a configuration nor a FEEDBACK_DSN variable.
        $kernel = new TestKernel();
        $kernel->boot();

        $client = $kernel->getContainer()->get('test.feedback_client');

        self::assertInstanceOf(FeedbackClient::class, $client);
        self::assertFalse($client->isEnabled());
    }

    public function testEmptyDsnBootsDisabled(): void
    {
        $kernel = new TestKernel(['dsn' => '']);
        $kernel->boot();

        $client = $kernel->getContainer()->get('test.feedback_client');

        self::assertInstanceOf(FeedbackClient::class, $client);
        self::assertFalse($client->isEnabled());
    }

    public function testLiteralDsnEnablesTheClient(): void
    {
        $kernel = new TestKernel(['dsn' => 'https://t0k3n@feedback.enabel.be/impala']);
        $kernel->boot();

        $client = $kernel->getContainer()->get('test.feedback_client');

        self::assertInstanceOf(FeedbackClient::class, $client);
        self::assertTrue($client->isEnabled());
    }

    public function testDsnSetFromTheEnvironmentByTheHostBoots(): void
    {
        // What the README shows: the host writes the default explicitly in its own configuration.
        foreach (['' => false, 'nonsense' => false, 'https://t0k3n@feedback.enabel.be/impala' => true] as $value => $enabled) {
            putenv('FEEDBACK_DSN='.$value);
            try {
                $kernel = new TestKernel(['dsn' => '%env(FEEDBACK_DSN)%']);
                $kernel->boot();

                $client = $kernel->getContainer()->get('test.feedback_client');
            } finally {
                putenv('FEEDBACK_DSN');
            }

            self::assertInstanceOf(FeedbackClient::class, $client);
            self::assertSame($enabled, $client->isEnabled(), $value);
        }
    }

    public function testMalformedDsnFailsContainerBuild(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid Feedback DSN');

        (new TestKernel(['dsn' => 'nonsense']))->boot();
    }

    public function testMalformedEnvDsnBootsDisabled(): void
    {
        putenv('FEEDBACK_DSN=nonsense');
        try {
            $kernel = new TestKernel();
            $kernel->boot();

            $client = $kernel->getContainer()->get('test.feedback_client');
        } finally {
            putenv('FEEDBACK_DSN');
        }

        self::assertInstanceOf(FeedbackClient::class, $client);
        self::assertFalse($client->isEnabled());
    }
}
