<?php

namespace App\Services;

use App\Domain\Services\Contracts\OwnerResolverInterface;
use App\Models\Category;
use App\Models\ExchangeRate;
use App\Models\Income;
use App\Models\Transaction;
use App\Services\Concerns\ResolvesExchangeRate;

class FinancialSummaryService
{
    use ResolvesExchangeRate;

    public const DEPRECIATION_CATEGORY_CODE = 'C045';

    public const DEBT_PAYMENT_CATEGORY_CODES = [
        'C009',
        'C010',
        'C027',
        'C038',
        'C039',
        'C044',
        'C046',
    ];

    public function __construct(
        private readonly OwnerResolverInterface $owner,
    ) {}

    /**
     * Build financial summary for a period.
     *
     * Total Recorded Disbursements (Gasto Total): sum of every expense category
     * total for the month, including debt/credit-card payment categories.
     *
     * Net Operating Expenses (Gasto Real): Total Recorded Disbursements
     * minus debt PRINCIPAL payments minus depreciation (C045)
     * minus complementary cash spends marked as paying a debt.
     * Debt INTEREST remains included.
     *
     * @return array{
     *     period: string,
     *     total_income_cad: float,
     *     total_recorded_disbursements_cad: float,
     *     net_operating_expenses_cad: float,
     *     net_cad: float,
     *     debt_principal_excluded_cad: float,
     *     depreciation_excluded_cad: float,
     *     debt_interest_included_cad: float,
     *     debt_payments_excluded_cad: float,
     *     income_lines: list<array{
     *         id: int,
     *         description: string,
     *         line_number: int,
     *         amount_cad: float,
     *         amount_usd: float,
     *         amount_cop: float,
     *         total_cad_equivalent: float
     *     }>,
     *     category_totals: list<array{
     *         category_id: int,
     *         category_code: string,
     *         category_name: string,
     *         is_debt_category: bool,
     *         is_income_category: bool,
     *         is_depreciation: bool,
     *         total_cad: float,
     *         principal_cad: float,
     *         interest_cad: float,
     *         other_cad: float
     *     }>
     * }
     *
     * @param  ExchangeRate|null  $exchangeRate  Rate to convert with. When omitted, the period's own assignment is used.
     */
    public function getSummary(string $period, ?ExchangeRate $exchangeRate = null): array
    {
        if (func_num_args() < 2) {
            $exchangeRate = $this->resolveExchangeRate($period);
        }
        $incomeLines = $this->buildIncomeLines($period, $exchangeRate);
        $totalIncome = 0.0;
        foreach ($incomeLines as $line) {
            $totalIncome += $line['total_cad_equivalent'];
        }
        $totalIncome = round($totalIncome, 2);

        $userId = $this->owner->id();
        // Resolve hardcoded C045 / debt codes within the authenticated owner's categories.
        $specialCategoryIdsByCode = Category::query()
            ->forUser($userId)
            ->whereIn('code', array_merge(
                [self::DEPRECIATION_CATEGORY_CODE],
                self::DEBT_PAYMENT_CATEGORY_CODES
            ))
            ->pluck('id', 'code');
        $depreciationCategoryId = $specialCategoryIdsByCode->get(self::DEPRECIATION_CATEGORY_CODE);

        // Do not pre-seed categories. Build category_totals only from transactions.
        $transactions = Transaction::query()
            ->forUser($userId)
            ->forPeriod($period)
            ->with('category')
            ->get();

        $totalsByCategory = [];
        $debtPayments = 0.0;

        foreach ($transactions as $transaction) {
            $categoryId = (int) $transaction->category_id;

            if (! isset($totalsByCategory[$categoryId])) {
                $category = $transaction->category;
                if ($category === null) {
                    continue;
                }

                $totalsByCategory[$categoryId] = [
                    'category_id' => $category->id,
                    'category_code' => $category->code,
                    'category_name' => $category->name,
                    'is_debt_category' => (bool) $category->is_debt_category,
                    'is_income_category' => (bool) $category->is_income_category,
                    'is_depreciation' => $depreciationCategoryId !== null
                        && $category->id === (int) $depreciationCategoryId,
                    'total_cad' => 0.0,
                    'principal_cad' => 0.0,
                    'interest_cad' => 0.0,
                    'no_account_credit_cad' => 0.0,
                    'other_cad' => 0.0,
                ];
            }

            $cadEquivalent = $this->transactionCadEquivalent($transaction, $exchangeRate);
            $totalsByCategory[$categoryId]['total_cad'] += $cadEquivalent;

            if ($transaction->debt_component === 'principal') {
                $totalsByCategory[$categoryId]['principal_cad'] += $cadEquivalent;
            } elseif ($transaction->debt_component === 'interest') {
                $totalsByCategory[$categoryId]['interest_cad'] += $cadEquivalent;
            } elseif ($transaction->is_credit && $transaction->account === null) {
                $totalsByCategory[$categoryId]['no_account_credit_cad'] += $cadEquivalent;
            } else {
                $totalsByCategory[$categoryId]['other_cad'] += $cadEquivalent;
            }

            if (
                $transaction->is_debt_payment
                && $transaction->debt_component !== 'principal'
                && empty($totalsByCategory[$categoryId]['is_income_category'])
            ) {
                $debtPayments += $cadEquivalent;
            }
        }

        $categoryTotals = [];
        $totalRecordedDisbursements = 0.0;
        $debtPrincipal = 0.0;
        $depreciation = 0.0;
        $debtInterest = 0.0;

        $noAccountCredit = 0.0;

        foreach ($totalsByCategory as $row) {
            $row['total_cad'] = round($row['total_cad'], 2);
            $row['principal_cad'] = round($row['principal_cad'], 2);
            $row['interest_cad'] = round($row['interest_cad'], 2);
            $row['no_account_credit_cad'] = round($row['no_account_credit_cad'], 2);
            $row['other_cad'] = round($row['other_cad'], 2);

            if (! empty($row['is_income_category'])) {
                $categoryTotals[] = $row;

                continue;
            }

            $totalRecordedDisbursements += $row['total_cad'];
            $debtPrincipal += $row['principal_cad'];
            $debtInterest += $row['interest_cad'];
            $noAccountCredit += $row['no_account_credit_cad'];

            if ($row['is_depreciation']) {
                $depreciation += $row['total_cad'];
            }

            $categoryTotals[] = $row;
        }

        usort(
            $categoryTotals,
            fn (array $a, array $b): int => strcmp($a['category_code'], $b['category_code'])
        );

        $netOperatingExpenses = $totalRecordedDisbursements
            - $debtPrincipal
            - $depreciation
            - $debtPayments
            - $debtInterest;
        $netOperatingExpenses = round($netOperatingExpenses, 2);

        $payload = [
            'period' => $period,
            'total_income_cad' => $totalIncome,
            'total_recorded_disbursements_cad' => round($totalRecordedDisbursements, 2),
            'net_operating_expenses_cad' => $netOperatingExpenses,
            'net_cad' => round($totalIncome - $netOperatingExpenses, 2),
            'no_account_credit_excluded_cad' => round($noAccountCredit, 2),
            'debt_principal_excluded_cad' => round($debtPrincipal, 2),
            'depreciation_excluded_cad' => round($depreciation, 2),
            'debt_interest_included_cad' => round($debtInterest, 2),
            'debt_payments_excluded_cad' => round($debtPayments, 2),
            'income_lines' => $incomeLines,
            'category_totals' => $categoryTotals,
        ];

        if ($exchangeRate === null) {
            $payload['missing_exchange_rate'] = true;
        }

        return $payload;
    }

