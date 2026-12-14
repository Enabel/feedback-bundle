<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Feedback\Client;

use Enabel\Feedback\Dsn;
use Enabel\Feedback\Identity\RequesterIdentity;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Server-to-server client of the Feedback application API. Disabled (no DSN) it throws FeedbackUnavailable.
 */
final class FeedbackClient
{
    /** Idle timeout: a dead or silent Feedback is given up after this long. */
    private const float TIMEOUT = 5.0;

    /** Total duration of a JSON call, so that a Feedback trickling bytes cannot hold a PHP worker of the host. */
    private const float MAX_DURATION = 15.0;

    /** Total duration of an attachment (up to 10 MB sent). */
    private const float MAX_DURATION_ATTACHMENT = 30.0;

    private readonly ?Dsn $dsn;

    /** Whether the rejected-credentials warning was logged (once per client instance: under PHP-FPM, once per request that reaches Feedback). */
    private bool $credentialsWarned = false;

    /**
     * A malformed DSN never throws here (it comes from the environment and must not break the host
     * page): the client is disabled and the problem is logged, without the DSN, which holds the token.
     */
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        string $dsn = '',
        private readonly ?LoggerInterface $logger = null,
    ) {
        try {
            $this->dsn = Dsn::parse($dsn);
        } catch (\InvalidArgumentException $e) {
            $this->logger?->error('The Feedback widget is disabled: '.$e->getMessage());
            $this->dsn = null;
        }
    }

    public function isEnabled(): bool
    {
        return null !== $this->dsn;
    }

    /**
     * @param array<string, string|null> $answers
     * @param array<string, mixed>       $context
     *
     * @throws FeedbackUnavailable
     * @throws ValidationFailed
     */
    public function declare(RequesterIdentity $requester, string $type, string $title, array $answers, array $context): TicketSummary
    {
        $data = $this->request('POST', '/api/v1/tickets', ['json' => [
            'requester' => [
                'email' => $requester->email,
                'displayName' => $requester->displayName,
                'locale' => $requester->locale,
                'external' => $requester->external,
                'roles' => $requester->roles,
            ],
            'type' => $type,
            'title' => $title,
            'answers' => $answers,
            'context' => $context,
        ]]);

        return $this->summary($data);
    }

    /**
     * @return list<TicketSummary> the requester's tickets, newest first
     *
     * @throws FeedbackUnavailable
     */
    public function list(string $email): array
    {
        $tickets = [];
        foreach ($this->request('GET', '/api/v1/tickets', ['headers' => $this->requesterHeader($email)]) as $ticket) {
            if (!\is_array($ticket)) {
                throw new FeedbackUnavailable('The Feedback application sent an unexpected list of tickets.');
            }
            $tickets[] = $this->summary($ticket);
        }

        return $tickets;
    }

    /**
     * @throws FeedbackUnavailable
     * @throws TicketNotFound
     */
    public function show(string $reference, string $email): TicketDetail
    {
        $data = $this->request('GET', $this->ticketPath($reference), ['headers' => $this->requesterHeader($email)], true);

        try {
            return TicketDetail::fromArray($data);
        } catch (\UnexpectedValueException|\DateMalformedStringException $e) {
            throw new FeedbackUnavailable('The Feedback application sent an unexpected ticket.', 0, $e);
        }
    }

    /**
     * @throws FeedbackUnavailable
     * @throws TicketNotFound
     * @throws ValidationFailed
     */
    public function comment(string $reference, string $email, string $body): void
    {
        $this->request('POST', $this->ticketPath($reference).'/comments', [
            'headers' => $this->requesterHeader($email),
            'json' => ['body' => $body],
        ], true);
    }

    /**
     * @throws FeedbackUnavailable
     * @throws TicketNotFound
     * @throws ValidationFailed
     */
    public function attach(string $reference, string $email, UploadedFile $file): void
    {
        $form = new FormDataPart(['file' => DataPart::fromPath($file->getPathname(), $file->getClientOriginalName(), $file->getMimeType())]);

        $this->request('POST', $this->ticketPath($reference).'/attachments', [
            'headers' => ['Content-Type' => $form->getPreparedHeaders()->get('Content-Type')?->getBodyAsString() ?? 'multipart/form-data'] + $this->requesterHeader($email),
            'body' => $form->bodyToString(),
            'max_duration' => self::MAX_DURATION_ATTACHMENT,
        ], true);
    }

    /**
     * @param array{headers?: array<int|string, string>, json?: array<mixed>, body?: string, max_duration?: float} $options
     *
     * @return array<mixed>
     */
    private function request(string $method, string $path, array $options, bool $addressesTicket = false): array
    {
        if (null === $this->dsn) {
            throw new FeedbackUnavailable('The Feedback DSN is not configured.');
        }

        $options['timeout'] = self::TIMEOUT;
        $options['max_duration'] ??= self::MAX_DURATION;
        // The API never redirects; following one would carry the token elsewhere for nothing.
        $options['max_redirects'] = 0;
        $options['auth_bearer'] = $this->dsn->token;
        $options['headers'] = ['Accept' => 'application/json', ...$options['headers'] ?? []];

        try {
            $response = $this->httpClient->request($method, $this->dsn->baseUrl.$path, $options);

            return $this->decode($response, $addressesTicket);
        } catch (ExceptionInterface $e) {
            throw new FeedbackUnavailable('The Feedback application cannot be reached: '.$e->getMessage(), 0, $e);
        }
    }

    /**
     * @return array<mixed>
     */
    private function decode(ResponseInterface $response, bool $addressesTicket): array
    {
        $status = $response->getStatusCode();

        if ($status >= 200 && $status < 300) {
            return '' === $response->getContent(false) ? [] : $response->toArray(false);
        }

        if (404 === $status && $addressesTicket) {
            throw new TicketNotFound('Ticket not found.');
        }

        if (401 === $status || 403 === $status) {
            $this->warnRejectedCredentials($status);
        }

        if (422 === $status) {
            $errors = [];
            $body = $response->toArray(false)['errors'] ?? [];
            foreach (\is_array($body) ? $body : [] as $field => $message) {
                $errors[(string) $field] = \is_string($message) ? $message : implode(' ', array_filter((array) $message, \is_string(...)));
            }

            throw new ValidationFailed($errors);
        }

        throw new FeedbackUnavailable(\sprintf('The Feedback application answered HTTP %d.', $status));
    }

    /**
     * Otherwise a wrong or revoked DSN would only show as users' "Feedback is not responding". Never the DSN,
     * the token or the request headers.
     */
    private function warnRejectedCredentials(int $status): void
    {
        if ($this->credentialsWarned) {
            return;
        }
        $this->credentialsWarned = true;

        $this->logger?->warning(\sprintf('The Feedback application refused the token of the widget (HTTP %d): FEEDBACK_DSN is wrong, or its token was rotated or revoked.', $status));
    }

    /**
     * @param array<mixed> $data
     */
    private function summary(array $data): TicketSummary
    {
        try {
            return TicketSummary::fromArray($data);
        } catch (\UnexpectedValueException|\DateMalformedStringException $e) {
            throw new FeedbackUnavailable('The Feedback application sent an unexpected ticket.', 0, $e);
        }
    }

    /**
     * @return array<string, string>
     */
    private function requesterHeader(string $email): array
    {
        return ['X-Feedback-Requester' => $email];
    }

    private function ticketPath(string $reference): string
    {
        return '/api/v1/tickets/'.rawurlencode($reference);
    }
}
