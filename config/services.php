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
use Enabel\Feedback\Controller\WidgetController;
use Enabel\Feedback\Context\LastSentryEventId;
use Enabel\Feedback\Identity\DefaultRequesterResolver;
use Enabel\Feedback\Identity\RequesterResolverInterface;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    // $dsn is set from enabel_feedback.dsn.
    $services->set(FeedbackClient::class)
        ->args([
            '$httpClient' => service('http_client'),
            '$logger' => service('logger')->nullOnInvalid(),
        ]);

    $services->set(LastSentryEventId::class);

    $services->set(ContextCollector::class)
        ->args([
            '$lastSentryEventId' => service(LastSentryEventId::class),
            '$environment' => param('kernel.environment'),
            '$release' => env('default::SENTRY_RELEASE'),
        ]);

    $services->set(WidgetController::class)
        ->args([
            '$client' => service(FeedbackClient::class),
            '$requesterResolver' => service(RequesterResolverInterface::class),
            '$contextCollector' => service(ContextCollector::class),
            '$tokenStorage' => service('security.token_storage'),
            '$csrfTokenManager' => service('security.csrf.token_manager'),
        ])
        ->public()
        ->tag('controller.service_arguments');

    // The host application aliases its own resolver to the interface when its user model differs.
    $services->set(DefaultRequesterResolver::class)
        ->args([
            '$requestStack' => service('request_stack'),
            '$defaultLocale' => param('kernel.default_locale'),
        ]);
    $services->alias(RequesterResolverInterface::class, DefaultRequesterResolver::class);
};
