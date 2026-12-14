<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Feedback\Controller;

use Enabel\Feedback\Client\FeedbackClient;
use Enabel\Feedback\Client\FeedbackUnavailable;
use Enabel\Feedback\Client\TicketDetail;
use Enabel\Feedback\Client\TicketNotFound;
use Enabel\Feedback\Client\TicketSummary;
use Enabel\Feedback\Client\ValidationFailed;
use Enabel\Feedback\Context\ContextCollector;
use Enabel\Feedback\Identity\RequesterIdentity;
use Enabel\Feedback\Identity\RequesterResolverInterface;
use Enabel\Feedback\Identity\RequesterUser;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Same-origin JSON endpoints called by the browser widget. They add the identity of the logged-in
 * user and the server-side context, then relay to the Feedback application. The identity never
 * comes from the request, and nothing the Feedback application answers on failure reaches the browser.
 */
final readonly class WidgetController
{
    public const string CSRF_TOKEN_ID = 'enabel_feedback';

    public function __construct(
        private FeedbackClient $client,
        private RequesterResolverInterface $requesterResolver,
        private ContextCollector $contextCollector,
        private RequesterUser $requesterUser,
        private ?CsrfTokenManagerInterface $csrfTokenManager = null,
    ) {
    }

    public function declare(Request $request): JsonResponse
    {
        return $this->relay($request, function (RequesterIdentity $requester) use ($request): JsonResponse {
            $body = $this->jsonBody($request);

            $summary = $this->client->declare(
                $requester,
                $this->string($body['type'] ?? null),
                $this->string($body['title'] ?? null),
                $this->answers($body['answers'] ?? null),
                $this->contextCollector->collect($request, $body),
            );

            return new JsonResponse($this->summary($summary), 201);
        });
    }

    public function list(Request $request): JsonResponse
    {
        return $this->relay($request, fn (RequesterIdentity $requester): JsonResponse => new JsonResponse(
            array_map($this->summary(...), $this->client->list($requester->email)),
        ));
    }

    public function show(Request $request, string $reference): JsonResponse
    {
        return $this->relay($request, fn (RequesterIdentity $requester): JsonResponse => new JsonResponse(
            $this->detail($this->client->show($reference, $requester->email)),
        ));
    }

    public function comment(Request $request, string $reference): JsonResponse
    {
        return $this->relay($request, function (RequesterIdentity $requester) use ($request, $reference): JsonResponse {
            $this->client->comment($reference, $requester->email, $this->string($this->jsonBody($request)['body'] ?? null));

            return new JsonResponse(['status' => 'created'], 201);
        });
    }

    public function attach(Request $request, string $reference): JsonResponse
    {
        return $this->relay($request, function (RequesterIdentity $requester) use ($request, $reference): JsonResponse {
            $file = $request->files->get('file');
            // Above the host's upload_max_filesize PHP keeps no content: the widget says the file is too large.
            if ($file instanceof UploadedFile && \in_array($file->getError(), [\UPLOAD_ERR_INI_SIZE, \UPLOAD_ERR_FORM_SIZE], true)) {
                return $this->error('file_too_large', 413);
            }
            // Above post_max_size PHP drops the whole body: no file at all reaches the application.
            if (null === $file && $request->server->getInt('CONTENT_LENGTH') > UploadedFile::getMaxFilesize()) {
                return $this->error('file_too_large', 413);
            }
            // Partial upload, no temporary directory, disk full: the host could not receive the file.
            if ($file instanceof UploadedFile && !$file->isValid()) {
                return $this->error('upload_failed', 400);
            }
            if (!$file instanceof UploadedFile) {
                throw new ValidationFailed(['file' => 'required']);
            }

            $this->client->attach($reference, $requester->email, $file);

            return new JsonResponse(['status' => 'created'], 201);
        });
    }

    /**
     * @param callable(RequesterIdentity): JsonResponse $action
     */
    private function relay(Request $request, callable $action): JsonResponse
    {
        // Without SecurityBundle or CSRF protection in the host, the widget is off rather than broken.
        if (!$this->client->isEnabled() || !$this->requesterUser->isAvailable() || null === $this->csrfTokenManager) {
            return $this->error('not_found', 404);
        }

        // Under switch_user, the original user: the person at the keyboard.
        $user = $this->requesterUser->get();
        if (null === $user) {
            return $this->error('unauthenticated', 401);
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken(self::CSRF_TOKEN_ID, (string) $request->headers->get('X-CSRF-Token')))) {
            return $this->error('invalid_csrf_token', 403);
        }

        try {
            return $action($this->requesterResolver->resolve($user));
        } catch (ValidationFailed $e) {
            return new JsonResponse(['errors' => $e->errors], 422);
        } catch (TicketNotFound) {
            return $this->error('not_found', 404);
        } catch (FeedbackUnavailable) {
            return $this->error('unavailable', 503);
        } catch (\JsonException) {
            return $this->error('invalid_request', 400);
        }
    }

    /**
     * @return array<string, mixed>
     *
     * @throws \JsonException
     */
    private function jsonBody(Request $request): array
    {
        $body = json_decode($request->getContent(), true, 16, \JSON_THROW_ON_ERROR);
        if (!\is_array($body)) {
            throw new \JsonException('The body must be a JSON object.');
        }

        return array_filter($body, \is_string(...), \ARRAY_FILTER_USE_KEY);
    }

    private function string(mixed $value): string
    {
        return \is_string($value) ? $value : '';
    }

    /**
     * @return array<string, string|null>
     */
    private function answers(mixed $value): array
    {
        $answers = [];
        foreach (\is_array($value) ? $value : [] as $key => $answer) {
            if (null === $answer || \is_string($answer)) {
                $answers[(string) $key] = $answer;
            }
        }

        return $answers;
    }

    /**
     * @return array<string, string>
     */
    private function summary(TicketSummary $ticket): array
    {
        return [
            'reference' => $ticket->reference,
            'type' => $ticket->type,
            'title' => $ticket->title,
            'state' => $ticket->state,
            'createdAt' => $ticket->createdAt->format(\DATE_ATOM),
            'updatedAt' => $ticket->updatedAt->format(\DATE_ATOM),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(TicketDetail $ticket): array
    {
        return $this->summary($ticket->summary) + [
            'answers' => $ticket->answers,
            'timeline' => $ticket->timeline,
        ];
    }

    private function error(string $code, int $status): JsonResponse
    {
        return new JsonResponse(['error' => $code], $status);
    }
}
