<?php

declare(strict_types=1);

namespace App\Transfers\Application\Api;

use DateTimeImmutable;

interface AutomaticShares
{
    /**
     * @param array<string,int>                                          $contributions
     * @param list<array{participantId:string,userId:string,amount:int}> $participants
     */
    public function allocate(string $debtId, array $contributions, array $participants, DateTimeImmutable $now, string $currency): void;

    /** @return list<array{transferId:string,creditorId:string,debtorId:string,connectId:string,amount:int,remainingAmount:int}> */
    public function obligations(string $debtId): array;

    public function removeForDebt(string $debtId): void;

    /** @return array<string,array{id:string,remaining:int}> Participant ID to share */
    public function forDebt(string $debtId): array;
}
