<?php

namespace App\Services;

use App\Domain\Collections\TransactionCollection;
use App\Domain\Entities\TransactionEntity;
use App\Domain\Services\Contracts\OwnerResolverInterface;
use App\Domain\Services\Contracts\TransactionServiceInterface;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class TransactionService implements TransactionServiceInterface
{
    public const ALLOWED_PER_PAGE = [25, 50, 100];

    public const DEFAULT_PER_PAGE = 50;

    public const ALLOWED_SORT_BY = ['date', 'amount', 'category'];

    public const DEFAULT_SORT_BY = 'date';

    public const DEFAULT_SORT_DIR = 'desc';

    public function __construct(
        private readonly OwnerResolverInterface $owner,
    ) {}

    /**
     * Get all transactions with optional filtering.
     *
     * @param  array{period?: string, category_id?: int|string, category?: string, account_id?: int|string, currency?: string, is_recurring?: bool|string, search?: mixed, sort_by?: string, sort_dir?: string}  $filters
     * @return TransactionEntity[]
     */
    public function getAll(array $filters = []): array
    {
        $query = $this->buildFilteredQuery($filters);

        if ($query === null) {
            return [];
        }

        $this->applySorting($query, $filters);

        $transactions = $query->get();

        return $transactions->map(function (Transaction $transaction) {
            return $this->toEntity($transaction);
        })->toArray();
    }

    /**
     * Get a paginated page of transactions with optional filtering.
     *
     * @param  array{period?: string, category_id?: int|string, category?: string, account_id?: int|string, currency?: string, is_recurring?: bool|string, search?: mixed, sort_by?: string, sort_dir?: string}  $filters
     * @return array{data: TransactionEntity[], total: int, page: int, per_page: int, last_page: int}
     */
    public function getPaginated(array $filters = [], int $page = 1, int $perPage = self::DEFAULT_PER_PAGE): array
    {
        $page = max(1, $page);
        if (! in_array($perPage, self::ALLOWED_PER_PAGE, true)) {
            $perPage = self::DEFAULT_PER_PAGE;
        }

        $query = $this->buildFilteredQuery($filters);

        if ($query === null) {
            return [
                'data' => [],
                'total' => 0,
                'page' => $page,
                'per_page' => $perPage,
                'last_page' => 1,
            ];
        }

        $total = (clone $query)->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        if ($page > $lastPage) {
            $page = $lastPage;
        }

        $this->applySorting($query, $filters);

        $transactions = $query
            ->forPage($page, $perPage)
            ->get();

        return [
            'data' => $transactions->map(fn (Transaction $transaction) => $this->toEntity($transaction))->toArray(),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'last_page' => $lastPage,
        ];
    }

    /**
     * Apply sort_by / sort_dir from filters onto the query.
     *
     * @param  Builder<Transaction>  $query
     * @param  array{sort_by?: mixed, sort_dir?: mixed}  $filters
     */
    private function applySorting(Builder $query, array $filters): void
    {
        $sortBy = isset($filters['sort_by']) && is_string($filters['sort_by'])
            ? strtolower($filters['sort_by'])
            : self::DEFAULT_SORT_BY;

        if (! in_array($sortBy, self::ALLOWED_SORT_BY, true)) {
            $sortBy = self::DEFAULT_SORT_BY;
        }

        $sortDir = isset($filters['sort_dir']) && is_string($filters['sort_dir'])
            ? strtolower($filters['sort_dir'])
            : self::DEFAULT_SORT_DIR;

        if (! in_array($sortDir, ['asc', 'desc'], true)) {
            $sortDir = self::DEFAULT_SORT_DIR;
        }

        match ($sortBy) {
            'amount' => $query->orderByRaw(
                'COALESCE(NULLIF(amount_cad, 0), NULLIF(amount_usd, 0), NULLIF(amount_cop, 0), 0) '.$sortDir
            )->orderBy('id', $sortDir),
            'category' => $query
                ->leftJoin('categories', 'transactions.category_id', '=', 'categories.id')
                ->select('transactions.*')
                ->orderBy('categories.name', $sortDir)
                ->orderBy('categories.code', $sortDir)
                ->orderBy('transactions.id', $sortDir),
            default => $query->orderBy('date', $sortDir)->orderBy('id', $sortDir),
        };
    }

    /**
     * Build a filtered transactions query, or null when filters guarantee no results.
     *
     * @param  array{period?: string, category_id?: int|string, category?: string, account_id?: int|string, currency?: string, is_recurring?: bool|string, search?: mixed}  $filters
     * @return Builder<Transaction>|null
     */
    private function buildFilteredQuery(array $filters): ?Builder
    {
        $userId = $this->owner->id();
        $query = Transaction::query()
            ->with(['category', 'account'])
            ->forUser($userId);

        if (isset($filters['period']) && $filters['period'] !== '') {
            $query->forPeriod($filters['period']);
        }

        if (isset($filters['category_id']) && $filters['category_id'] !== '') {
            $query->forCategory((int) $filters['category_id']);
        } elseif (isset($filters['category']) && $filters['category'] !== '') {
            $categoryId = Category::query()
                ->forUser($userId)
                ->where('code', $filters['category'])
                ->value('id');

            if ($categoryId === null) {
                return null;
            }

            $query->forCategory((int) $categoryId);
        }

        if (isset($filters['account_id']) && $filters['account_id'] !== '' && $filters['account_id'] !== 0) {
            $query->forAccount((int) $filters['account_id']);
        }

        if (isset($filters['currency']) && $filters['currency'] !== '') {
            $query->forCurrency(strtolower($filters['currency']));
        }

        if (isset($filters['is_recurring'])) {
            $query->where('is_recurring', filter_var($filters['is_recurring'], FILTER_VALIDATE_BOOLEAN));
        }

        if (isset($filters['search']) && is_string($filters['search']) && trim($filters['search']) !== '') {
            $search = trim($filters['search']);
            $query->where(function (Builder $builder) use ($search) {
                $builder
                    ->where('comments', 'like', '%'.$search.'%')
                    ->orWhereHas('category', function (Builder $categoryQuery) use ($search) {
                        $categoryQuery
                            ->where('code', 'like', '%'.$search.'%')
                            ->orWhere('name', 'like', '%'.$search.'%');
                    });
            });
        }

        return $query;
    }

    /**
     * Get a transaction by its ID.
     */
    public function getById(int $id): ?TransactionEntity
    {
        $transaction = Transaction::query()
            ->with(['category', 'account'])
            ->forUser($this->owner->id())
            ->find($id);

        if (! $transaction) {
            return null;
        }

        return $this->toEntity($transaction);
    }

    /**
     * Create a new transaction.
     *
     * @param  array{date: string, period: string, category_id: int, account_id?: int|null, amount_cad?: float|string|null, amount_usd?: float|string|null, amount_cop?: float|string|null, comments?: string|null, is_recurring?: bool, is_credit?: bool, is_debit?: bool, is_debt_payment?: bool, debt_component?: string|null}  $data
     */
    public function create(array $data): TransactionEntity
    {
        // Validate that only one currency is set
        $this->validateSingleCurrency($data);

        // Validate category exists
        $this->validateCategory($data['category_id']);
        $this->validateIncomeRequiresAccount($data);
        $this->validateCreditAndDebitAreExclusive($data);
        $this->validateCreditRequiresAssetAccount($data);
        $this->validateDebitRequiresLiabilityAccount($data);
        $this->validateDebtPayment($data);

        $data['is_credit'] = (bool) ($data['is_credit'] ?? false);
        $data['is_debit'] = (bool) ($data['is_debit'] ?? false);
        $data['is_debt_payment'] = (bool) ($data['is_debt_payment'] ?? false);
        $data['user_id'] = $this->owner->id();

        $transaction = Transaction::create($data);
        $transaction->load(['category', 'account']);

        return $this->toEntity($transaction);
    }

    /**
     * Update an existing transaction.
     *
     * @param  array{date?: string, period?: string, category_id?: int, account_id?: int|null, amount_cad?: float|string|null, amount_usd?: float|string|null, amount_cop?: float|string|null, comments?: string|null, is_recurring?: bool, is_credit?: bool, is_debit?: bool, is_debt_payment?: bool, debt_component?: string|null}  $data
     */
    public function update(int $id, array $data): TransactionEntity
    {
        $transaction = Transaction::query()
            ->forUser($this->owner->id())
            ->findOrFail($id);

        // Validate that only one currency is set
        $this->validateSingleCurrency($data);

        // Validate category if being updated
        if (isset($data['category_id'])) {
            $this->validateCategory($data['category_id']);
        }

        $this->validateIncomeRequiresAccount($data, $transaction);
        $candidate = $transaction->replicate();
        $candidate->forceFill(array_intersect_key($data, array_flip([
            'is_credit',
            'is_debit',
            'account_id',
        ])));
        $this->validateCreditAndDebitAreExclusiveFromTransaction($candidate);
        $this->validateCreditRequiresAssetAccountFromTransaction($candidate);
        $this->validateDebitRequiresLiabilityAccountFromTransaction($candidate);
        $this->validateDebtPayment($data, $transaction);

        if (array_key_exists('is_credit', $data)) {
            $data['is_credit'] = (bool) $data['is_credit'];
        }

        if (array_key_exists('is_debit', $data)) {
            $data['is_debit'] = (bool) $data['is_debit'];
        }

        if (array_key_exists('is_debt_payment', $data)) {
            $data['is_debt_payment'] = (bool) $data['is_debt_payment'];
        }

        $transaction->update($data);
        $transaction->load(['category', 'account']);

        return $this->toEntity($transaction);
    }

    /**
     * Delete a transaction.
     */
    public function delete(int $id): bool
    {
        $transaction = Transaction::query()
            ->forUser($this->owner->id())
            ->findOrFail($id);

        return $transaction->delete();
    }

    /**
     * Bulk-update multiple transactions.
     *
     * @param  list<int>  $ids
     * @param  array{category_id?: int, account_id?: int|null, is_recurring?: bool}  $data
     */
    public function bulkUpdate(array $ids, array $data): TransactionCollection
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $collection = new TransactionCollection;

        if ($ids === []) {
            return $collection;
        }

        $allowed = array_intersect_key($data, array_flip([
            'category_id',
            'account_id',
            'is_recurring',
        ]));

        if ($allowed === []) {
            throw new \InvalidArgumentException('No bulk-updatable fields provided');
        }

        if (isset($allowed['category_id'])) {
            $this->validateCategory((int) $allowed['category_id']);
            $this->validateBulkIncomeRequiresAccount($ids, $allowed);
        }

        $userId = $this->owner->id();

        DB::transaction(function () use ($ids, $allowed, $userId) {
            Transaction::query()
                ->forUser($userId)
                ->whereIn('id', $ids)
                ->update($allowed);
        });

        $transactions = Transaction::query()
            ->with(['category', 'account'])
            ->forUser($userId)
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->get();

        foreach ($transactions as $transaction) {
            $collection->add($this->toEntity($transaction));
        }

        return $collection;
    }

    /**
     * Duplicate an existing transaction.
     *
     * @param  array{date?: string, period?: string}  $overrides
     */
    public function duplicate(int $id, array $overrides = []): TransactionEntity
    {
        $source = Transaction::query()
            ->forUser($this->owner->id())
            ->findOrFail($id);

        $data = [
            'date' => $overrides['date'] ?? $source->date,
            'period' => $overrides['period'] ?? $source->period,
            'category_id' => $source->category_id,
            'account_id' => $source->account_id,
            'amount_cad' => $source->amount_cad,
            'amount_usd' => $source->amount_usd,
            'amount_cop' => $source->amount_cop,
            'comments' => $source->comments,
            'is_recurring' => $source->is_recurring,
            'is_credit' => (bool) $source->is_credit,
            'is_debit' => (bool) $source->is_debit,
            'is_debt_payment' => (bool) $source->is_debt_payment,
            'debt_component' => $source->debt_component,
        ];

        return $this->create($data);
    }

    /**
     * Get transactions for a specific period.
     */
    public function getForPeriod(string $period): array
    {
        return $this->getAll(['period' => $period]);
    }

    /**
     * Get transactions for a specific account and period, applying roll-forward rules.
     *
     * @return TransactionEntity[]
     */
    public function getRollForwardTransactionsForAccount(Account $account, string $period): array
    {
        $transactions = Transaction::query()
            ->forUser($this->owner->id())
            ->where('account_id', $account->id)
            ->where('period', $period)
            ->with('category')
            ->get();

        $isLiability = $account->isLiability();

        $transactionEntities = [];

        foreach ($transactions as $transaction) {
            /** @var Category|null $category */
            $category = $transaction->category;

            // Asset accounts omit debts from the roll-forward.
            if (
                ! $isLiability
                && $category?->is_debt_category
            ) {
                continue;
            }

            // Liabilities omit interest charges from the roll-forward.
            if (
                $isLiability
                && $category?->is_debt_category
                && ! $transaction->isPrincipal()
            ) {
                continue;
            }

            $transactionEntities[] = $this->toEntity($transaction);
        }

        return $transactionEntities;
    }

    /**
     * Sum the amounts of roll-forward transactions for a specific account and period.
     *
     * @return array{cad: float, usd: float, cop: float}
     */
    public function sumRollForwardAmountsForAccount(Account $account, string $period): array
    {
        $transactions = $this->getRollForwardTransactionsForAccount($account, $period);

        $isLiability = $account->isLiability();
        $computedCad = 0.0;
        $computedUsd = 0.0;
        $computedCop = 0.0;

        foreach ($transactions as $transaction) {
            $sign = $transaction->balanceSign($isLiability);
            $computedCad += $sign * (float) ($transaction->amountCad ?? 0);
            $computedUsd += $sign * (float) ($transaction->amountUsd ?? 0);
            $computedCop += $sign * (float) ($transaction->amountCop ?? 0);
        }

        return [
            'cad' => $computedCad,
            'usd' => $computedUsd,
            'cop' => $computedCop,
        ];
    }

    /**
     * Get transactions for a specific category.
     */
    public function getForCategory(int $categoryId): array
    {
        return $this->getAll(['category_id' => $categoryId]);
    }

    /**
     * Convert a Transaction model to a TransactionEntity.
     */
    private function toEntity(Transaction $transaction): TransactionEntity
    {
        $data = [
            'id' => $transaction->id,
            'date' => $transaction->date,
            'period' => $transaction->period,
            'category_id' => $transaction->category_id,
            'account_id' => $transaction->account_id,
            'amount_cad' => $transaction->amount_cad !== null ? (float) $transaction->amount_cad : null,
            'amount_usd' => $transaction->amount_usd !== null ? (float) $transaction->amount_usd : null,
            'amount_cop' => $transaction->amount_cop !== null ? (float) $transaction->amount_cop : null,
            'comments' => $transaction->comments,
            'is_recurring' => $transaction->is_recurring,
            'is_credit' => (bool) $transaction->is_credit,
            'is_debit' => (bool) $transaction->is_debit,
            'is_debt_payment' => (bool) $transaction->is_debt_payment,
            'debt_component' => $transaction->debt_component,
        ];

        /** @var Category|null $category */
        $category = $transaction->category;

        if ($transaction->relationLoaded('category') && $category instanceof Category) {
            $data['category'] = [
                'id' => $category->id,
                'code' => $category->code,
                'name' => $category->name,
                'is_debt_category' => $category->is_debt_category,
                'is_income_category' => (bool) $category->is_income_category,
                'is_active' => $category->is_active,
                'status' => $category->status,
            ];
        }

        if ($transaction->relationLoaded('account') && $transaction->account) {
            $data['account'] = [
                'id' => $transaction->account->id,
                'name' => $transaction->account->name,
                'type' => $transaction->account->type,
            ];
        }

        return TransactionEntity::fromArray($data);
    }

    /**
     * Validate that only one currency amount is set.
     *
     * @param  array{amount_cad?: float|string|null, amount_usd?: float|string|null, amount_cop?: float|string|null}  $data
     *
     * @throws \InvalidArgumentException
     */
    private function validateSingleCurrency(array $data): void
    {
        $currencies = [];

        if (isset($data['amount_cad']) && $data['amount_cad'] !== null && $data['amount_cad'] != 0) {
            $currencies[] = 'CAD';
        }
        if (isset($data['amount_usd']) && $data['amount_usd'] !== null && $data['amount_usd'] != 0) {
            $currencies[] = 'USD';
        }
        if (isset($data['amount_cop']) && $data['amount_cop'] !== null && $data['amount_cop'] != 0) {
            $currencies[] = 'COP';
        }

        if (count($currencies) === 0) {
            throw new \InvalidArgumentException('At least one currency amount must be provided');
        }

        if (count($currencies) > 1) {
            throw new \InvalidArgumentException('Only one currency amount can be provided per transaction');
        }
    }

    /**
     * Validate that the category exists.
     *
     * @throws \InvalidArgumentException
     */
    private function validateCategory(int $categoryId): void
    {
        $exists = Category::query()
            ->forUser($this->owner->id())
            ->whereKey($categoryId)
            ->exists();

        if (! $exists) {
            throw new \InvalidArgumentException("Category with ID {$categoryId} does not exist");
        }
    }

    /**
     * Income-category transactions must be assigned to the account that received the deposit.
     *
     * @param  array{category_id?: int, account_id?: int|null}  $data
     *
     * @throws \InvalidArgumentException
     */
    private function validateIncomeRequiresAccount(array $data, ?Transaction $existing = null): void
    {
        $categoryId = $data['category_id'] ?? $existing?->category_id;
        if (! $categoryId) {
            return;
        }

        $category = Category::query()
            ->forUser($this->owner->id())
            ->find($categoryId);
        if (! $category?->is_income_category) {
            return;
        }

        $accountId = array_key_exists('account_id', $data)
            ? $data['account_id']
            : $existing?->account_id;

        if ($accountId === null) {
            throw new \InvalidArgumentException('Income transactions must be assigned to a deposit account.');
        }
    }

    /**
     * Refunds and deposits are asset inflows. Liability accounts are already
     * credit-nature, so the credit flag is only valid on an asset account.
     *
     * @param  array{account_id?: int|null, is_credit?: bool}  $data
     *
     * @throws \InvalidArgumentException
     */
    private function validateCreditRequiresAssetAccount(array $data): void
    {
        if (! (bool) ($data['is_credit'] ?? false)) {
            return;
        }

        $accountId = $data['account_id'] ?? null;
        $account = $accountId
            ? Account::query()->forUser($this->owner->id())->find($accountId)
            : null;

        if (! $account?->isAsset()) {
            throw new \InvalidArgumentException('Credit transactions can only be recorded on an asset account.');
        }
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function validateCreditRequiresAssetAccountFromTransaction(Transaction $transaction): void
    {
        $this->validateCreditRequiresAssetAccount([
            'account_id' => $transaction->account_id,
            'is_credit' => (bool) $transaction->is_credit,
        ]);
    }

    /**
     * A debit reduces what is owed. It is the liability counterpart of a
     * credit, so it is only valid on a liability account.
     *
     * @param  array{account_id?: int|null, is_debit?: bool}  $data
     *
     * @throws \InvalidArgumentException
     */
    private function validateDebitRequiresLiabilityAccount(array $data): void
    {
        if (! (bool) ($data['is_debit'] ?? false)) {
            return;
        }

        $accountId = $data['account_id'] ?? null;
        $account = $accountId
            ? Account::query()->forUser($this->owner->id())->find($accountId)
            : null;

        if (! $account?->isLiability()) {
            throw new \InvalidArgumentException('Debit transactions can only be recorded on a liability account.');
        }
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function validateDebitRequiresLiabilityAccountFromTransaction(Transaction $transaction): void
    {
        $this->validateDebitRequiresLiabilityAccount([
            'account_id' => $transaction->account_id,
            'is_debit' => (bool) $transaction->is_debit,
        ]);
    }

    /**
     * @param  array{is_credit?: bool, is_debit?: bool}  $data
     *
     * @throws \InvalidArgumentException
     */
    private function validateCreditAndDebitAreExclusive(array $data): void
    {
        if ((bool) ($data['is_credit'] ?? false) && (bool) ($data['is_debit'] ?? false)) {
            throw new \InvalidArgumentException('A transaction cannot be both a credit and a debit.');
        }
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function validateCreditAndDebitAreExclusiveFromTransaction(Transaction $transaction): void
    {
        $this->validateCreditAndDebitAreExclusive([
            'is_credit' => (bool) $transaction->is_credit,
            'is_debit' => (bool) $transaction->is_debit,
        ]);
    }

    /**
     * Complementary cash used to pay a debt must be a regular spend on an account.
     *
     * @param  array{category_id?: int, account_id?: int|null, is_credit?: bool, is_debit?: bool, is_debt_payment?: bool, debt_component?: string|null}  $data
     *
     * @throws \InvalidArgumentException
     */
    private function validateDebtPayment(array $data, ?Transaction $existing = null): void
    {
        $isDebtPayment = array_key_exists('is_debt_payment', $data)
            ? (bool) $data['is_debt_payment']
            : (bool) $existing?->is_debt_payment;

        if (! $isDebtPayment) {
            return;
        }

        $categoryId = $data['category_id'] ?? $existing?->category_id;
        $category = $categoryId
            ? Category::query()->forUser($this->owner->id())->whereKey($categoryId)->first()
            : null;

        if ($category?->is_income_category) {
            throw new \InvalidArgumentException('Income transactions cannot be marked as debt payments.');
        }

        if ($category?->is_debt_category) {
            throw new \InvalidArgumentException('Debt-category transactions use principal or interest, not the debt payment flag.');
        }

        $isCredit = array_key_exists('is_credit', $data)
            ? (bool) $data['is_credit']
            : (bool) $existing?->is_credit;

        if ($isCredit) {
            throw new \InvalidArgumentException('A credit transaction cannot also be a debt payment.');
        }

        $isDebit = array_key_exists('is_debit', $data)
            ? (bool) $data['is_debit']
            : (bool) $existing?->is_debit;

        if ($isDebit) {
            throw new \InvalidArgumentException('A debit transaction cannot also be a debt payment.');
        }

        $debtComponent = array_key_exists('debt_component', $data)
            ? $data['debt_component']
            : $existing?->debt_component;

        if ($debtComponent) {
            throw new \InvalidArgumentException('Principal and interest records cannot also be marked as the cash debt payment.');
        }

        $accountId = array_key_exists('account_id', $data)
            ? $data['account_id']
            : $existing?->account_id;

        if ($accountId === null) {
            throw new \InvalidArgumentException('Debt payment transactions must be assigned to the account the money left.');
        }
    }

    /**
     * @param  list<int>  $ids
     * @param  array{category_id?: int, account_id?: int|null}  $allowed
     *
     * @throws \InvalidArgumentException
     */
    private function validateBulkIncomeRequiresAccount(array $ids, array $allowed): void
    {
        $category = Category::query()
            ->forUser($this->owner->id())
            ->find($allowed['category_id'] ?? null);
        if (! $category?->is_income_category) {
            return;
        }

        $transactions = Transaction::query()
            ->forUser($this->owner->id())
            ->whereIn('id', $ids)
            ->get();
        foreach ($transactions as $transaction) {
            $accountId = array_key_exists('account_id', $allowed)
                ? $allowed['account_id']
                : $transaction->account_id;

            if ($accountId === null) {
                throw new \InvalidArgumentException('Income transactions must be assigned to a deposit account.');
            }
        }
    }
}
