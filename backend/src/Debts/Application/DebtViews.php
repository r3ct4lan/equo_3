<?php

declare(strict_types=1);

namespace App\Debts\Application;

use App\Connects\Application\Api\ConnectAccess;
use App\Currency\Application\Api\ExchangeMarket;
use App\Debts\Application\Port\ReceiptStorage;
use App\Debts\Domain\Debt;
use App\IdentityAccess\Application\Api\AccountAccess;
use App\IdentityAccess\Application\Api\Error\ApplicationFailure;
use App\IdentityAccess\Application\Api\Error\ApplicationFailureCode;
use App\Transfers\Application\Api\AutomaticShares;
use DateTimeImmutable;
use DateTimeZone;

final readonly class DebtViews
{
    public function __construct(private AccountAccess $accounts, private AutomaticShares $shares, private ConnectAccess $connects, private ExchangeMarket $market, private ReceiptStorage $receipts)
    {
    }

    /** @return array{id:string,name:string,isActive:bool} */
    public function user(string $id): array
    {
        $a = $this->accounts->find($id);
        if (null === $a) {
            throw new ApplicationFailure(ApplicationFailureCode::DebtNotAvailable);
        }

        return ['id' => $a->id, 'name' => $a->name, 'isActive' => $a->isActive];
    }

    /** @return array<string,mixed> */
    public function detail(Debt $debt, string $viewerId, bool $includeParticipantConnects = true): array
    {
        if (!$debt->accessibleTo($viewerId)) {
            throw new ApplicationFailure(ApplicationFailureCode::DebtNotAvailable);
        }
        $payer = $this->user($debt->payerId);
        $author = $this->user($debt->createdById);
        $canEdit = $viewerId === $debt->createdById && !$debt->isDeleted && $author['isActive'] && (count($debt->contributions()) > 1 || $payer['isActive']);
        $shares = [];
        $additional = [];
        $remaining = [];
        $transfers = [];
        if (null === $debt->payers) {
            $shares = $includeParticipantConnects ? $this->shares->forDebt($debt->id) : [];
        } else {
            $additional['payers'] = [];
            foreach ($debt->payers as $userId => $amount) {
                $additional['payers'][] = [
                    'user' => $userId === $debt->payerId ? $payer : $this->user($userId),
                    'amount' => $amount,
                    'connectId' => $includeParticipantConnects && $userId !== $viewerId ? $this->connects->findPairId($viewerId, $userId) : null,
                ];
            }
            if ($includeParticipantConnects) {
                $additional['obligations'] = [];
                foreach ($this->shares->obligations($debt->id) as $pair) {
                    $debtor = $pair['debtorId'];
                    if ($viewerId !== $debtor && $viewerId !== $pair['creditorId']) {
                        $pair = [...$pair, 'transferId' => null, 'connectId' => null];
                    }
                    $remaining[$debtor] = ($remaining[$debtor] ?? 0) + $pair['remainingAmount'];
                    $transfers[$debtor][] = $pair['transferId'];
                    $additional['obligations'][] = $pair;
                }
            }
        }
        $money = $debt->totalAmount;
        $viewerCurrency = $this->accounts->find($viewerId)->currency ?? 'EUR';
        $convert = fn (int $amount): ?int => $this->market->cardEquivalent($amount, $money->currency, $viewerCurrency, $money->manualRate, $money->rateCurrency, true);
        $participants = [];
        foreach ($debt->currentParticipants() as $p) {
            $participants[] = ['debtParticipantId' => $p->id, 'user' => $this->user($p->userId), 'isPayer' => isset($debt->contributions()[$p->userId]), 'isAuthor' => $p->userId === $debt->createdById, 'shareAmount' => $debt->shareFor($p), 'remainingAmount' => $shares[$p->id]['remaining'] ?? $remaining[$p->userId] ?? null, 'equivalentAmount' => $convert($debt->shareFor($p)), 'transferId' => $shares[$p->id]['id'] ?? (1 === count($transfers[$p->userId] ?? []) ? $transfers[$p->userId][0] : null), 'connectId' => $includeParticipantConnects ? $this->connects->findPairId($viewerId, $p->userId) : null];
        }

        $receipt = $includeParticipantConnects ? $this->receipts->saved($debt->id) : null;
        if (null !== $receipt) {
            $receipt['photos'] = $this->receipts->photoNumbers($debt->id);
            if (!$canEdit) {
                foreach ($receipt['lines'] as &$line) {
                    if (isset($line['method'])) {
                        $line['assignments'] = array_fill_keys(array_keys($line['assignments']), null);
                        unset($line['method']);
                    }
                }
                unset($line);
                if (isset($receipt['remainderMethod'])) {
                    $receipt['remainder'] = array_fill_keys(array_keys($receipt['remainder']), null);
                    unset($receipt['remainderMethod']);
                }
            }
        }

        return [...$additional, ...($canEdit && $includeParticipantConnects && null !== $debt->split ? ['split' => $debt->split] : []), ...(null === $receipt ? [] : ['receipt' => $receipt]), 'id' => $debt->id, 'title' => $debt->title, 'description' => $debt->description, 'viewerCurrency' => $viewerCurrency, 'equivalentAmount' => $convert($money->minorUnits), 'currency' => $money->currency, 'manualRate' => $debt->totalAmount->manualRate, 'rateCurrency' => $debt->totalAmount->rateCurrency, 'totalAmount' => $debt->totalAmount->minorUnits, 'payer' => $payer, 'createdBy' => $author, 'includePayerInSplit' => $debt->includePayerInSplit(), 'participantCount' => count($participants), 'shareAmount' => $debt->uniformShare(), 'participants' => $participants, 'isDeleted' => $debt->isDeleted, 'canEdit' => $canEdit, 'canDelete' => $canEdit, 'version' => $debt->version, 'createdAt' => self::date($debt->createdAt)];
    }

    public static function date(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
