<?php

declare(strict_types=1);

namespace App\Debts\Application\Port;

interface DebtPeopleSearchPort
{
    /**
     * @param list<string> $ids
     *
     * @return list<array{id:string,name:string,isActive:bool,isGuest:bool,email:?string,sortName:string}>
     */
    public function search(string $viewerId, string $query, ?string $debtId, ?string $afterName, ?string $afterId, array $ids): array;
}
