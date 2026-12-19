<?php

declare(strict_types=1);

namespace App\Debts\Application;

use App\Connects\Application\Api\ConnectAccess;
use App\Debts\Domain\Debt;
use App\Debts\Domain\DebtParticipant;
use App\Transfers\Application\Api\AutomaticShares;
use DateTimeImmutable;

final readonly class DebtLedger
{
    public function __construct(private ConnectAccess $connects, private AutomaticShares $shares)
    {
    }

    public function record(Debt $debt, DateTimeImmutable $now, ?Debt $previous = null): void
    {
        $people = self::connectedPeople($debt);
        $known = null === $previous ? [] : array_fill_keys(self::connectedPeople($previous), true);
        sort($people, SORT_STRING);
        foreach ($people as $index => $first) {
            foreach (array_slice($people, $index + 1) as $second) {
                if (!isset($known[$first], $known[$second])) {
                    $this->connects->ensurePair($first, $second);
                }
            }
        }
        $this->allocate($debt, $now);
    }

    public function allocate(Debt $debt, DateTimeImmutable $now): void
    {
        $participants = [];
        foreach ($debt->currentParticipants() as $participant) {
            $participants[] = ['participantId' => $participant->id, 'userId' => $participant->userId, 'amount' => $debt->shareFor($participant)];
        }
        $this->shares->allocate($debt->id, $debt->contributions(), $participants, $now, $debt->totalAmount->currency);
    }

    /** @return list<string> */
    private static function connectedPeople(Debt $debt): array
    {
        // An explicit payer outside the split may receive a payment from any debtor.
        return null !== $debt->payers ? $debt->people() : array_map(static fn (DebtParticipant $p): string => $p->userId, $debt->currentParticipants());
    }
}
