<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Feedback\Tests\Context;

use Enabel\Feedback\Context\ContextCollector;
use Enabel\Feedback\Context\LastSentryEventId;
use PHPUnit\Framework\TestCase;
use Sentry\ClientBuilder;
use Sentry\SentrySdk;
use Sentry\State\Hub;
use Symfony\Component\HttpFoundation\Request;

final class ContextCollectorTest extends TestCase
{
    protected function setUp(): void
    {
        SentrySdk::setCurrentHub(new Hub(ClientBuilder::create([])->getClient()));
    }

    public function testCollectMergesBrowserAndServerContext(): void
    {
        $request = Request::create('/feedback', 'POST', server: ['HTTP_USER_AGENT' => 'Firefox/200', 'HTTP_REFERER' => 'https://app.test/from-referer']);

        $context = (new ContextCollector('production', '1.4.2'))->collect($request, [
            'url' => 'https://app.test/trips/12',
            'route' => 'trip_show',
            'viewport' => '1366x768',
            'ignored' => 'x',
        ]);

        self::assertSame([
            'url' => 'https://app.test/trips/12',
            'route' => 'trip_show',
            'environment' => 'production',
            'release' => '1.4.2',
            'userAgent' => 'Firefox/200',
            'viewport' => '1366x768',
            'sentryEventId' => null,
            'impersonating' => null,
        ], $context);
    }

    public function testUrlFallsBackToTheReferer(): void
    {
        $request = Request::create('/feedback', 'POST', server: ['HTTP_REFERER' => 'https://app.test/from-referer']);

        $context = (new ContextCollector('dev'))->collect($request, ['route' => 7]);

        self::assertSame('https://app.test/from-referer', $context['url']);
        self::assertNull($context['route']);
        self::assertNull($context['release']);
        self::assertNull($context['viewport']);
    }

    public function testEmptyReleaseIsNull(): void
    {
        self::assertNull((new ContextCollector('dev', ''))->collect(Request::create('/'), [])['release']);
    }

    public function testLastSentryEventOfTheProcessIsNotAttached(): void
    {
        // The error page reads the id of its own event (Widget component, same request)...
        $lastEventId = new LastSentryEventId();
        self::assertNull($lastEventId->get());

        $eventId = SentrySdk::getCurrentHub()->captureMessage('something broke');

        self::assertNotNull($eventId);
        self::assertSame((string) $eventId, $lastEventId->get());
        // ...but a declaration never picks up the hub's last event: in a long-running worker it may
        // be another request's, another user's.
        self::assertNull((new ContextCollector('dev'))->collect(Request::create('/'), [])['sentryEventId']);
    }

    public function testSentryEventIdSentByTheErrorPageWins(): void
    {
        // The declaration is a later request than the failing one: the id comes from the error page.
        $eventId = 'fc6d8c0c43fc4630ad850ee518f1b9d0';
        $collector = new ContextCollector('prod');

        self::assertSame($eventId, $collector->collect(Request::create('/'), ['sentryEventId' => $eventId])['sentryEventId']);
        self::assertNull($collector->collect(Request::create('/'), ['sentryEventId' => '<script>'])['sentryEventId']);
        self::assertNull($collector->collect(Request::create('/'), ['sentryEventId' => $eventId."\n"])['sentryEventId']);
    }
}
