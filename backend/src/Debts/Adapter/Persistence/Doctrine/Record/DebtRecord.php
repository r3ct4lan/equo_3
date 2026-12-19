<?php

declare(strict_types=1);

namespace App\Debts\Adapter\Persistence\Doctrine\Record;

use App\Debts\Domain\Debt;
use App\Debts\Domain\DebtParticipant;
use App\Debts\Domain\Money;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'debt')]
#[ORM\Index(name: 'idx_debt_author', columns: ['created_by_id', 'is_deleted', 'created_at', 'id'])]
#[ORM\Index(name: 'idx_debt_payer', columns: ['payer_id', 'is_deleted', 'created_at', 'id'])]
#[ORM\Index(name: 'idx_debt_deleted', columns: ['is_deleted'])]
class DebtRecord
{
    public function __construct(
        #[ORM\Id] #[ORM\Column(name: 'id', type: Types::GUID)] private string $id,
        #[ORM\Column(name: 'title', type: Types::TEXT)] private string $title,
        #[ORM\Column(name: 'description', type: Types::TEXT, nullable: true)] private ?string $description,
        #[ORM\Column(name: 'total_amount', type: Types::INTEGER)] private int $totalAmount,
        #[ORM\Column(name: 'payer_id', type: Types::GUID)] private string $payerId,
        #[ORM\Column(name: 'created_by_id', type: Types::GUID)] private string $createdById,
        #[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)] private DateTimeImmutable $createdAt,
        #[ORM\Column(name: 'is_deleted', type: Types::BOOLEAN, options: ['default' => false])] private bool $isDeleted = false,
        #[ORM\Column(name: 'version', type: Types::INTEGER, options: ['default' => 1])] private int $version = 1,
        #[ORM\Column(name: 'hidden_by_merge', type: Types::BOOLEAN, options: ['default' => false])] private bool $hiddenByMerge = false,
        #[ORM\Column(length: 3, options: ['default' => 'EUR'])] private string $currency = 'EUR',
        #[ORM\Column(name: 'manual_rate', type: Types::TEXT, nullable: true)] private ?string $manualRate = null,
        #[ORM\Column(name: 'rate_currency', length: 3, nullable: true)] private ?string $rateCurrency = null,
        /** @var array{method:string,values:array<string,int>}|null */
        #[ORM\Column(type: Types::JSONB, nullable: true)] private ?array $split = null,
    ) {
    }

    /** @param list<DebtParticipant> $participants
     * @param array<string,int>|null $payers
     */
    public function toDomain(array $participants, ?array $payers = null): Debt
    {
        return new Debt($this->id, $this->title, $this->description, new Money($this->totalAmount, $this->currency, $this->manualRate, $this->rateCurrency), $this->payerId, $this->createdById, $this->createdAt, $participants, $this->isDeleted, $this->version, $this->split, $payers);
    }
}
