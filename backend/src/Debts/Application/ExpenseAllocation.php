<?php

declare(strict_types=1);

namespace App\Debts\Application;

use App\Debts\Domain\ExpenseSplit;
use App\IdentityAccess\Application\Api\Error\ApplicationFailure;
use App\IdentityAccess\Application\Api\Error\ApplicationFailureCode;
use InvalidArgumentException;

/** @phpstan-type Split array{method:string, values:array<string,int>} */
final readonly class ExpenseAllocation
{
    public function __construct(private ExpenseSplit $calculator)
    {
    }

    /** @param array<mixed> $input
     * @return Split|null
     */
    public static function normalize(array $input): ?array
    {
        $method = $input['method'] ?? null;
        if ('equal' === $method && ['method' => 'equal'] === $input) {
            return null;
        }
        $values = $input['values'] ?? null;
        if (!is_string($method) || !is_array($values) || 2 !== count($input)) {
            throw new ApplicationFailure(ApplicationFailureCode::ValidationError);
        }
        $normalized = [];
        foreach ($values as $id => $value) {
            if (!is_string($id) || !CreateDebtCommand::isUuid($id) || !is_int($value) || $value < 0 || $value > 9007199254740991 || isset($normalized[strtolower($id)])) {
                throw new ApplicationFailure(ApplicationFailureCode::ValidationError);
            }
            $normalized[strtolower($id)] = $value;
        }
        ksort($normalized, SORT_STRING);

        return ['method' => $method, 'values' => $normalized];
    }

    /** @param Split $split
     * @param list<string> $users
     *
     * @return array<string,int>
     */
    public function shares(array $split, int $total, array $users): array
    {
        $selected = array_fill_keys($users, true);
        if (array_diff_key($split['values'], $selected) || array_diff_key($selected, $split['values'])) {
            throw new ApplicationFailure(ApplicationFailureCode::InvalidParticipant);
        }
        try {
            return $this->calculator->calculate($total, $split['method'], $split['values']);
        } catch (InvalidArgumentException) {
            throw new ApplicationFailure(ApplicationFailureCode::ValidationError);
        }
    }

    /** @param Split $split
     * @param list<string> $users
     *
     * @return Split
     */
    public static function retain(array $split, array $users): array
    {
        $split['values'] = array_intersect_key($split['values'], array_fill_keys($users, true));

        return $split;
    }
}
