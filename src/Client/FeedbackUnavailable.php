<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Feedback\Client;

/**
 * The Feedback application cannot be reached or answered with an error: the user may retry later.
 */
final class FeedbackUnavailable extends \RuntimeException
{
}
