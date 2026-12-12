<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Enabel\Feedback\Client\FeedbackClient;
use Enabel\Feedback\Context\ContextCollector;
use Enabel\Feedback\Context\LastSentryEventId;
use Enabel\Feedback\Controller\WidgetController;
use Enabel\Feedback\Identity\DefaultRequesterResolver;
use Enabel\Feedback\Identity\RequesterResolverInterface;
use Enabel\Feedback\Identity\RequesterUser;
use Enabel\Feedback\Twig\Component\StandaloneAssets;
use Enabel\Feedback\Twig\Component\Widget;
use Enabel\Feedback\Twig\WidgetVisibility;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    // $dsn is set from enabel_feedback.dsn.
    $services->set(FeedbackClient::class)
        ->args([
            '$httpClient' => service('http_client'),
            '$logger' => service('logger')->nullOnInvalid(),
        ]);

    $services->set(LastSentryEventId::class);

    // Who the requester is, for every path (under switch_user, the original user).
    $services->set(RequesterUser::class)
        ->args([
            '$tokenStorage' => service('security.token_storage')->nullOnInvalid(),
        ]);

    $services->set(ContextCollector::class)
        ->args([
            '$lastSentryEventId' => service(LastSentryEventId::class),
            '$environment' => param('kernel.environment'),
            '$release' => env('default::SENTRY_RELEASE'),
            '$requesterUser' => service(RequesterUser::class),
        ]);

    // A host without SecurityBundle or CSRF protection gets a disabled widget, not a container error.
    $services->set(WidgetController::class)
        ->args([
            '$client' => service(FeedbackClient::class),
            '$requesterResolver' => service(RequesterResolverInterface::class),
            '$contextCollector' => service(ContextCollector::class),
            '$requesterUser' => service(RequesterUser::class),
            '$csrfTokenManager' => service('security.csrf.token_manager')->nullOnInvalid(),
        ])
        ->public()
        ->tag('controller.service_arguments');

    $services->set(WidgetVisibility::class)
        ->args([
            '$client' => service(FeedbackClient::class),
            '$urlGenerator' => service('router'),
            '$requesterUser' => service(RequesterUser::class),
            '$csrfTokenManager' => service('security.csrf.token_manager')->nullOnInvalid(),
        ]);

    $services->set(Widget::class)
        ->args([
            '$visibility' => service(WidgetVisibility::class),
            '$requestStack' => service('request_stack'),
            '$lastSentryEventId' => service(LastSentryEventId::class),
            '$translator' => service('translator')->nullOnInvalid(),
            '$csrfTokenManager' => service('security.csrf.token_manager')->nullOnInvalid(),
        ])
        ->tag('twig.component', [
            'key' => 'Enabel:Feedback:Widget',
            'template' => '@EnabelFeedback/components/Widget.html.twig',
            'expose_public_props' => true,
        ]);

    // A host without AssetMapper or the Asset component gets no standalone assets, not a container error.
    $services->set(StandaloneAssets::class)
        ->args([
            '$visibility' => service(WidgetVisibility::class),
            '$assetMapper' => service('asset_mapper')->nullOnInvalid(),
            '$importMapConfigReader' => service('asset_mapper.importmap.config_reader')->nullOnInvalid(),
            '$packages' => service('assets.packages')->nullOnInvalid(),
            '$logger' => service('logger')->nullOnInvalid(),
        ])
        ->tag('twig.component', [
            'key' => 'Enabel:Feedback:StandaloneAssets',
            'template' => '@EnabelFeedback/components/StandaloneAssets.html.twig',
        ]);

    // The host application aliases its own resolver to the interface when its user model differs.
    $services->set(DefaultRequesterResolver::class)
        ->args([
            '$requestStack' => service('request_stack'),
            '$defaultLocale' => param('kernel.default_locale'),
        ]);
    $services->alias(RequesterResolverInterface::class, DefaultRequesterResolver::class);
};
