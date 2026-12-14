<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Feedback\Tests\App;

use Enabel\Feedback\Client\FeedbackClient;
use Enabel\Feedback\EnabelFeedbackBundle;
use Enabel\Feedback\Identity\RequesterResolverInterface;
use Enabel\Feedback\Tests\Fixtures\UnreachableSessionTokenStorage;
use Symfony\Bundle\FrameworkBundle\Controller\TemplateController;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\UX\TwigComponent\TwigComponentBundle;

/**
 * Minimal application: boots the bundle with the given "enabel_feedback" configuration, or without any,
 * and with or without the security services (SecurityBundle, CSRF protection, each on its own), or with a session store that fails. Public aliases give the
 * tests access to the bundle's services; /page/{_locale} and /error-page render the widget, /standalone-error-page
 * renders it with its standalone assets on a page that has no import map, as an error page does.
 */
final class TestKernel extends Kernel
{
    use MicroKernelTrait;

    /** Replaces the "http_client" service when set: the one test double, at the HTTP boundary. */
    public static ?HttpClientInterface $httpClient = null;

    public static function httpClient(): HttpClientInterface
    {
        return self::$httpClient ?? throw new \LogicException('No HTTP client set for the test kernel.');
    }

    /** Replaces the "logger" service when set, to read what the bundle logged. */
    public static ?BufferingLogger $logger = null;

    public static function logger(): BufferingLogger
    {
        return self::$logger ?? throw new \LogicException('No logger set for the test kernel.');
    }

    /**
     * @param array<string, mixed>|null $feedback    configuration of enabel_feedback, null for none
     * @param array<string, mixed>      $assetMapper framework.asset_mapper options replacing the defaults (fixture import map, excluded patterns)
     * @param bool                      $assets      whether the Asset component (assets.packages) is enabled
     * @param bool                      $sessionDown whether the session store fails when the CSRF token is read
     */
    public function __construct(
        private readonly ?array $feedback = null,
        private readonly bool $security = true,
        private readonly bool $csrf = true,
        private readonly array $assetMapper = [],
        private readonly bool $assets = true,
        private readonly bool $sessionDown = false,
    ) {
        parent::__construct('test', true);

        (new Filesystem())->remove($this->getCacheDir());
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new TwigBundle();
        yield new TwigComponentBundle();
        if ($this->security) {
            yield new SecurityBundle();
        }
        yield new EnabelFeedbackBundle();
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir().'/enabel_feedback_tests/'.md5(serialize([$this->feedback, $this->security, $this->csrf, $this->assetMapper, $this->assets, $this->sessionDown, null !== self::$logger])).'/cache';
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir().'/enabel_feedback_tests/'.md5(serialize([$this->feedback, $this->security, $this->csrf, $this->assetMapper, $this->assets, $this->sessionDown, null !== self::$logger])).'/log';
    }

    protected function configureContainer(ContainerBuilder $container, LoaderInterface $loader): void
    {
        $container->loadFromExtension('framework', [
            'secret' => 'test',
            'test' => true,
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => true],
            'csrf_protection' => $this->security && $this->csrf,
            'session' => ['handler_id' => null, 'cookie_secure' => 'auto', 'cookie_samesite' => 'lax'],
            'default_locale' => 'en',
            'translator' => ['fallbacks' => ['en']],
            'assets' => ['enabled' => $this->assets],
            // The host's own assets: an import map whose "@hotwired/stimulus" entry points to a stand-in file.
            'asset_mapper' => $this->assetMapper + [
                'paths' => [__DIR__.'/assets' => ''],
                'importmap_path' => __DIR__.'/importmap.php',
            ],
        ]);

        $container->loadFromExtension('twig', ['default_path' => __DIR__.'/templates']);
        $container->loadFromExtension('twig_component', ['anonymous_template_directory' => 'components/', 'defaults' => []]);

        if ($this->security) {
            $container->loadFromExtension('security', [
                'providers' => ['users' => ['memory' => ['users' => [
                    'jane@enabel.be' => ['password' => 'x', 'roles' => ['ROLE_USER']],
                    // Impersonates jane@enabel.be in the switch_user tests.
                    'admin@enabel.be' => ['password' => 'x', 'roles' => ['ROLE_ADMIN', 'ROLE_ALLOWED_TO_SWITCH']],
                ]]]],
                'firewalls' => ['main' => ['lazy' => true, 'provider' => 'users']],
            ]);
        }

        if (null !== self::$logger) {
            $container->addCompilerPass(new class implements CompilerPassInterface {
                public function process(ContainerBuilder $container): void
                {
                    $container->setDefinition('logger', (new Definition(BufferingLogger::class))->setFactory([TestKernel::class, 'logger']));
                }
            });
        }

        if (null !== self::$httpClient) {
            $container->addCompilerPass(new class implements CompilerPassInterface {
                public function process(ContainerBuilder $container): void
                {
                    $container->setDefinition('http_client', (new Definition(HttpClientInterface::class))->setFactory([TestKernel::class, 'httpClient']));
                }
            });
        }

        if ($this->sessionDown) {
            $container->addCompilerPass(new class implements CompilerPassInterface {
                public function process(ContainerBuilder $container): void
                {
                    if ($container->hasDefinition('security.csrf.token_storage')) {
                        $container->setDefinition('security.csrf.token_storage', new Definition(UnreachableSessionTokenStorage::class));
                    }
                }
            });
        }

        if (null !== $this->feedback) {
            $container->loadFromExtension('enabel_feedback', $this->feedback);
        }

        $container->setAlias('test.feedback_client', FeedbackClient::class)->setPublic(true);
        $container->setAlias('test.requester_resolver', RequesterResolverInterface::class)->setPublic(true);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import(__DIR__.'/../../config/routes.php');

        // TemplateController directly: RouteConfigurator::template() does not exist in every Symfony 8 release.
        $routes->add('page', '/page/{_locale}')
            ->controller(TemplateController::class)
            ->defaults(['template' => 'page.html.twig', '_locale' => 'en'])
            ->requirements(['_locale' => 'en|fr']);
        $routes->add('error_page', '/error-page')
            ->controller(TemplateController::class)
            ->defaults(['template' => 'error_page.html.twig']);
        $routes->add('standalone_error_page', '/standalone-error-page')
            ->controller(TemplateController::class)
            ->defaults(['template' => 'standalone_error_page.html.twig']);
    }
}
