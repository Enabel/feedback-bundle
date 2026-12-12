<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Feedback\Context;

use Enabel\Feedback\Identity\RequesterUser;
use Symfony\Component\HttpFoundation\Request;

/**
 * Builds the "context" of a declaration: what the browser reports (url, route, viewport) and what
 * the server knows (user agent, environment, release, last Sentry event, the user being impersonated).
 */
final readonly class ContextCollector
{
    public function __construct(
        private LastSentryEventId $lastSentryEventId,
        private string $environment,
        private ?string $release = null,
        private RequesterUser $requesterUser = new RequesterUser(),
    ) {
    }

    /**
     * @param array<string, mixed> $fromBrowser
     *
     * @return array{url: ?string, route: ?string, environment: string, release: ?string, userAgent: ?string, viewport: ?string, sentryEventId: ?string, impersonating: ?string}
     */
    public function collect(Request $request, array $fromBrowser): array
    {
        return [
            'url' => $this->text($fromBrowser['url'] ?? null) ?? $this->text($request->headers->get('Referer')),
            'route' => $this->text($fromBrowser['route'] ?? null),
            'environment' => $this->environment,
            'release' => '' === $this->release ? null : $this->release,
            'userAgent' => $this->text($request->headers->get('User-Agent')),
            'viewport' => $this->text($fromBrowser['viewport'] ?? null),
            'sentryEventId' => $this->sentryEventId($fromBrowser['sentryEventId'] ?? null) ?? $this->lastSentryEventId->get(),
            // Under switch_user the requester is the original user; this names the one they act as.
            'impersonating' => $this->requesterUser->impersonated(),
        ];
    }

    /**
     * The error page renders the id of its event; the declaration comes in a later request, where the
     * SDK no longer knows it. Only a Sentry event id (32 hexadecimal characters) is kept.
     */
    private function sentryEventId(mixed $value): ?string
    {
        return \is_string($value) && 1 === preg_match('/^[0-9a-f]{32}\z/', $value) ? $value : null;
    }

    private function text(mixed $value): ?string
    {
        return \is_string($value) && '' !== $value ? $value : null;
    }
}
