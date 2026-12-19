<?php

declare(strict_types=1);

namespace App\Debts\Adapter\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'debt_payers')]
#[ORM\UniqueConstraint(name: 'uniq_debt_payers_position', columns: ['debt_id', 'position'])]
#[ORM\Index(name: 'idx_debt_payers_user', columns: ['user_id', 'debt_id'])]
class DebtPayerRecord
{
    public function __construct(
        #[ORM\Id] #[ORM\Column(name: 'debt_id', type: Types::GUID)] public readonly string $debtId,
        #[ORM\Id] #[ORM\Column(name: 'user_id', type: Types::GUID)] public readonly string $userId,
        #[ORM\Column(type: Types::INTEGER)] public readonly int $position,
        #[ORM\Column(type: Types::INTEGER)] public readonly int $amount,
    ) {
    }
}
