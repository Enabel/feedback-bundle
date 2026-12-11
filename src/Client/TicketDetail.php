<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Feedback\Client;

final readonly class TicketDetail
{
    /**
     * @param array<string, string|null> $answers
     * @param list<array<string, mixed>> $timeline comments ("kind" => "comment") and state changes ("kind" => "state"), oldest first
     */
    public function __construct(
        public TicketSummary $summary,
        public array $answers,
        public array $timeline,
    ) {
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        /** @var array<string, string|null> $answers */
        $answers = \is_array($data['answers'] ?? null) ? $data['answers'] : [];
        /** @var list<array<string, mixed>> $timeline */
        $timeline = \is_array($data['timeline'] ?? null) ? array_values($data['timeline']) : [];

        return new self(TicketSummary::fromArray($data), $answers, $timeline);
    }
}
