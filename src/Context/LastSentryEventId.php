<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Feedback\Context;

use Sentry\SentrySdk;

/**
 * Id of the last event the Sentry SDK sent in this process. sentry/sentry is only suggested.
 */
final class LastSentryEventId
{
    public function get(): ?string
    {
        if (!class_exists(SentrySdk::class)) {
            return null;
        }

        $id = SentrySdk::getCurrentHub()->getLastEventId();

        return null === $id ? null : (string) $id;
    }
}
