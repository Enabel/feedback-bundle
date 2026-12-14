<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

// The import map reader throws on this entry (unknown key).
return [
    '@hotwired/stimulus' => ['path' => './assets/stimulus.js', 'unknown' => true],
];
