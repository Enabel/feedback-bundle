<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Feedback\Tests\Controller;

use Enabel\Feedback\Tests\App\TestKernel;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class WidgetControllerTest extends WebTestCase
{
    private const string DSN = 'https://t0k3n@feedback.enabel.be/impala';
    private const string CSRF = 'a-valid-csrf-token';

    private const array TICKET = [
        'reference' => 'IMPALA-1',
        'type' => 'bug',
        'title' => 'Broken',
        'state' => 'new',
        'createdAt' => '2026-12-11T10:00:00+00:00',
        'updatedAt' => '2026-12-11T10:00:00+00:00',
    ];

    /** @var array<string, mixed> */
    private static array $config = ['dsn' => self::DSN];

    /** @var list<array{method: string, url: string, headers: string, body: string}> */
    private array $upstream = [];

    /**
     * @param array<string, mixed> $options
     */
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new TestKernel(self::$config);
    }

    protected function tearDown(): void
    {
        TestKernel::$httpClient = null;
        self::$config = ['dsn' => self::DSN];
        parent::tearDown();
    }

    public function testAnonymousGets401(): void
    {
        $client = $this->browser(new MockResponse('[]'));

        $client->request('GET', '/_feedback/tickets', server: ['HTTP_X-CSRF-Token' => self::CSRF]);

        self::assertResponseStatusCodeSame(401);
        self::assertSame([], $this->upstream);
    }

    public function testMissingCsrfTokenGets403(): void
    {
        $client = $this->browser(new MockResponse('[]'));
        $this->logIn($client);

        $client->request('GET', '/_feedback/tickets');
        self::assertResponseStatusCodeSame(403);

        $client->request('GET', '/_feedback/tickets', server: ['HTTP_X-CSRF-Token' => 'forged']);
        self::assertResponseStatusCodeSame(403);

        $client->request('POST', '/_feedback/tickets', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');
        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->upstream);
    }

    public function testDeclareRelaysWithServerSideContext(): void
    {
        $client = $this->browser(new MockResponse(json_encode(self::TICKET, \JSON_THROW_ON_ERROR), ['http_code' => 201]));
        $this->logIn($client);

        $this->json($client, 'POST', '/_feedback/tickets', [
            'type' => 'bug',
            'title' => 'Broken',
            'answers' => ['doing' => 'Saving', 'happened' => 'Error', 'expected' => null],
            'url' => 'https://app.test/x',
            'route' => 'x',
            'userAgent' => 'spoofed-by-browser-body',
            'viewport' => '1366x768',
            'sentryEventId' => null,
            'environment' => 'spoofed',
        ]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame('IMPALA-1', $this->decoded($client, 'reference'));
        self::assertSame(['reference', 'type', 'title', 'state', 'createdAt', 'updatedAt'], array_keys(self::assertIsArrayAndReturn($this->decoded($client))));

        self::assertSame('https://feedback.enabel.be/api/v1/tickets', $this->upstream[0]['url']);
        self::assertSame(['doing' => 'Saving', 'happened' => 'Error', 'expected' => null], $this->sent(0, 'answers'));
        self::assertSame('https://app.test/x', $this->sent(0, 'context', 'url'));
        self::assertSame('x', $this->sent(0, 'context', 'route'));
        self::assertSame('1366x768', $this->sent(0, 'context', 'viewport'));
        self::assertSame('test', $this->sent(0, 'context', 'environment'));
        self::assertNotSame('spoofed-by-browser-body', $this->sent(0, 'context', 'userAgent'));
        self::assertSame(['ROLE_USER'], $this->sent(0, 'requester', 'roles'));
    }

    public function testIdentityComesFromServerNotFromBody(): void
    {
        $client = $this->browser(new MockResponse(json_encode(self::TICKET, \JSON_THROW_ON_ERROR), ['http_code' => 201]));
        $this->logIn($client);

        $this->json($client, 'POST', '/_feedback/tickets', [
            'type' => 'bug',
            'title' => 'Broken',
            'answers' => [],
            'requester' => ['email' => 'evil@x.org', 'displayName' => 'Evil', 'roles' => ['ROLE_ADMIN'], 'external' => false],
            'email' => 'evil@x.org',
            'roles' => ['ROLE_ADMIN'],
        ]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame('jane@enabel.be', $this->sent(0, 'requester', 'email'));
        self::assertSame(['ROLE_USER'], $this->sent(0, 'requester', 'roles'));
        self::assertFalse($this->sent(0, 'requester', 'external'));
        self::assertStringNotContainsString('evil@x.org', $this->upstream[0]['body']);
    }

    public function testUnderImpersonationTheRequesterIsTheOriginalUser(): void
    {
        $client = $this->browser(
            new MockResponse(json_encode(self::TICKET, \JSON_THROW_ON_ERROR), ['http_code' => 201]),
            new MockResponse(json_encode([self::TICKET], \JSON_THROW_ON_ERROR)),
            new MockResponse('{}', ['http_code' => 201]),
        );
        $this->logIn($client, impersonating: true);

        $this->json($client, 'POST', '/_feedback/tickets', ['type' => 'bug', 'title' => 'Broken', 'answers' => []]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('admin@enabel.be', $this->sent(0, 'requester', 'email'));
        self::assertSame(['ROLE_ADMIN', 'ROLE_ALLOWED_TO_SWITCH'], $this->sent(0, 'requester', 'roles'));
        self::assertSame('jane@enabel.be', $this->sent(0, 'context', 'impersonating'));

        $this->json($client, 'GET', '/_feedback/tickets');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('x-feedback-requester: admin@enabel.be', strtolower($this->upstream[1]['headers']));

        $this->json($client, 'POST', '/_feedback/tickets/IMPALA-1/comments', ['body' => 'Reproduced']);
        self::assertResponseStatusCodeSame(201);
        self::assertStringContainsString('x-feedback-requester: admin@enabel.be', strtolower($this->upstream[2]['headers']));

        foreach ($this->upstream as $request) {
            self::assertStringNotContainsString('x-feedback-requester: jane@enabel.be', strtolower($request['headers']));
        }
    }

    public function testWithoutImpersonationTheContextSaysSo(): void
    {
        $client = $this->browser(new MockResponse(json_encode(self::TICKET, \JSON_THROW_ON_ERROR), ['http_code' => 201]));
        $this->logIn($client);

        $this->json($client, 'POST', '/_feedback/tickets', ['type' => 'bug', 'title' => 'Broken', 'answers' => [], 'impersonating' => 'evil@x.org']);

        self::assertResponseStatusCodeSame(201);
        self::assertNull($this->sent(0, 'context', 'impersonating'));
    }

    public function testListAndShowRelayTheStateAsFeedbackSendsIt(): void
    {
        $reason = ['kind' => 'state', 'state' => 'resolved', 'reason' => 'The export is under Reports > Budget.', 'at' => '2026-12-12T09:00:00+00:00'];
        $client = $this->browser(
            new MockResponse(json_encode([['state' => 'resolved'] + self::TICKET, ['reference' => 'IMPALA-2', 'state' => 'some_future_state'] + self::TICKET], \JSON_THROW_ON_ERROR)),
            new MockResponse(json_encode(['state' => 'resolved'] + self::TICKET + ['answers' => [], 'timeline' => [$reason]], \JSON_THROW_ON_ERROR)),
        );
        $this->logIn($client);

        $this->json($client, 'GET', '/_feedback/tickets');
        self::assertResponseIsSuccessful();
        self::assertSame('resolved', $this->decoded($client, 0, 'state'));
        self::assertSame('some_future_state', $this->decoded($client, 1, 'state'));

        $this->json($client, 'GET', '/_feedback/tickets/IMPALA-1');
        self::assertResponseIsSuccessful();
        self::assertSame('resolved', $this->decoded($client, 'state'));
        self::assertSame($reason, $this->decoded($client, 'timeline', 0));
    }

    public function testListAndShowAddTheRequesterHeader(): void
    {
        $client = $this->browser(
            new MockResponse(json_encode([self::TICKET], \JSON_THROW_ON_ERROR)),
            new MockResponse(json_encode(self::TICKET + ['answers' => ['doing' => 'x'], 'timeline' => [['kind' => 'comment', 'body' => 'hi']]], \JSON_THROW_ON_ERROR)),
        );
        $this->logIn($client);

        $this->json($client, 'GET', '/_feedback/tickets');
        self::assertResponseIsSuccessful();
        self::assertSame('IMPALA-1', $this->decoded($client, 0, 'reference'));

        $this->json($client, 'GET', '/_feedback/tickets/IMPALA-1');
        self::assertResponseIsSuccessful();
        self::assertSame('IMPALA-1', $this->decoded($client, 'reference'));
        self::assertSame(['doing' => 'x'], $this->decoded($client, 'answers'));
        self::assertSame('comment', $this->decoded($client, 'timeline', 0, 'kind'));

        foreach ($this->upstream as $request) {
            self::assertStringContainsString('x-feedback-requester: jane@enabel.be', strtolower($request['headers']));
        }
        self::assertSame('https://feedback.enabel.be/api/v1/tickets/IMPALA-1', $this->upstream[1]['url']);
    }

    public function testCommentIsRelayed(): void
    {
        $client = $this->browser(new MockResponse('{}', ['http_code' => 201]));
        $this->logIn($client);

        $this->json($client, 'POST', '/_feedback/tickets/IMPALA-1/comments', ['body' => 'Any news?', 'requester' => ['email' => 'evil@x.org']]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(['status' => 'created'], $this->decoded($client));
        self::assertSame('Any news?', $this->sent(0, 'body'));
        self::assertNull($this->sent(0, 'requester'));
        self::assertStringContainsString('jane@enabel.be', $this->upstream[0]['headers']);
    }

    public function testAttachmentIsRelayedOneFilePerRequest(): void
    {
        $client = $this->browser(new MockResponse('{}', ['http_code' => 201]));
        $this->logIn($client);

        $path = tempnam(sys_get_temp_dir(), 'fb');
        file_put_contents($path, 'PNGDATA');
        $client->request('POST', '/_feedback/tickets/IMPALA-1/attachments', files: ['file' => new UploadedFile($path, 'shot.png', 'image/png', null, true)], server: ['HTTP_X-CSRF-Token' => self::CSRF]);
        unlink($path);

        self::assertResponseStatusCodeSame(201);
        self::assertSame('https://feedback.enabel.be/api/v1/tickets/IMPALA-1/attachments', $this->upstream[0]['url']);
        self::assertStringContainsString('name="file"; filename="shot.png"', $this->upstream[0]['body']);
        self::assertStringContainsString('PNGDATA', $this->upstream[0]['body']);

        $client->request('POST', '/_feedback/tickets/IMPALA-1/attachments', server: ['HTTP_X-CSRF-Token' => self::CSRF]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['errors' => ['file' => 'required']], $this->decoded($client));
        self::assertCount(1, $this->upstream);
    }

    public function testUploadRejectedByPhpIsTooLargeNotMissing(): void
    {
        $client = $this->browser(new MockResponse('{}', ['http_code' => 201]));
        $this->logIn($client);

        // What PHP hands over for a file above upload_max_filesize: no content, UPLOAD_ERR_INI_SIZE.
        foreach ([\UPLOAD_ERR_INI_SIZE, \UPLOAD_ERR_FORM_SIZE] as $error) {
            $client->request('POST', '/_feedback/tickets/IMPALA-1/attachments', files: ['file' => new UploadedFile(__FILE__, 'huge.png', 'image/png', $error, true)], server: ['HTTP_X-CSRF-Token' => self::CSRF]);
            self::assertResponseStatusCodeSame(413);
            self::assertSame(['error' => 'file_too_large'], $this->decoded($client));
        }
        self::assertSame([], $this->upstream);
    }

    public function testRequestAbovePostMaxSizeIsTooLarge(): void
    {
        $client = $this->browser(new MockResponse('{}', ['http_code' => 201]));
        $this->logIn($client);

        // Above post_max_size PHP drops the whole body: no file, only the announced length.
        $client->request('POST', '/_feedback/tickets/IMPALA-1/attachments', server: ['HTTP_X-CSRF-Token' => self::CSRF, 'CONTENT_LENGTH' => (string) (UploadedFile::getMaxFilesize() + 1)]);

        self::assertResponseStatusCodeSame(413);
        self::assertSame(['error' => 'file_too_large'], $this->decoded($client));
        self::assertSame([], $this->upstream);
    }

    public function testUploadTheHostCouldNotReceiveIsNotReportedAsMissing(): void
    {
        $client = $this->browser(new MockResponse('{}', ['http_code' => 201]));
        $this->logIn($client);

        foreach ([\UPLOAD_ERR_PARTIAL, \UPLOAD_ERR_NO_TMP_DIR, \UPLOAD_ERR_CANT_WRITE] as $error) {
            $client->request('POST', '/_feedback/tickets/IMPALA-1/attachments', files: ['file' => new UploadedFile(__FILE__, 'shot.png', 'image/png', $error, true)], server: ['HTTP_X-CSRF-Token' => self::CSRF]);
            self::assertResponseStatusCodeSame(400);
            self::assertSame(['error' => 'upload_failed'], $this->decoded($client));
        }
        self::assertSame([], $this->upstream);
    }

    public function testUnavailableUpstreamGives503(): void
    {
        $client = $this->browser(
            new MockResponse('SQLSTATE secret trace for https://t0k3n@feedback.enabel.be', ['http_code' => 500]),
            new MockResponse('', ['error' => 'timeout']),
        );
        $this->logIn($client);

        $this->json($client, 'GET', '/_feedback/tickets');
        self::assertResponseStatusCodeSame(503);
        self::assertSame(['error' => 'unavailable'], $this->decoded($client));

        $this->json($client, 'POST', '/_feedback/tickets', ['type' => 'bug', 'title' => 'x', 'answers' => []]);
        self::assertResponseStatusCodeSame(503);
        self::assertSame('{"error":"unavailable"}', $client->getResponse()->getContent());
        self::assertStringNotContainsString('t0k3n', (string) $client->getResponse()->getContent());
    }

    public function testUpstream422IsRelayedWithFieldErrors(): void
    {
        $client = $this->browser(new MockResponse(json_encode(['errors' => ['title' => 'This value is too short.', 'answers.happened' => ['Required.']]], \JSON_THROW_ON_ERROR), ['http_code' => 422]));
        $this->logIn($client);

        $this->json($client, 'POST', '/_feedback/tickets', ['type' => 'bug', 'title' => 'x', 'answers' => []]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['errors' => ['title' => 'This value is too short.', 'answers.happened' => 'Required.']], $this->decoded($client));
    }

    public function testUnknownTicketGives404ButDeclareNotFoundIsUnavailable(): void
    {
        $client = $this->browser(new MockResponse('', ['http_code' => 404]), new MockResponse('', ['http_code' => 404]));
        $this->logIn($client);

        $this->json($client, 'GET', '/_feedback/tickets/NOPE-1');
        self::assertResponseStatusCodeSame(404);
        self::assertSame(['error' => 'not_found'], $this->decoded($client));

        $this->json($client, 'POST', '/_feedback/tickets', ['type' => 'bug', 'title' => 'x', 'answers' => []]);
        self::assertResponseStatusCodeSame(503);
    }

    public function testMalformedJsonBodyGets400(): void
    {
        $client = $this->browser(new MockResponse('{}'));
        $this->logIn($client);

        $client->request('POST', '/_feedback/tickets', server: ['HTTP_X-CSRF-Token' => self::CSRF, 'CONTENT_TYPE' => 'application/json'], content: '{nope');

        self::assertResponseStatusCodeSame(400);
        self::assertSame([], $this->upstream);
    }

    public function testDisabledBundleGives404(): void
    {
        self::$config = ['dsn' => ''];
        $client = $this->browser(new MockResponse('[]'));
        $this->logIn($client);

        $this->json($client, 'GET', '/_feedback/tickets');
        self::assertResponseStatusCodeSame(404);

        $this->json($client, 'POST', '/_feedback/tickets', ['type' => 'bug', 'title' => 'x', 'answers' => []]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->upstream);
    }

    private function browser(MockResponse ...$responses): KernelBrowser
    {
        TestKernel::$httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            $this->upstream[] = [
                'method' => $method,
                'url' => $url,
                'headers' => implode("\n", array_filter(\is_array($options['headers']) ? $options['headers'] : [], \is_string(...))),
                'body' => \is_string($options['body'] ?? null) ? $options['body'] : '',
            ];

            return array_shift($responses) ?? new MockResponse('', ['http_code' => 500]);
        });

        return static::createClient();
    }

    /**
     * Logs jane@enabel.be in, or, when impersonating, admin@enabel.be switched to jane@enabel.be (switch_user).
     */
    private function logIn(KernelBrowser $client, bool $impersonating = false): void
    {
        $client->loginUser(new InMemoryUser('jane@enabel.be', 'x', ['ROLE_USER']), 'main');

        // Stores the CSRF token in the session of the logged-in browser, as the page would have.
        $session = $client->getSession();
        self::assertNotNull($session);
        $session->set('_csrf/enabel_feedback', self::CSRF);
        if ($impersonating) {
            $admin = new InMemoryUser('admin@enabel.be', 'x', ['ROLE_ADMIN', 'ROLE_ALLOWED_TO_SWITCH']);
            $jane = new InMemoryUser('jane@enabel.be', 'x', ['ROLE_USER']);
            $original = new UsernamePasswordToken($admin, 'main', $admin->getRoles());
            $session->set('_security_main', serialize(new SwitchUserToken($jane, 'main', $jane->getRoles(), $original)));
        }
        $session->save();
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function json(KernelBrowser $client, string $method, string $uri, ?array $body = null): void
    {
        $client->request($method, $uri, server: ['HTTP_X-CSRF-Token' => self::CSRF, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<mixed>
     */
    private static function assertIsArrayAndReturn(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }

    /**
     * Reads a value of the JSON response, following the given keys.
     */
    private function decoded(KernelBrowser $client, string|int ...$path): mixed
    {
        return $this->walk(json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR), $path);
    }

    /**
     * Reads a value of the JSON body sent upstream by request number $request, following the given keys.
     */
    private function sent(int $request, string|int ...$path): mixed
    {
        return $this->walk(json_decode($this->upstream[$request]['body'], true, flags: \JSON_THROW_ON_ERROR), $path);
    }

    /**
     * @param array<string|int> $path
     */
    private function walk(mixed $data, array $path): mixed
    {
        foreach ($path as $key) {
            if (!\is_array($data)) {
                return null;
            }
            $data = $data[$key] ?? null;
        }

        return $data;
    }
}
