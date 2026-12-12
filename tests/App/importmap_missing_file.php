<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

// "@hotwired/stimulus" points to a file that is not there (vendor directory not downloaded, for instance).
return [
    '@hotwired/stimulus' => ['path' => './assets/missing.js'],
];
