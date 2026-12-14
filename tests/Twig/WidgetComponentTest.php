<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Feedback\Tests\Twig;

use Enabel\Feedback\Tests\App\TestKernel;
use Sentry\ClientBuilder;
use Sentry\SentrySdk;
use Sentry\State\Hub;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class WidgetComponentTest extends WebTestCase
{
    private const string DSN = 'https://t0k3n@feedback.enabel.be/impala';
    private const string PREFIX = 'data-enabel--feedback--widget-';

    /** @var array<string, mixed> */
    private static array $config = ['dsn' => self::DSN];

    private static bool $security = true;

    private static bool $csrf = true;

    private static bool $sessionDown = false;

    /**
     * @param array<string, mixed> $options
     */
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new TestKernel(self::$config, self::$security, self::$csrf, sessionDown: self::$sessionDown);
    }

    protected function setUp(): void
    {
        SentrySdk::setCurrentHub(new Hub(ClientBuilder::create([])->getClient()));
        TestKernel::$httpClient = new MockHttpClient(new MockResponse('[]'));
    }

    protected function tearDown(): void
    {
        TestKernel::$httpClient = null;
        self::$config = ['dsn' => self::DSN];
        self::$security = true;
        self::$csrf = true;
        self::$sessionDown = false;
        parent::tearDown();
    }

    public function testRendersNothingWhenDisabled(): void
    {
        self::$config = ['dsn' => ''];
        $client = static::createClient();
        $client->loginUser(new InMemoryUser('jane@enabel.be', 'x', ['ROLE_USER']), 'main');

        $crawler = $client->request('GET', '/page');

        self::assertResponseIsSuccessful();
        self::assertSame('Host page', $crawler->filter('main')->text());
        self::assertCount(0, $crawler->filter('.fbk-widget'));
        self::assertStringNotContainsString('fbk-', (string) $client->getResponse()->getContent());
    }

    public function testRendersNothingForAnonymous(): void
    {
        $client = static::createClient();

        $crawler = $client->request('GET', '/page');

        self::assertResponseIsSuccessful();
        self::assertSame('Host page', $crawler->filter('main')->text());
        self::assertStringNotContainsString('fbk-', (string) $client->getResponse()->getContent());
    }

    public function testRendersNothingAndAnswers404WithoutSecurityServices(): void
    {
        self::$security = false;
        $client = static::createClient();

        $crawler = $client->request('GET', '/page');
        self::assertResponseIsSuccessful();
        self::assertSame('Host page', $crawler->filter('main')->text());
        self::assertStringNotContainsString('fbk-', (string) $client->getResponse()->getContent());

        $client->request('GET', '/_feedback/tickets');
        self::assertResponseStatusCodeSame(404);
        self::assertSame('{"error":"not_found"}', $client->getResponse()->getContent());
    }

    public function testRendersNothingAndAnswers404WithoutCsrfProtection(): void
    {
        self::$csrf = false;
        $client = $this->loggedIn();

        $crawler = $client->request('GET', '/page');
        self::assertResponseIsSuccessful();
        self::assertSame('Host page', $crawler->filter('main')->text());
        self::assertStringNotContainsString('fbk-', (string) $client->getResponse()->getContent());

        $client->request('GET', '/_feedback/tickets');
        self::assertResponseStatusCodeSame(404);
        self::assertSame('{"error":"not_found"}', $client->getResponse()->getContent());
    }

    public function testRendersRouteAndCsrfTokenAsDataAttributes(): void
    {
        $client = $this->loggedIn();

        $widget = $this->widget($client->request('GET', '/page'));

        self::assertSame('enabel--feedback--widget', $widget->attr('data-controller'));
        // The stylesheet comes with the lazy controller: the widget shows once its controller activates, never unstyled.
        self::assertNotNull($widget->attr('hidden'));
        self::assertSame('page', $widget->attr(self::PREFIX.'route-value'));
        self::assertSame('false', $widget->attr(self::PREFIX.'error-value'));
        self::assertNull($widget->attr(self::PREFIX.'sentry-event-id-value'));
        self::assertSame('/_feedback/tickets', $widget->attr(self::PREFIX.'declare-url-value'));
        self::assertSame('/_feedback/tickets', $widget->attr(self::PREFIX.'list-url-value'));
        self::assertSame('/_feedback/tickets/__reference__', $widget->attr(self::PREFIX.'ticket-url-value'));
        self::assertCount(1, $widget->filter('button.fbk-fab[aria-controls]'));
        self::assertCount(1, $widget->filter('[role="dialog"][aria-labelledby][hidden]'));
        self::assertCount(0, $widget->filter('.fbk-fab--alert'));

        // The rendered token is the one the endpoints accept.
        $token = (string) $widget->attr(self::PREFIX.'csrf-token-value');
        self::assertNotSame('', $token);
        $client->request('GET', '/_feedback/tickets', server: ['HTTP_X-CSRF-Token' => $token]);
        self::assertResponseIsSuccessful();
        $client->request('GET', '/_feedback/tickets', server: ['HTTP_X-CSRF-Token' => 'forged']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testRendersForTheOriginalUserUnderImpersonation(): void
    {
        $client = static::createClient();
        $admin = new InMemoryUser('admin@enabel.be', 'x', ['ROLE_ADMIN', 'ROLE_ALLOWED_TO_SWITCH']);
        $jane = new InMemoryUser('jane@enabel.be', 'x', ['ROLE_USER']);
        $session = $client->getSession();
        self::assertNotNull($session);
        $session->set('_security_main', serialize(new SwitchUserToken($jane, 'main', $jane->getRoles(), new UsernamePasswordToken($admin, 'main', $admin->getRoles()))));
        $session->save();

        $widget = $this->widget($client->request('GET', '/page'));

        // The token rendered while impersonating is accepted by the endpoints (whose requester is pinned in WidgetControllerTest).
        $client->request('GET', '/_feedback/tickets', server: ['HTTP_X-CSRF-Token' => (string) $widget->attr(self::PREFIX.'csrf-token-value')]);
        self::assertResponseIsSuccessful();
    }

    public function testErrorModeCarriesSentryEventId(): void
    {
        $client = $this->loggedIn();
        $eventId = SentrySdk::getCurrentHub()->captureMessage('Something broke');
        self::assertNotNull($eventId);

        $widget = $this->widget($client->request('GET', '/error-page'));

        self::assertSame('true', $widget->attr(self::PREFIX.'error-value'));
        // On an error page the scripts may fail to load: the button only shows once its controller connects.
        self::assertNotNull($widget->attr('hidden'));
        self::assertSame((string) $eventId, $widget->attr(self::PREFIX.'sentry-event-id-value'));
        self::assertCount(1, $widget->filter('button.fbk-fab.fbk-fab--alert'));
        self::assertCount(1, $widget->filter('input[name="type"][value="bug"][checked]'));
        self::assertCount(1, $widget->filter('.fbk-error-notice:not([hidden])'));
    }

    public function testErrorModeRendersNothingWhenTheSessionStoreFails(): void
    {
        self::$sessionDown = true;
        $client = $this->loggedIn();

        $crawler = $client->request('GET', '/error-page');

        // The host's error page stays intact, without the widget.
        self::assertResponseIsSuccessful();
        self::assertSame('Oops, an error occurred', $crawler->filter('main')->text());
        self::assertStringNotContainsString('fbk-', (string) $client->getResponse()->getContent());
    }

    public function testNormalModeStillFailsWhenTheSessionStoreFails(): void
    {
        self::$sessionDown = true;
        $client = $this->loggedIn();

        // Unchanged outside error mode: a broken session store is the host's error, not hidden by the widget.
        $client->request('GET', '/page');

        self::assertResponseStatusCodeSame(500);
    }

    public function testErrorModeWithoutSentryEventShowsNoBanner(): void
    {
        $client = $this->loggedIn();

        $widget = $this->widget($client->request('GET', '/error-page'));

        self::assertSame('true', $widget->attr(self::PREFIX.'error-value'));
        self::assertNull($widget->attr(self::PREFIX.'sentry-event-id-value'));
        self::assertCount(1, $widget->filter('button.fbk-fab.fbk-fab--alert'));
        self::assertCount(1, $widget->filter('.fbk-error-notice[hidden]'));
        self::assertCount(0, $widget->filter('.fbk-error-notice:not([hidden])'));
    }

    public function testLabelsFollowRequestLocale(): void
    {
        $client = $this->loggedIn();

        $fr = $this->widget($client->request('GET', '/page/fr'));
        self::assertSame('Mes demandes', trim($fr->filter('[role="tab"]')->eq(1)->text()));
        self::assertSame('Qu\'est-ce que tu faisais ?', $fr->filter('label[for$="-answer1"]')->text());
        $labels = json_decode((string) $fr->attr(self::PREFIX.'labels-value'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($labels);
        $states = [
            'new' => 'Reçue',
            'accepted' => 'Acceptée',
            'later' => 'Plus tard',
            'in_progress' => 'En cours',
            'to_test' => 'En test',
            'validated' => 'En test',
            'in_prod' => 'En production',
            'refused' => 'Refusée',
            'not_a_bug' => 'Pas un bug',
            'resolved' => 'Résolue',
        ];
        foreach ($states as $state => $label) {
            self::assertSame($label, $labels['state.'.$state] ?? null, $state);
        }
        self::assertSame('fr', $fr->attr(self::PREFIX.'locale-value'));

        $en = $this->widget($client->request('GET', '/page/en'));
        self::assertSame('My requests', trim($en->filter('[role="tab"]')->eq(1)->text()));
        self::assertSame('What were you doing?', $en->filter('label[for$="-answer1"]')->text());
        $labels = json_decode((string) $en->attr(self::PREFIX.'labels-value'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($labels);
        self::assertSame('Resolved', $labels['state.resolved'] ?? null);
    }

    private function loggedIn(): KernelBrowser
    {
        $client = static::createClient();
        $client->loginUser(new InMemoryUser('jane@enabel.be', 'x', ['ROLE_USER']), 'main');

        return $client;
    }

    private function widget(Crawler $crawler): Crawler
    {
        self::assertResponseIsSuccessful();
        $widget = $crawler->filter('.fbk-widget');
        self::assertCount(1, $widget);

        return $widget;
    }
}
