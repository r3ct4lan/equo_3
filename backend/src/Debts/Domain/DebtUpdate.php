<?php

declare(strict_types=1);

namespace App\Debts\Domain;

use InvalidArgumentException;

final readonly class DebtUpdate
{
    public string $title;

    /** @param list<string> $participantIds
     * @param array<string,int>|null                             $amounts
     * @param array{method:string,values:array<string,int>}|null $split
     */
    public function __construct(string $title, public ?string $description, public Money $totalAmount, public array $participantIds, public bool $includePayerInSplit, public ?array $amounts = null, public bool $receiptChanged = false, public ?array $split = null)
    {
        if ('' === trim($title)) {
            throw new InvalidArgumentException('Debt title is required.');
        }
        $this->title = trim($title);
    }
}
