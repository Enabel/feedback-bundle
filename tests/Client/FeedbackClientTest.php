<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Feedback\Tests\Client;

use Enabel\Feedback\Client\FeedbackClient;
use Enabel\Feedback\Client\FeedbackUnavailable;
use Enabel\Feedback\Client\TicketNotFound;
use Enabel\Feedback\Client\ValidationFailed;
use Enabel\Feedback\Identity\RequesterIdentity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class FeedbackClientTest extends TestCase
{
    private const string DSN = 'https://t0k3n@feedback.enabel.be/impala';

    private const array TICKET = [
        'reference' => 'IMPALA-1',
        'type' => 'bug',
        'title' => 'Broken',
        'state' => 'new',
        'createdAt' => '2026-12-11T10:00:00+00:00',
        'updatedAt' => '2026-12-11T10:00:00+00:00',
    ];

    /** @var list<array{method: string, url: string, options: array<mixed>}> */
    private array $requests = [];

    /** @var list<string> request bodies, streamed ones included */
    private array $bodies = [];

    public function testDeclareSendsBearerTokenAndPayload(): void
    {
        $client = $this->client(new MockResponse(json_encode(self::TICKET, \JSON_THROW_ON_ERROR), ['http_code' => 201]));

        $summary = $client->declare(
            new RequesterIdentity('a@b.org', 'A B', 'fr', true, ['ROLE_USER']),
            'bug',
            'Broken',
            ['doing' => 'Saving', 'happened' => 'Error', 'expected' => null],
            ['url' => 'https://app.test/x', 'route' => 'x', 'environment' => 'production', 'release' => null, 'userAgent' => 'UA', 'viewport' => '1366x768', 'sentryEventId' => null],
        );

        self::assertSame('IMPALA-1', $summary->reference);
        self::assertSame('new', $summary->state);
        self::assertSame('2026-12-11', $summary->createdAt->format('Y-m-d'));

        self::assertCount(1, $this->requests);
        self::assertSame('POST', $this->requests[0]['method']);
        self::assertSame('https://feedback.enabel.be/api/v1/tickets', $this->requests[0]['url']);
        self::assertContains('Authorization: Bearer t0k3n', $this->headers());
        self::assertSame([
            'requester' => ['email' => 'a@b.org', 'displayName' => 'A B', 'locale' => 'fr', 'external' => true, 'roles' => ['ROLE_USER']],
            'type' => 'bug',
            'title' => 'Broken',
            'answers' => ['doing' => 'Saving', 'happened' => 'Error', 'expected' => null],
            'context' => ['url' => 'https://app.test/x', 'route' => 'x', 'environment' => 'production', 'release' => null, 'userAgent' => 'UA', 'viewport' => '1366x768', 'sentryEventId' => null],
        ], json_decode($this->bodies[0], true, flags: \JSON_THROW_ON_ERROR));
    }

    public function testRequestsUseTheFiveSecondTimeout(): void
    {
        $this->client(new MockResponse('[]'))->list('a@b.org');

        self::assertEquals(5.0, $this->requests[0]['options']['timeout']);
    }

    public function testRequestsAreCappedInTotalDurationAndFollowNoRedirect(): void
    {
        $this->client(new MockResponse('[]'))->list('a@b.org');

        // A Feedback that trickles bytes would otherwise hold a PHP worker of the host for ever.
        self::assertEquals(15.0, $this->requests[0]['options']['max_duration']);
        self::assertSame(0, $this->requests[0]['options']['max_redirects']);
    }

    public function testAttachmentsGetALongerTotalDuration(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'feedback');
        file_put_contents($path, 'PNGDATA');

        try {
            $this->client(new MockResponse('{}', ['http_code' => 201]))->attach('IMPALA-1', 'a@b.org', new UploadedFile($path, 'screen.png', 'image/png', null, true));
        } finally {
            unlink($path);
        }

        self::assertEquals(30.0, $this->requests[0]['options']['max_duration']);
        self::assertSame(0, $this->requests[0]['options']['max_redirects']);
    }

    public function testRedirectIsNotFollowedAndIsFeedbackUnavailable(): void
    {
        $client = $this->client(new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'https://elsewhere.test/']]));

        $this->expectException(FeedbackUnavailable::class);

        $client->list('a@b.org');
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function rejectedCredentials(): iterable
    {
        yield '401' => [401];
        yield '403' => [403];
    }

    #[DataProvider('rejectedCredentials')]
    public function testRejectedTokenIsLoggedOnceWithoutTheSecret(int $status): void
    {
        $logger = new BufferingLogger();
        $client = new FeedbackClient(new MockHttpClient([
            new MockResponse('{}', ['http_code' => $status]),
            new MockResponse('{}', ['http_code' => $status]),
        ]), self::DSN, $logger);

        foreach ([1, 2] as $attempt) {
            try {
                $client->list('a@b.org');
                self::fail('FeedbackUnavailable expected');
            } catch (FeedbackUnavailable) {
            }
        }

        $logs = $logger->cleanLogs();
        self::assertCount(1, $logs, 'one warning, not one per request');
        self::assertIsArray($logs[0]);
        [$level, $message] = $logs[0];
        self::assertSame('warning', $level);
        self::assertIsString($message);
        self::assertStringContainsString((string) $status, $message);
        self::assertStringContainsString('FEEDBACK_DSN', $message);
        self::assertStringNotContainsString('t0k3n', $message);
        self::assertStringNotContainsString('Bearer', $message);
        self::assertStringNotContainsString('feedback.enabel.be', $message);
    }

    public function testOtherFailuresAreNotLoggedAsCredentialProblems(): void
    {
        $logger = new BufferingLogger();
        $client = new FeedbackClient(new MockHttpClient(new MockResponse('boom', ['http_code' => 503])), self::DSN, $logger);

        try {
            $client->list('a@b.org');
        } catch (FeedbackUnavailable) {
        }

        self::assertSame([], $logger->cleanLogs());
    }

    public function testTimeoutRaisesFeedbackUnavailable(): void
    {
        $client = $this->client(new MockResponse('', ['error' => 'Idle timeout reached for "https://feedback.enabel.be/api/v1/tickets".']));

        $this->expectException(FeedbackUnavailable::class);

        $client->list('a@b.org');
    }

    public function testTransportFailureRaisesFeedbackUnavailable(): void
    {
        $client = new FeedbackClient(new MockHttpClient(static fn () => throw new \Symfony\Component\HttpClient\Exception\TransportException('Could not resolve host')), self::DSN);

        $this->expectException(FeedbackUnavailable::class);

        $client->list('a@b.org');
    }

    public function testServerErrorRaisesFeedbackUnavailable(): void
    {
        $client = $this->client(new MockResponse('boom', ['http_code' => 503]));

        $this->expectException(FeedbackUnavailable::class);
        $this->expectExceptionMessage('503');

        $client->list('a@b.org');
    }

    public function testMalformedDsnDisablesTheClientAndLogsWithoutTheDsn(): void
    {
        $logger = new BufferingLogger();
        $client = new FeedbackClient(new MockHttpClient(static fn () => self::fail('No request expected')), 'https://s3cr3t@feedback.enabel.be/a/b', $logger);

        self::assertFalse($client->isEnabled());
        $logs = $logger->cleanLogs();
        self::assertCount(1, $logs);
        self::assertIsArray($logs[0]);
        [$level, $message] = $logs[0];
        self::assertSame('error', $level);
        self::assertIsString($message);
        self::assertStringContainsString('Invalid Feedback DSN', $message);
        self::assertStringNotContainsString('s3cr3t', $message);
        $this->expectException(FeedbackUnavailable::class);

        $client->list('a@b.org');
    }

    public function testNotFoundOnDeclareIsFeedbackUnavailable(): void
    {
        $client = $this->client(new MockResponse('{}', ['http_code' => 404]));

        $this->expectException(FeedbackUnavailable::class);

        $client->declare(new RequesterIdentity('a@b.org', 'A B', 'fr', false, []), 'bug', 'T', [], []);
    }

    public function testNotFoundOnListIsFeedbackUnavailable(): void
    {
        $client = $this->client(new MockResponse('{}', ['http_code' => 404]));

        $this->expectException(FeedbackUnavailable::class);

        $client->list('a@b.org');
    }

    public function testRejectedTokenRaisesFeedbackUnavailable(): void
    {
        $client = $this->client(new MockResponse('{}', ['http_code' => 401]));

        $this->expectException(FeedbackUnavailable::class);

        $client->list('a@b.org');
    }

    public function testDisabledClientRaisesFeedbackUnavailable(): void
    {
        $client = new FeedbackClient(new MockHttpClient(static fn () => self::fail('No request expected')), '');

        self::assertFalse($client->isEnabled());
        $this->expectException(FeedbackUnavailable::class);

        $client->list('a@b.org');
    }

    public function testValidationErrorsAreExposedPerField(): void
    {
        $client = $this->client(new MockResponse(
            json_encode(['errors' => ['answers.happened' => 'This value should not be blank.', 'title' => 'Too long.']], \JSON_THROW_ON_ERROR),
            ['http_code' => 422],
        ));

        try {
            $client->declare(new RequesterIdentity('a@b.org', 'A B', 'fr', false, []), 'bug', '', [], []);
            self::fail('ValidationFailed expected');
        } catch (ValidationFailed $e) {
            self::assertSame(['answers.happened' => 'This value should not be blank.', 'title' => 'Too long.'], $e->errors);
        }
    }

    public function testListSendsRequesterHeader(): void
    {
        $client = $this->client(new MockResponse(json_encode([self::TICKET, ['reference' => 'IMPALA-2'] + self::TICKET], \JSON_THROW_ON_ERROR)));

        $tickets = $client->list('a@b.org');

        self::assertSame('GET', $this->requests[0]['method']);
        self::assertSame('https://feedback.enabel.be/api/v1/tickets', $this->requests[0]['url']);
        self::assertContains('X-Feedback-Requester: a@b.org', $this->headers());
        self::assertContains('Authorization: Bearer t0k3n', $this->headers());
        self::assertSame(['IMPALA-1', 'IMPALA-2'], array_map(static fn ($t) => $t->reference, $tickets));
    }

    public function testShowReturnsAnswersAndTimeline(): void
    {
        $timeline = [
            ['kind' => 'comment', 'author' => 'Jane Doe', 'mine' => false, 'body' => 'Looking.', 'at' => '2026-12-11T11:00:00+00:00'],
            ['kind' => 'state', 'state' => 'accepted', 'reason' => null, 'at' => '2026-12-11T11:05:00+00:00'],
        ];
        $client = $this->client(new MockResponse(json_encode(self::TICKET + ['answers' => ['doing' => 'Saving'], 'timeline' => $timeline], \JSON_THROW_ON_ERROR)));

        $detail = $client->show('IMPALA-1', 'a@b.org');

        self::assertSame('https://feedback.enabel.be/api/v1/tickets/IMPALA-1', $this->requests[0]['url']);
        self::assertContains('X-Feedback-Requester: a@b.org', $this->headers());
        self::assertSame('IMPALA-1', $detail->summary->reference);
        self::assertSame(['doing' => 'Saving'], $detail->answers);
        self::assertSame($timeline, $detail->timeline);
    }

    /**
     * The state is relayed as Feedback sends it, whether this version knows it or not, with the explanation
     * written for the requester.
     */
    public function testShowRelaysAClosingStateAndItsReason(): void
    {
        $timeline = [
            ['kind' => 'state', 'state' => 'resolved', 'reason' => 'The export is under Reports > Budget.', 'at' => '2026-12-12T09:00:00+00:00'],
            ['kind' => 'state', 'state' => 'some_future_state', 'reason' => null, 'at' => '2026-12-13T09:00:00+00:00'],
        ];
        $client = $this->client(new MockResponse(json_encode(['state' => 'resolved'] + self::TICKET + ['timeline' => $timeline], \JSON_THROW_ON_ERROR)));

        $detail = $client->show('IMPALA-1', 'a@b.org');

        self::assertSame('resolved', $detail->summary->state);
        self::assertSame($timeline, $detail->timeline);
    }

    public function testUnknownTicketRaisesTicketNotFound(): void
    {
        $client = $this->client(new MockResponse('{}', ['http_code' => 404]));

        $this->expectException(TicketNotFound::class);

        $client->show('IMPALA-99', 'a@b.org');
    }

    public function testCommentPostsTheBody(): void
    {
        $this->client(new MockResponse('{}', ['http_code' => 201]))->comment('IMPALA-1', 'a@b.org', 'Thanks');

        self::assertSame('POST', $this->requests[0]['method']);
        self::assertSame('https://feedback.enabel.be/api/v1/tickets/IMPALA-1/comments', $this->requests[0]['url']);
        self::assertContains('X-Feedback-Requester: a@b.org', $this->headers());
        self::assertSame(['body' => 'Thanks'], json_decode($this->bodies[0], true, flags: \JSON_THROW_ON_ERROR));
    }

    public function testAttachSendsTheFileAsMultipart(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'feedback');
        file_put_contents($path, 'PNGDATA');

        try {
            $file = new UploadedFile($path, 'screen.png', 'image/png', null, true);
            $this->client(new MockResponse('{"filename": "screen.png", "size": 7}', ['http_code' => 201]))->attach('IMPALA-1', 'a@b.org', $file);
        } finally {
            unlink($path);
        }

        self::assertSame('https://feedback.enabel.be/api/v1/tickets/IMPALA-1/attachments', $this->requests[0]['url']);
        self::assertContains('X-Feedback-Requester: a@b.org', $this->headers());
        self::assertMatchesRegularExpression('#^Content-Type: multipart/form-data; boundary=#', $this->contentType());
        $body = $this->bodies[0];
        self::assertStringContainsString('name="file"; filename="screen.png"', $body);
        self::assertStringContainsString('PNGDATA', $body);
    }

    private function readBody(mixed $body): string
    {
        if (!$body instanceof \Closure) {
            return \is_string($body) ? $body : '';
        }

        $contents = '';
        while ('' !== ($chunk = $body(65536))) {
            $contents .= \is_string($chunk) ? $chunk : '';
        }

        return $contents;
    }

    /**
     * @return list<string>
     */
    private function headers(): array
    {
        $headers = $this->requests[0]['options']['headers'];
        self::assertIsArray($headers);

        return array_values(array_filter($headers, \is_string(...)));
    }

    private function contentType(): string
    {
        foreach ($this->headers() as $header) {
            if (str_starts_with(strtolower($header), 'content-type:')) {
                return $header;
            }
        }

        self::fail('No Content-Type header');
    }

    private function client(MockResponse $response): FeedbackClient
    {
        return new FeedbackClient(new MockHttpClient(function (string $method, string $url, array $options) use ($response): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];
            $this->bodies[] = $this->readBody($options['body'] ?? '');

            return $response;
        }), self::DSN);
    }
}