    /**
     * @return list<array{
     *     id: int,
     *     description: string,
     *     line_number: int,
     *     amount_cad: float,
     *     amount_usd: float,
     *     amount_cop: float,
     *     total_cad_equivalent: float,
     *     source: string
     * }>
     */
    private function buildIncomeLines(string $period, ?ExchangeRate $exchangeRate): array
    {
        $lines = [];
        $userId = $this->owner->id();

        foreach (
            Income::query()
                ->forUser($userId)
                ->forPeriod($period)
                ->orderBy('line_number')
                ->orderBy('id')
                ->get() as $income
        ) {
            $lines[] = [
                'id' => (int) $income->id,
                'description' => (string) $income->description,
                'line_number' => (int) $income->line_number,
                'amount_cad' => (float) $income->amount_cad,
                'amount_usd' => (float) $income->amount_usd,
                'amount_cop' => (float) $income->amount_cop,
                'total_cad_equivalent' => round(
                    $this->incomeTotalCadEquivalent($income, $exchangeRate),
                    2
                ),
                'source' => 'income_line',
            ];
        }

        $nextLineNumber = count($lines) + 1;

        $incomeTransactions = Transaction::query()
            ->forUser($userId)
            ->income()
            ->with(['category', 'account'])
            ->where('period', $period)
            ->orderBy('date')
            ->orderBy('id')
            ->get();

        foreach ($incomeTransactions as $transaction) {
            $categoryName = $transaction->category?->name ?? 'Income';
            $accountName = $transaction->account?->name;
            $comments = trim((string) ($transaction->comments ?? ''));
            $description = $comments !== ''
                ? $comments
                : ($accountName
                    ? $categoryName.' via '.$accountName
                    : $categoryName);

            $lines[] = [
                'id' => (int) $transaction->id,
                'description' => $description,
                'line_number' => $nextLineNumber++,
                'amount_cad' => (float) ($transaction->amount_cad ?? 0),
                'amount_usd' => (float) ($transaction->amount_usd ?? 0),
                'amount_cop' => (float) ($transaction->amount_cop ?? 0),
                'total_cad_equivalent' => round(
                    $this->transactionCadEquivalent($transaction, $exchangeRate),
                    2
                ),
                'source' => 'transaction',
            ];
        }

        return $lines;
    }

    private function transactionCadEquivalent(Transaction $transaction, ?ExchangeRate $exchangeRate): float
    {
        $cadEquivalent = 0.0;

        if ($transaction->amount_cad !== null && (float) $transaction->amount_cad != 0) {
            $cadEquivalent += (float) $transaction->amount_cad;
        }

        if ($exchangeRate === null) {
            return $cadEquivalent;
        }

        if ($transaction->amount_usd !== null && (float) $transaction->amount_usd != 0) {
            $cadEquivalent += $exchangeRate->usdToCad((float) $transaction->amount_usd);
        }

        if ($transaction->amount_cop !== null && (float) $transaction->amount_cop != 0) {
            $cadEquivalent += $exchangeRate->copToCad((float) $transaction->amount_cop);
        }

        return $cadEquivalent;
    }

    private function incomeTotalCadEquivalent(Income $income, ?ExchangeRate $exchangeRate): float
    {
        if ($exchangeRate === null) {
            return (float) $income->amount_cad;
        }

        return $income->getTotalCadEquivalent($exchangeRate);
    }
}
