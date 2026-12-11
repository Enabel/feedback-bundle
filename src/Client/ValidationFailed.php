<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Feedback\Client;

final class ValidationFailed extends \RuntimeException
{
    /**
     * @param array<string, string> $errors message per field path, e.g. "answers.happened"
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('The Feedback application rejected the request: '.implode(' ', $errors));
    }
}
