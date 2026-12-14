<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Feedback\Client;

final readonly class TicketSummary
{
    public function __construct(
        public string $reference,
        public string $type,
        public string $title,
        public string $state,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $updatedAt,
    ) {
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            self::string($data, 'reference'),
            self::string($data, 'type'),
            self::string($data, 'title'),
            self::string($data, 'state'),
            new \DateTimeImmutable(self::string($data, 'createdAt')),
            new \DateTimeImmutable(self::string($data, 'updatedAt')),
        );
    }

    /**
     * @param array<mixed> $data
     */
    private static function string(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (!\is_string($value)) {
            throw new \UnexpectedValueException(\sprintf('Missing "%s" in the ticket.', $key));
        }

        return $value;
    }
}
