<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Feedback;

/**
 * https://<token>@feedback.enabel.be/<application key>, on the model of SENTRY_DSN.
 */
final readonly class Dsn
{
    public function __construct(
        public string $baseUrl,
        public string $token,
        public string $applicationKey,
    ) {
    }

    /**
     * An empty DSN disables the widget (null); a malformed one is a configuration error.
     *
     * @throws \InvalidArgumentException
     */
    public static function parse(string $dsn): ?self
    {
        $dsn = trim($dsn);
        if ('' === $dsn) {
            return null;
        }

        $parts = parse_url($dsn);
        $path = \is_array($parts) ? trim($parts['path'] ?? '', '/') : '';

        if (
            !\is_array($parts)
            || !\in_array($parts['scheme'] ?? null, ['http', 'https'], true)
            || '' === ($parts['host'] ?? '')
            || '' === ($parts['user'] ?? '')
            || isset($parts['pass'])
            || '' === $path
            || str_contains($path, '/')
        ) {
            throw new \InvalidArgumentException('Invalid Feedback DSN: expected "https://<token>@<host>/<application key>".');
        }

        $baseUrl = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');

        return new self($baseUrl, rawurldecode($parts['user']), rawurldecode($path));
    }
}
