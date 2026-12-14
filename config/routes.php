<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Symfony\Component\Routing\Loader\Configurator;

use Enabel\Feedback\Controller\WidgetController;

return static function (RoutingConfigurator $routes): void {
    $routes = $routes->collection('enabel_feedback_')->prefix('/_feedback');

    $routes->add('declare', '/tickets')->controller([WidgetController::class, 'declare'])->methods(['POST']);
    $routes->add('list', '/tickets')->controller([WidgetController::class, 'list'])->methods(['GET']);
    $routes->add('show', '/tickets/{reference}')->controller([WidgetController::class, 'show'])->methods(['GET']);
    $routes->add('comment', '/tickets/{reference}/comments')->controller([WidgetController::class, 'comment'])->methods(['POST']);
    $routes->add('attach', '/tickets/{reference}/attachments')->controller([WidgetController::class, 'attach'])->methods(['POST']);
};
