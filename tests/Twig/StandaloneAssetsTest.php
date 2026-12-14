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
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * <twig:Enabel:Feedback:StandaloneAssets /> on a page without import map (an error page): the stylesheet and one
 * module script, every URL resolved by AssetMapper, and nothing at all whenever something is missing.
 */
final class StandaloneAssetsTest extends WebTestCase
{
    private const string DSN = 'https://t0k3n@feedback.enabel.be/impala';

    /** @var array<string, mixed> */
    private static array $config = ['dsn' => self::DSN];

    /** @var array<string, mixed> */
    private static array $assetMapper = [];

    private static bool $assets = true;

    /**
     * @param array<string, mixed> $options
     */
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new TestKernel(self::$config, assetMapper: self::$assetMapper, assets: self::$assets);
    }

    protected function tearDown(): void
    {
        self::$config = ['dsn' => self::DSN];
        self::$assetMapper = [];
        self::$assets = true;
        TestKernel::$logger = null;
        parent::tearDown();
    }

    public function testTheScriptCarriesTheNonceItIsGiven(): void
    {
        $crawler = $this->loggedIn()->request('GET', '/standalone-error-page?nonce=N0nce%2B%2F%3D');

        self::assertResponseIsSuccessful();
        self::assertSame('N0nce+/=', $crawler->filter('script[type="module"]')->attr('nonce'));
        // The stylesheet needs none: style-src of such a policy keeps 'self'.
        self::assertNull($crawler->filter('head link[rel="stylesheet"]')->attr('nonce'));
    }

    public function testNoNonceAttributeWithoutNonce(): void
    {
        $client = $this->loggedIn();
        $crawler = $client->request('GET', '/standalone-error-page');

        self::assertNull($crawler->filter('script[type="module"]')->attr('nonce'));

        $crawler = $client->request('GET', '/standalone-error-page?nonce=');

        self::assertNull($crawler->filter('script[type="module"]')->attr('nonce'));
    }

    public function testRendersStylesheetAndOneModuleScriptWithResolvedUrls(): void
    {
        $crawler = $this->loggedIn()->request('GET', '/standalone-error-page');

        self::assertResponseIsSuccessful();
        $link = $crawler->filter('head link[rel="stylesheet"]');
        self::assertCount(1, $link);
        self::assertMatchesRegularExpression('#^/assets/@enabel/feedback-bundle/feedback-widget-[\w-]+\.css$#', (string) $link->attr('href'));

        $scripts = $crawler->filter('script');
        self::assertCount(1, $scripts, 'one script, no import map, nothing inline');
        $script = $scripts->first();
        self::assertSame('module', $script->attr('type'));
        self::assertSame('', trim($script->text('')));
        self::assertMatchesRegularExpression('#^/assets/@enabel/feedback-bundle/standalone-[\w-]+\.js$#', (string) $script->attr('src'));
        // The host's own Stimulus, found through its import map, and the widget module: both digested URLs.
        self::assertMatchesRegularExpression('#^/assets/stimulus-[\w-]+\.js$#', (string) $script->attr('data-enabel-feedback-stimulus'));
        self::assertMatchesRegularExpression('#^/assets/@enabel/feedback-bundle/widget-[\w-]+\.js$#', (string) $script->attr('data-enabel-feedback-widget'));

        // The widget itself, in error mode, stays hidden until its controller connects.
        $widget = $crawler->filter('body .fbk-widget');
        self::assertCount(1, $widget);
        self::assertSame('true', $widget->attr('data-enabel--feedback--widget-error-value'));
        self::assertNotNull($widget->attr('hidden'));
    }

    public function testEveryUrlIsServedByTheAssetMapper(): void
    {
        $client = $this->loggedIn();
        $script = $client->request('GET', '/standalone-error-page')->filter('script');

        foreach (['src', 'data-enabel-feedback-stimulus', 'data-enabel-feedback-widget'] as $attribute) {
            $client->request('GET', (string) $script->attr($attribute));
            self::assertResponseIsSuccessful($attribute);
        }
    }

    public function testRendersNothingWhenDisabled(): void
    {
        self::$config = ['dsn' => ''];

        $this->assertPageWithoutAssets($this->loggedIn());
    }

    public function testRendersNothingForAnonymous(): void
    {
        $this->assertPageWithoutAssets(static::createClient());
    }

    /**
     * @param array<string, mixed> $assetMapper
     */
    #[DataProvider('brokenAssets')]
    public function testRendersNothingAndDoesNotThrowWhenAnAssetCannotBeResolved(array $assetMapper): void
    {
        self::$assetMapper = $assetMapper;

        $this->assertPageWithoutAssets($this->loggedIn());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function brokenAssets(): iterable
    {
        $fixtures = __DIR__.'/../App';

        yield 'Stimulus file missing' => [['importmap_path' => $fixtures.'/importmap_missing_file.php']];
        yield 'no Stimulus in the import map' => [['importmap_path' => $fixtures.'/importmap_without_stimulus.php']];
        yield 'import map the reader rejects' => [['importmap_path' => $fixtures.'/importmap_invalid.php']];
        yield 'import map file absent' => [['importmap_path' => $fixtures.'/importmap_absent.php']];
        yield 'widget stylesheet not mapped' => [['excluded_patterns' => ['*/feedback-widget.css']]];
        yield 'widget module not mapped' => [['excluded_patterns' => ['*/widget.js']]];
        yield 'standalone module not mapped' => [['excluded_patterns' => ['*/standalone.js']]];
    }

    public function testRendersNothingWithoutAssetMapper(): void
    {
        self::$assetMapper = ['enabled' => false];

        $this->assertPageWithoutAssets($this->loggedIn());
    }

    public function testRendersNothingWithoutTheAssetComponent(): void
    {
        self::$assets = false;

        $this->assertPageWithoutAssets($this->loggedIn());
    }

    public function testLogsOneWarningWhenResolvingTheAssetsThrows(): void
    {
        TestKernel::$logger = new BufferingLogger();
        self::$assetMapper = ['importmap_path' => __DIR__.'/../App/importmap_invalid.php'];

        $this->assertPageWithoutAssets($this->loggedIn());

        $warnings = self::warnings();
        self::assertCount(1, $warnings);
        self::assertStringStartsWith('The feedback widget is not loaded on this page, its assets could not be resolved: InvalidArgumentException: The following keys are not valid for the importmap entry "@hotwired/stimulus"', $warnings[0]);
    }

    public function testLogsNothingWhenAFileIsSimplyMissing(): void
    {
        TestKernel::$logger = new BufferingLogger();
        self::$assetMapper = ['importmap_path' => __DIR__.'/../App/importmap_missing_file.php'];

        $this->assertPageWithoutAssets($this->loggedIn());

        self::assertSame([], self::warnings());
    }

    private function assertPageWithoutAssets(KernelBrowser $client): void
    {
        $crawler = $client->request('GET', '/standalone-error-page');

        self::assertResponseIsSuccessful();
        self::assertSame('Oops, an error occurred', $crawler->filter('main')->text());
        self::assertCount(0, $crawler->filter('link'));
        self::assertCount(0, $crawler->filter('script'));
        self::assertStringNotContainsString('feedback-bundle', (string) $client->getResponse()->getContent());
    }

    /**
     * @return list<string> the messages logged at warning level since the last call
     */
    private static function warnings(): array
    {
        $warnings = [];
        foreach (TestKernel::logger()->cleanLogs() as $log) {
            if (\is_array($log) && 'warning' === ($log[0] ?? null) && \is_string($log[1] ?? null)) {
                $warnings[] = $log[1];
            }
        }

        return $warnings;
    }

    private function loggedIn(): KernelBrowser
    {
        $client = static::createClient();
        $client->loginUser(new InMemoryUser('jane@enabel.be', 'x', ['ROLE_USER']), 'main');

        return $client;
    }
}
