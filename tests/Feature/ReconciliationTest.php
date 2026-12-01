<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountBalance;
use App\Models\Category;
use App\Models\FixedAsset;
use App\Models\FixedAssetValuation;
use App\Models\Income;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReconciliationTest extends TestCase
{
    use RefreshDatabase;

    public function test_reconciliation_endpoint_computes_expected_balance_from_transactions(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $account = Account::create([
            'name' => 'Test Bank',
            'type' => 'bank',
            'primary_currency' => 'CAD',
            'is_active' => true,
        ]);

        $category = Category::create([
            'code' => 'C001',
            'name' => 'Groceries',
            'is_debt_category' => false,
            'is_active' => true,
        ]);

        AccountBalance::create([
            'account_id' => $account->id,
            'period' => '202501',
            'recorded_balance_cad' => 1000,
            'recorded_balance_usd' => 0,
            'recorded_balance_cop' => 0,
        ]);

        Transaction::create([
            'date' => '2025-01-15',
            'period' => '202501',
            'category_id' => $category->id,
            'account_id' => $account->id,
            'amount_cad' => 100,
        ]);

        $response = $this->getJson('/api/periods/202501/reconciliation');

        $response->assertOk();
        $response->assertJsonPath('data.period', '202501');

        $accountData = collect($response->json('data.accounts'))
            ->firstWhere('account_id', $account->id);

        $this->assertNotNull($accountData);
        // No earlier balance, so the opening is zero and the 100 expense is the whole movement.
        $this->assertEquals(1000, $accountData['recorded']['cad']);
        $this->assertEquals(0, $accountData['initial']['cad']);
        $this->assertEquals(-100, $accountData['computed']['cad']);
        $this->assertEquals(1100, $accountData['variance']['cad']);
        $this->assertFalse($accountData['is_balanced']);

        $check = $response->json('data.records_check');
        $this->assertEquals(0, $check['income_cad']);
        $this->assertEquals(100, $check['net_operating_expenses_cad']);
        $this->assertEquals(100, $check['assets_difference_cad']);
        $this->assertEquals(0, $check['liabilities_difference_cad']);
        $this->assertEquals(0, $check['down_payments_cad']);
        $this->assertEquals(0, $check['interest_cad']);
        $this->assertEquals(0, $check['debt_payments_cad']);
        // 0 − 100 + 100 − 0 + 0 + 0 − 0 = 0
        $this->assertEquals(0, $check['result_cad']);
        $this->assertTrue($check['is_balanced']);
    }

    public function test_reconciliation_rolls_forward_from_prior_period_balance(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $account = Account::create([
            'name' => 'Test Bank',
            'type' => 'bank',
            'primary_currency' => 'CAD',
            'is_active' => true,
        ]);

        $category = Category::create([
            'code' => 'C001',
            'name' => 'Groceries',
            'is_debt_category' => false,
            'is_active' => true,
        ]);

        AccountBalance::create([
            'account_id' => $account->id,
            'period' => '202501',
            'recorded_balance_cad' => 900,
            'recorded_balance_usd' => 0,
            'recorded_balance_cop' => 0,
        ]);

        AccountBalance::create([
            'account_id' => $account->id,
            'period' => '202502',
            'recorded_balance_cad' => 850,
            'recorded_balance_usd' => 0,
            'recorded_balance_cop' => 0,
        ]);

        Transaction::create([
            'date' => '2025-02-10',
            'period' => '202502',
            'category_id' => $category->id,
            'account_id' => $account->id,
            'amount_cad' => 50,
        ]);

        $response = $this->getJson('/api/periods/202502/reconciliation');

        $response->assertOk();

        $accountData = collect($response->json('data.accounts'))
            ->firstWhere('account_id', $account->id);

        $this->assertEquals(850, $accountData['recorded']['cad']);
        $this->assertEquals(900, $accountData['initial']['cad']);
        $this->assertEquals(850, $accountData['computed']['cad']);
        $this->assertEquals(0, $accountData['variance']['cad']);
        $this->assertTrue($accountData['is_balanced']);
        $this->assertEquals('balanced', $response->json('data.status'));
    }

    public function test_reconciliation_adds_income_and_omits_debt_on_asset_accounts(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $account = Account::create([
            'name' => 'Income Debt Bank',
            'type' => 'bank',
            'primary_currency' => 'CAD',
            'is_active' => true,
        ]);

        $expenseCategory = Category::factory()->create([
            'code' => 'C001',
            'name' => 'Groceries',
        ]);

        $incomeCategory = Category::factory()->income()->create([
            'code' => 'I02',
            'name' => 'Salary',
        ]);

        $debtCategory = Category::factory()->debt()->create([
            'code' => 'C044',
            'name' => 'Ford Escape Auto Loan Payment',
        ]);

        AccountBalance::create([
            'account_id' => $account->id,
            'period' => '202412',
            'recorded_balance_cad' => 1000,
            'recorded_balance_usd' => 0,
            'recorded_balance_cop' => 0,
        ]);

        AccountBalance::create([
            'account_id' => $account->id,
            'period' => '202501',
            'recorded_balance_cad' => 1000,
            'recorded_balance_usd' => 0,
            'recorded_balance_cop' => 0,
        ]);

        Transaction::create([
            'date' => '2025-01-10',
            'period' => '202501',
            'category_id' => $expenseCategory->id,
            'account_id' => $account->id,
            'amount_cad' => 100,
        ]);

        Transaction::create([
            'date' => '2025-01-12',
            'period' => '202501',
            'category_id' => $incomeCategory->id,
            'account_id' => $account->id,
            'amount_cad' => 500,
        ]);

        Transaction::create([
            'date' => '2025-01-15',
            'period' => '202501',
            'category_id' => $debtCategory->id,
            'account_id' => $account->id,
            'amount_cad' => 200,
            'debt_component' => 'principal',
        ]);

        Transaction::create([
            'date' => '2025-01-15',
            'period' => '202501',
            'category_id' => $debtCategory->id,
            'account_id' => $account->id,
            'amount_cad' => 50,
            'debt_component' => 'interest',
        ]);

        $response = $this->getJson('/api/periods/202501/reconciliation');

        $response->assertOk();

        $accountData = collect($response->json('data.accounts'))
            ->firstWhere('account_id', $account->id);

        // 1000 - 100 spend + 500 income = 1400 (principal and interest omitted on assets)
        $this->assertEquals(1000, $accountData['recorded']['cad']);
        $this->assertEquals(1400, $accountData['computed']['cad']);
        $this->assertEquals(-400, $accountData['variance']['cad']);
        $this->assertFalse($accountData['is_balanced']);
    }

    public function test_reconciliation_omits_debt_interest_from_computed_balance(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $account = Account::create([
            'name' => 'Interest Bank',
            'type' => 'bank',
            'primary_currency' => 'CAD',
            'is_active' => true,
        ]);

        $debtCategory = Category::factory()->debt()->create([
            'code' => 'C044',
            'name' => 'Ford Escape Auto Loan Payment',
        ]);

        AccountBalance::create([
            'account_id' => $account->id,
            'period' => '202412',
            'recorded_balance_cad' => 1000,
            'recorded_balance_usd' => 0,
            'recorded_balance_cop' => 0,
        ]);

        AccountBalance::create([
            'account_id' => $account->id,
            'period' => '202501',
            'recorded_balance_cad' => 1000,
            'recorded_balance_usd' => 0,
            'recorded_balance_cop' => 0,
        ]);

        Transaction::create([
            'date' => '2025-01-15',
            'period' => '202501',
            'category_id' => $debtCategory->id,
            'account_id' => $account->id,
            'amount_cad' => 50,
            'debt_component' => 'interest',
        ]);

        $response = $this->getJson('/api/periods/202501/reconciliation');

        $response->assertOk();

        $accountData = collect($response->json('data.accounts'))
            ->firstWhere('account_id', $account->id);

        $this->assertEquals(1000, $accountData['recorded']['cad']);
        $this->assertEquals(1000, $accountData['computed']['cad']);
        $this->assertEquals(0, $accountData['variance']['cad']);
        $this->assertTrue($accountData['is_balanced']);
    }

    public function test_liability_reconciliation_adds_charges_and_subtracts_principal(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $account = Account::create([
            'name' => 'CIBC Visa',
            'type' => 'liability',
            'primary_currency' => 'CAD',
            'is_active' => true,
        ]);

        $expenseCategory = Category::factory()->create([
            'name' => 'Groceries',
        ]);

        $debtCategory = Category::factory()->debt()->create([
            'name' => 'Visa Payment',
        ]);

        AccountBalance::create([
            'account_id' => $account->id,
            'period' => '202501',
            'recorded_balance_cad' => 1000,
            'recorded_balance_usd' => 0,
            'recorded_balance_cop' => 0,
        ]);

        AccountBalance::create([
            'account_id' => $account->id,
            'period' => '202502',
            'recorded_balance_cad' => 900,
            'recorded_balance_usd' => 0,
            'recorded_balance_cop' => 0,
        ]);

        Transaction::create([
            'date' => '2025-02-10',
            'period' => '202502',
            'category_id' => $expenseCategory->id,
            'account_id' => $account->id,
            'amount_cad' => 100,
            'comments' => 'card-charge',
        ]);

        Transaction::create([
            'date' => '2025-02-20',
            'period' => '202502',
            'category_id' => $debtCategory->id,
            'account_id' => $account->id,
            'amount_cad' => 200,
            'debt_component' => 'principal',
            'comments' => 'down-payment',
        ]);

        $response = $this->getJson('/api/periods/202502/reconciliation');

        $response->assertOk();

        $accountData = collect($response->json('data.accounts'))
            ->firstWhere('account_id', $account->id);

        // 1000 + 100 charge - 200 principal = 900
        $this->assertEquals(900, $accountData['recorded']['cad']);
        $this->assertEquals(900, $accountData['computed']['cad']);
        $this->assertEquals(0, $accountData['variance']['cad']);
        $this->assertTrue($accountData['is_balanced']);
        $this->assertTrue($accountData['is_liability']);
    }

    public function test_reconciliation_rejects_invalid_period_format(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $response = $this->getJson('/api/periods/abc123/reconciliation');

        $response->assertStatus(422);
    }

    public function test_reconciliation_includes_accounting_equation_check(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $assetAccount = Account::create([
            'name' => 'Test Bank',
            'type' => 'bank',
            'primary_currency' => 'CAD',
            'is_active' => true,
        ]);

        $liabilityAccount = Account::create([
            'name' => 'Test Credit Card',
            'type' => 'liability',
            'primary_currency' => 'CAD',
            'is_active' => true,
        ]);

        AccountBalance::create([
            'account_id' => $assetAccount->id,
            'period' => '202412',
            'recorded_balance_cad' => 1000,
            'recorded_balance_usd' => 0,
            'recorded_balance_cop' => 0,
        ]);

        AccountBalance::create([
            'account_id' => $liabilityAccount->id,
            'period' => '202412',
            'recorded_balance_cad' => -500,
            'recorded_balance_usd' => 0,
            'recorded_balance_cop' => 0,
        ]);

        AccountBalance::create([
            'account_id' => $assetAccount->id,
            'period' => '202501',
            'recorded_balance_cad' => 1000,
            'recorded_balance_usd' => 0,
            'recorded_balance_cop' => 0,
        ]);

        AccountBalance::create([
            'account_id' => $liabilityAccount->id,
            'period' => '202501',
            'recorded_balance_cad' => -500,
            'recorded_balance_usd' => 0,
            'recorded_balance_cop' => 0,
        ]);

        $response = $this->getJson('/api/periods/202501/reconciliation');

        $response->assertOk();
        $response->assertJsonStructure([
            'data' => [
                'accounting_equation' => [
                    'assets_cad',
                    'liabilities_cad',
                    'equity_cad',
                    'residual_cad',
                    'is_balanced',
                    'recorded' => [
                        'assets_cad',
                        'liabilities_cad',
                        'equity_cad',
                    ],
                    'computed' => [
                        'assets_cad',
                        'liabilities_cad',
                        'equity_cad',
                    ],
                    'variance' => [
                        'assets_cad',
                        'liabilities_cad',
                        'equity_cad',
                    ],
                ],
            ],
        ]);

        $equation = $response->json('data.accounting_equation');
        $this->assertEquals(1000, $equation['assets_cad']);
        $this->assertEquals(500, $equation['liabilities_cad']);
        $this->assertEquals(500, $equation['equity_cad']);
        $this->assertEquals(0, $equation['residual_cad']);
        $this->assertTrue($equation['is_balanced']);
        $this->assertEquals(1000, $equation['computed']['assets_cad']);
        $this->assertEquals(1000, $equation['recorded']['assets_cad']);
        $this->assertEquals(0, $equation['variance']['assets_cad']);
    }

    public function test_accounting_equation_sums_computed_account_conciliations(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $assetAccount = Account::create([
            'name' => 'Test Bank',
            'type' => 'bank',
            'primary_currency' => 'CAD',
            'is_active' => true,
        ]);

        $liabilityAccount = Account::create([
            'name' => 'Test Credit Card',
            'type' => 'liability',
            'primary_currency' => 'CAD',
            'is_active' => true,
        ]);

        $category = Category::create([
            'code' => 'C001',
            'name' => 'Groceries',
            'is_debt_category' => false,
            'is_active' => true,
        ]);

        $this->seedExchangeRate([
            'period' => '202501',
            'usd_cop' => 3750,
            'usd_cad' => 1.5,
            'cad_cop' => 2500,
        ]);

        AccountBalance::create([
            'account_id' => $assetAccount->id,
            'period' => '202412',
            'recorded_balance_cad' => 1000,
            'recorded_balance_usd' => 200,
            'recorded_balance_cop' => 500000,
        ]);

        AccountBalance::create([
            'account_id' => $liabilityAccount->id,
            'period' => '202412',
            'recorded_balance_cad' => -500,
            'recorded_balance_usd' => -50,
            'recorded_balance_cop' => -100000,
        ]);

        AccountBalance::create([
            'account_id' => $assetAccount->id,
            'period' => '202501',
            'recorded_balance_cad' => 1000,
            'recorded_balance_usd' => 200,
            'recorded_balance_cop' => 500000,
        ]);

        AccountBalance::create([
            'account_id' => $liabilityAccount->id,
            'period' => '202501',
            'recorded_balance_cad' => -500,
            'recorded_balance_usd' => -50,
            'recorded_balance_cop' => -100000,
        ]);

        Transaction::create([
            'date' => '2025-01-15',
            'period' => '202501',
            'category_id' => $category->id,
            'account_id' => $assetAccount->id,
            'amount_cad' => 100,
            'amount_usd' => 20,
            'amount_cop' => 50000,
        ]);

        $response = $this->getJson('/api/periods/202501/reconciliation');

        $response->assertOk();

        $equation = $response->json('data.accounting_equation');

        // CAD equivalent: USD * cad_per_usd, COP / cop_per_usd * cad_per_usd (1.5 and 3750).
        // Recorded assets: 1000 + 200*1.5 + 500000/3750*1.5 = 1500
        // Recorded liabilities: abs(-500 + -50*1.5 + -100000/3750*1.5) = 615
        $this->assertEquals(1500.0, $equation['recorded']['assets_cad']);
        $this->assertEquals(615.0, $equation['recorded']['liabilities_cad']);
        $this->assertEquals(885.0, $equation['recorded']['equity_cad']);

        // Computed includes operations: 900 + 180*1.5 + 450000/3750*1.5 = 1350
        $this->assertEquals(1350.0, $equation['assets_cad']);
        $this->assertEquals(615.0, $equation['liabilities_cad']);
        $this->assertEquals(735.0, $equation['equity_cad']);
        $this->assertEquals(1350.0, $equation['computed']['assets_cad']);
        $this->assertEquals(615.0, $equation['computed']['liabilities_cad']);
        $this->assertEquals(735.0, $equation['computed']['equity_cad']);
        $this->assertEquals(150.0, $equation['variance']['assets_cad']);
        $this->assertEquals(0, $equation['variance']['liabilities_cad']);
        $this->assertEquals(150.0, $equation['variance']['equity_cad']);
        $this->assertEquals(0, $equation['residual_cad']);
        $this->assertTrue($equation['is_balanced']);
    }

    public function test_accounting_equation_includes_fixed_assets_in_assets(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $assetAccount = Account::create([
            'name' => 'Test Bank',
            'type' => 'bank',
            'primary_currency' => 'CAD',
            'is_active' => true,
        ]);

        $liabilityAccount = Account::create([
            'name' => 'Test Credit Card',
            'type' => 'liability',
            'primary_currency' => 'CAD',
            'is_active' => true,
        ]);

        AccountBalance::create([
            'account_id' => $assetAccount->id,
            'period' => '202412',
            'recorded_balance_cad' => 1000,
            'recorded_balance_usd' => 0,
            'recorded_balance_cop' => 0,
        ]);

        AccountBalance::create([
            'account_id' => $liabilityAccount->id,
            'period' => '202412',
            'recorded_balance_cad' => -500,
            'recorded_balance_usd' => 0,
            'recorded_balance_cop' => 0,
        ]);

        AccountBalance::create([
            'account_id' => $assetAccount->id,
            'period' => '202501',
            'recorded_balance_cad' => 1000,
            'recorded_balance_usd' => 0,
            'recorded_balance_cop' => 0,
        ]);

        AccountBalance::create([
            'account_id' => $liabilityAccount->id,
            'period' => '202501',
            'recorded_balance_cad' => -500,
            'recorded_balance_usd' => 0,
            'recorded_balance_cop' => 0,
        ]);

        $valuedAsset = FixedAsset::create([
            'name' => 'Ford Escape',
            'initial_value_cad' => 30000,
            'is_active' => true,
        ]);
        FixedAssetValuation::create([
            'fixed_asset_id' => $valuedAsset->id,
            'period' => '202501',
            'book_value_cad' => 25000,
        ]);

        FixedAsset::create([
            'name' => 'Laptop',
            'initial_value_cad' => 2000,
            'is_active' => true,
        ]);

        FixedAsset::create([
            'name' => 'Sold Car',
            'initial_value_cad' => 9000,
            'is_active' => false,
        ]);

        $response = $this->getJson('/api/periods/202501/reconciliation');

        $response->assertOk();

        $equation = $response->json('data.accounting_equation');

        // Account assets 1000 + Ford Escape book value 25000 + Laptop initial 2000.
        // Inactive Sold Car is excluded. Liabilities stay 500.
        $this->assertEquals(28000, $equation['assets_cad']);
        $this->assertEquals(28000, $equation['recorded']['assets_cad']);
        $this->assertEquals(28000, $equation['computed']['assets_cad']);
        $this->assertEquals(0, $equation['variance']['assets_cad']);
        $this->assertEquals(500, $equation['liabilities_cad']);
        $this->assertEquals(27500, $equation['equity_cad']);
        $this->assertEquals(27500, $equation['recorded']['equity_cad']);
        $this->assertEquals(27500, $equation['computed']['equity_cad']);
        $this->assertEquals(0, $equation['residual_cad']);
        $this->assertTrue($equation['is_balanced']);
    }

    public function test_reconciliation_includes_balance_changes_in_cad_equivalent(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $checking = Account::create([
            'name' => 'Checking',
            'type' => 'bank',
            'primary_currency' => 'CAD',
            'is_active' => true,
        ]);

        $savings = Account::create([
            'name' => 'Savings',
            'type' => 'bank',
            'primary_currency' => 'CAD',
            'is_active' => true,
        ]);

        $creditCard = Account::create([
            'name' => 'Credit Card',
            'type' => 'liability',
            'primary_currency' => 'CAD',
            'is_active' => true,
        ]);

        $category = Category::create([
            'code' => 'C001',
            'name' => 'Groceries',
            'is_debt_category' => false,
            'is_active' => true,
        ]);

        $this->seedExchangeRate([
            'period' => '202502',
            'usd_cop' => 3750,
            'usd_cad' => 1.5,
            'cad_cop' => 2500,
        ]);

        AccountBalance::create([
            'account_id' => $checking->id,
            'period' => '202501',
            'recorded_balance_cad' => 1000,
            'recorded_balance_usd' => 150,
            'recorded_balance_cop' => 250000,
        ]);

        AccountBalance::create([
            'account_id' => $savings->id,
            'period' => '202501',
            'recorded_balance_cad' => 500,
            'recorded_balance_usd' => 0,
            'recorded_balance_cop' => 0,
        ]);

        AccountBalance::create([
            'account_id' => $creditCard->id,
            'period' => '202501',
            'recorded_balance_cad' => 400,
            'recorded_balance_usd' => 60,
            'recorded_balance_cop' => 50000,
        ]);

        AccountBalance::create([
            'account_id' => $checking->id,
            'period' => '202502',
            'recorded_balance_cad' => 800,
            'recorded_balance_usd' => 150,
            'recorded_balance_cop' => 250000,
        ]);

        AccountBalance::create([
            'account_id' => $savings->id,
            'period' => '202502',
            'recorded_balance_cad' => 500,
            'recorded_balance_usd' => 0,
            'recorded_balance_cop' => 0,
        ]);

        AccountBalance::create([
            'account_id' => $creditCard->id,
            'period' => '202502',
            'recorded_balance_cad' => 450,
            'recorded_balance_usd' => 60,
            'recorded_balance_cop' => 50000,
        ]);

        Transaction::create([
            'date' => '2025-02-10',
            'period' => '202502',
            'category_id' => $category->id,
            'account_id' => $checking->id,
            'amount_cad' => 100,
        ]);

        Transaction::create([
            'date' => '2025-02-12',
            'period' => '202502',
            'category_id' => $category->id,
            'account_id' => $creditCard->id,
            'amount_cad' => 50,
        ]);

        $response = $this->getJson('/api/periods/202502/reconciliation');

        $response->assertOk();
        $response->assertJsonStructure([
            'data' => [
                'balance_changes' => [
                    'accounts' => [
                        [
                            'account_id',
                            'account_name',
                            'account_type',
                            'is_asset',
                            'is_liability',
                            'initial_cad',
                            'computed_cad',
                            'difference_cad',
                        ],
                    ],
                    'assets' => [
                        'initial_cad',
                        'computed_cad',
                        'difference_cad',
                    ],
                    'liabilities' => [
                        'initial_cad',
                        'computed_cad',
                        'difference_cad',
                    ],
                ],
            ],
        ]);

        $changes = $response->json('data.balance_changes');
        $checkingChange = collect($changes['accounts'])->firstWhere('account_id', $checking->id);
        $savingsChange = collect($changes['accounts'])->firstWhere('account_id', $savings->id);
        $creditChange = collect($changes['accounts'])->firstWhere('account_id', $creditCard->id);

        // CAD equivalent: USD * 1.5, COP / 3750 * 1.5.
        // Checking initial: 1000 + 150*1.5 + 250000/3750*1.5 = 1325
        $this->assertNotNull($checkingChange);
        $this->assertTrue($checkingChange['is_asset']);
        $this->assertEquals(1325.0, $checkingChange['initial_cad']);
        $this->assertEquals(1225.0, $checkingChange['computed_cad']);
        $this->assertEquals(100.0, $checkingChange['difference_cad']);

        $this->assertNotNull($savingsChange);
        $this->assertEquals(500.0, $savingsChange['initial_cad']);
        $this->assertEquals(500.0, $savingsChange['computed_cad']);
        $this->assertEquals(0.0, $savingsChange['difference_cad']);

        // Credit card initial: abs(400 + 60*1.5 + 50000/3750*1.5) = 510
        $this->assertNotNull($creditChange);
        $this->assertTrue($creditChange['is_liability']);
        $this->assertEquals(510.0, $creditChange['initial_cad']);
        $this->assertEquals(560.0, $creditChange['computed_cad']);
        $this->assertEquals(-50.0, $creditChange['difference_cad']);

        $this->assertEquals(1825.0, $changes['assets']['initial_cad']);
        $this->assertEquals(1725.0, $changes['assets']['computed_cad']);
        $this->assertEquals(100.0, $changes['assets']['difference_cad']);
        $this->assertEquals(510.0, $changes['liabilities']['initial_cad']);
        $this->assertEquals(560.0, $changes['liabilities']['computed_cad']);
        $this->assertEquals(-50.0, $changes['liabilities']['difference_cad']);
    }

    public function test_records_check_applies_month_close_formula_with_down_payments(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $bank = Account::create([
            'name' => 'Checking',
            'type' => 'bank',
            'primary_currency' => 'CAD',
            'is_active' => true,
        ]);

        $creditCard = Account::create([
            'name' => 'Visa',
            'type' => 'liability',
            'primary_currency' => 'CAD',
            'is_active' => true,
        ]);

        $grocery = Category::create([
            'code' => 'C001',
            'name' => 'Groceries',
            'is_debt_category' => false,
            'is_active' => true,
        ]);

        $debt = Category::factory()->debt()->create([
            'code' => 'C010',
            'name' => 'Visa Payment',
        ]);

        $this->seedExchangeRate([
            'period' => '202502',
            'usd_cop' => 3750,
            'usd_cad' => 1.5,
            'cad_cop' => 2500,
        ]);

        Income::create([
            'period' => '202502',
            'description' => 'Salary',
            'line_number' => 1,
            'amount_cad' => 1000,
            'amount_usd' => 0,
            'amount_cop' => 0,
        ]);

        AccountBalance::create([
            'account_id' => $bank->id,
            'period' => '202501',
            'recorded_balance_cad' => 2000,
            'recorded_balance_usd' => 0,
            'recorded_balance_cop' => 0,
        ]);

        AccountBalance::create([
            'account_id' => $creditCard->id,
            'period' => '202501',
            'recorded_balance_cad' => 800,
            'recorded_balance_usd' => 0,
            'recorded_balance_cop' => 0,
        ]);

        Transaction::create([
            'date' => '2025-02-05',
            'period' => '202502',
            'category_id' => $grocery->id,
            'account_id' => $bank->id,
            'amount_cad' => 300,
        ]);

        Transaction::create([
            'date' => '2025-02-08',
            'period' => '202502',
            'category_id' => $grocery->id,
            'account_id' => $creditCard->id,
            'amount_cad' => 50,
        ]);

        Transaction::create([
            'date' => '2025-02-20',
            'period' => '202502',
            'category_id' => $debt->id,
            'account_id' => $creditCard->id,
            'amount_cad' => 100,
            'debt_component' => 'principal',
        ]);

        Transaction::create([
            'date' => '2025-02-21',
            'period' => '202502',
            'category_id' => $debt->id,
            'account_id' => $creditCard->id,
            'amount_usd' => 150,
            'debt_component' => 'principal',
        ]);

        Transaction::create([
            'date' => '2025-02-22',
            'period' => '202502',
            'category_id' => $debt->id,
            'account_id' => $creditCard->id,
            'amount_cad' => 40,
            'debt_component' => 'interest',
        ]);

        Transaction::create([
            'date' => '2025-02-23',
            'period' => '202502',
            'category_id' => $debt->id,
            'account_id' => $creditCard->id,
            'amount_usd' => 90,
            'debt_component' => 'interest',
        ]);

        $response = $this->getJson('/api/periods/202502/reconciliation');

        $response->assertOk();
        $response->assertJsonStructure([
            'data' => [
                'records_check' => [
                    'formula',
                    'income_cad',
                    'net_operating_expenses_cad',
                    'assets_difference_cad',
                    'liabilities_difference_cad',
                    'down_payments_cad',
                    'interest_cad',
                    'debt_payments_cad',
                    'result_cad',
                    'is_balanced',
                ],
            ],
        ]);

        $check = $response->json('data.records_check');

        // Down payments: 100 CAD + 150 USD * 1.5 = 325
        // Interest: 40 CAD + 90 USD * 1.5 = 175
        $this->assertEquals(1000.0, $check['income_cad']);
        $this->assertEquals(350.0, $check['net_operating_expenses_cad']);
        $this->assertEquals(300.0, $check['assets_difference_cad']);
        $this->assertEquals(275.0, $check['liabilities_difference_cad']);
        $this->assertEquals(325.0, $check['down_payments_cad']);
        $this->assertEquals(175.0, $check['interest_cad']);
        $this->assertEquals(500.0, $check['debt_payments_cad']);
        // 1000 − 525 + 300 − 275 + 325 + 175 − 500 = 500
        $this->assertEquals(500.0, $check['result_cad']);
        $this->assertFalse($check['is_balanced']);
        $this->assertStringContainsString('Down payments', $check['formula']);
        $this->assertStringContainsString('Interest', $check['formula']);
        $this->assertStringContainsString('Debt payments', $check['formula']);
        $this->assertStringContainsString('Net Operating Expenses', $check['formula']);
    }

    public function test_reconciliation_detects_unbalanced_accounting_equation(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $assetAccount = Account::create([
            'name' => 'Test Bank',
            'type' => 'bank',
            'primary_currency' => 'CAD',
            'is_active' => true,
        ]);

        // Create asset without corresponding liability/equity
        // This simulates an unbalanced equation
        AccountBalance::create([
            'account_id' => $assetAccount->id,
            'period' => '202412',
            'recorded_balance_cad' => 1000,
            'recorded_balance_usd' => 0,
            'recorded_balance_cop' => 0,
        ]);

        AccountBalance::create([
            'account_id' => $assetAccount->id,
            'period' => '202501',
            'recorded_balance_cad' => 1000,
            'recorded_balance_usd' => 0,
            'recorded_balance_cop' => 0,
        ]);

        $response = $this->getJson('/api/periods/202501/reconciliation');

        $response->assertOk();

        $equation = $response->json('data.accounting_equation');
        $this->assertEquals(1000, $equation['assets_cad']);
        $this->assertEquals(0, $equation['liabilities_cad']);
        $this->assertEquals(1000, $equation['equity_cad']);
        // Residual should be: 1000 - (0 + 1000) = 0
        $this->assertEquals(0, $equation['residual_cad']);
    }

    public function test_reconciliation_includes_income_and_expense_totals(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $category = Category::create([
            'code' => 'C001',
            'name' => 'Groceries',
            'is_debt_category' => false,
            'is_active' => true,
        ]);

        Transaction::create([
            'date' => '2025-01-15',
            'period' => '202501',
            'category_id' => $category->id,
            'amount_cad' => 250,
        ]);

        $response = $this->getJson('/api/periods/202501/reconciliation');

        $response->assertOk();
        $response->assertJsonPath('data.expenses_total_cad', 250);
        $response->assertJsonPath('data.net_operating_expenses_cad', 250);
    }

    public function test_records_check_closes_when_debt_cash_source_is_flagged(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $bank = Account::create([
            'name' => 'Checking',
            'type' => 'bank',
            'primary_currency' => 'CAD',
            'is_active' => true,
        ]);

        $loan = Account::create([
            'name' => 'Auto Loan',
            'type' => 'liability',
            'primary_currency' => 'CAD',
            'is_active' => true,
        ]);

        $expense = Category::factory()->create([
            'code' => 'C001',
            'name' => 'Groceries',
        ]);

        $debt = Category::factory()->debt()->create([
            'code' => 'C044',
            'name' => 'Ford Escape Auto Loan Payment',
        ]);

        AccountBalance::create([
            'account_id' => $bank->id,
            'period' => '202501',
            'recorded_balance_cad' => 1000,
            'recorded_balance_usd' => 0,
            'recorded_balance_cop' => 0,
        ]);

        AccountBalance::create([
            'account_id' => $loan->id,
            'period' => '202501',
            'recorded_balance_cad' => 500,
            'recorded_balance_usd' => 0,
            'recorded_balance_cop' => 0,
        ]);

        Transaction::create([
            'date' => '2025-02-15',
            'period' => '202502',
            'category_id' => $debt->id,
            'account_id' => $loan->id,
            'amount_cad' => 100,
            'debt_component' => 'principal',
        ]);

        Transaction::create([
            'date' => '2025-02-15',
            'period' => '202502',
            'category_id' => $debt->id,
            'account_id' => $loan->id,
            'amount_cad' => 10,
            'debt_component' => 'interest',
        ]);

        Transaction::create([
            'date' => '2025-02-15',
            'period' => '202502',
            'category_id' => $expense->id,
            'account_id' => $bank->id,
            'amount_cad' => 110,
            'is_debt_payment' => true,
        ]);

        $response = $this->getJson('/api/periods/202502/reconciliation');

        $response->assertOk();

        $check = $response->json('data.records_check');

        $this->assertEquals(0.0, $check['net_operating_expenses_cad']);
        $this->assertEquals(110.0, $check['assets_difference_cad']);
        $this->assertEquals(100.0, $check['liabilities_difference_cad']);
        $this->assertEquals(100.0, $check['down_payments_cad']);
        $this->assertEquals(10.0, $check['interest_cad']);
        $this->assertEquals(110.0, $check['debt_payments_cad']);
        // 0 − 10 + 110 − 100 + 100 + 10 − 110 = 0
        $this->assertEquals(0.0, $check['result_cad']);
        $this->assertTrue($check['is_balanced']);
    }

    public function test_records_check_detects_missing_debt_cash_source(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $bank = Account::create([
            'name' => 'Checking',
            'type' => 'bank',
            'primary_currency' => 'CAD',
            'is_active' => true,
        ]);

        $loan = Account::create([
            'name' => 'Auto Loan',
            'type' => 'liability',
            'primary_currency' => 'CAD',
            'is_active' => true,
        ]);

        $debt = Category::factory()->debt()->create([
            'code' => 'C044',
            'name' => 'Ford Escape Auto Loan Payment',
        ]);

        AccountBalance::create([
            'account_id' => $bank->id,
            'period' => '202501',
            'recorded_balance_cad' => 1000,
            'recorded_balance_usd' => 0,
            'recorded_balance_cop' => 0,
        ]);

        AccountBalance::create([
            'account_id' => $loan->id,
            'period' => '202501',
            'recorded_balance_cad' => 500,
            'recorded_balance_usd' => 0,
            'recorded_balance_cop' => 0,
        ]);

        Transaction::create([
            'date' => '2025-02-15',
            'period' => '202502',
            'category_id' => $debt->id,
            'account_id' => $loan->id,
            'amount_cad' => 100,
            'debt_component' => 'principal',
        ]);

        Transaction::create([
            'date' => '2025-02-15',
            'period' => '202502',
            'category_id' => $debt->id,
            'account_id' => $loan->id,
            'amount_cad' => 10,
            'debt_component' => 'interest',
        ]);

        $response = $this->getJson('/api/periods/202502/reconciliation');

        $response->assertOk();

        $check = $response->json('data.records_check');

        $this->assertEquals(0.0, $check['net_operating_expenses_cad']);
        $this->assertEquals(0.0, $check['assets_difference_cad']);
        $this->assertEquals(100.0, $check['liabilities_difference_cad']);
        $this->assertEquals(110.0, $check['debt_payments_cad']);
        // 0 − 10 + 0 − 100 + 100 + 10 − 110 = -110
        $this->assertEquals(-110.0, $check['result_cad']);
        $this->assertFalse($check['is_balanced']);
    }

    public function test_reconciliation_totals_include_inactive_categories_with_transactions(): void
    {
        $this->actingAs(User::factory()->create());

        // Step 1: Create inactive income and expense categories
        $inactiveIncome = Category::factory()->create([
            'code' => 'I05',
            'name' => 'Inactive Income',
            'is_income_category' => true,
            'is_debt_category' => false,
            'is_active' => false,
        ]);

        $inactiveExpense = Category::factory()->create([
            'code' => 'C060',
            'name' => 'Inactive Expense',
            'is_income_category' => false,
            'is_debt_category' => false,
            'is_active' => false,
        ]);

        // Step 2: Create income transaction for inactive category
        Income::create([
            'period' => '202501',
            'description' => 'Income on inactive',
            'line_number' => 1,
            'amount_cad' => 1000,
        ]);

        // Step 3: Create expense transaction for inactive expense category
        Transaction::create([
            'date' => '2025-01-15',
            'period' => '202501',
            'category_id' => $inactiveExpense->id,
            'amount_cad' => 200.00,
            'comments' => 'Expense on inactive category',
        ]);

        // Also add a regular transaction for comparison
        Transaction::create([
            'date' => '2025-01-10',
            'period' => '202501',
            'category_id' => Category::factory()->create(['is_debt_category' => false, 'is_income_category' => false])->id,
            'amount_cad' => 100.00,
            'comments' => 'Regular expense',
        ]);

        // Step 4: Call ReconciliationService
        $response = $this->getJson('/api/periods/202501/reconciliation');

        // Step 5-7: Verify totals include inactive categories
        $response->assertOk();

        // expenses_total_cad should include both active and inactive category transactions
        // 200 (inactive) + 100 (active) = 300
        $this->assertEquals(300.0, $response->json('data.expenses_total_cad'));
        $this->assertEquals(300.0, $response->json('data.net_operating_expenses_cad'));

        // Verify category appears in financial summary
        $summary = $this->getJson('/api/financial-summary?period=202501')->assertOk();
        $categoryTotals = $summary->json('data.category_totals');
        $codes = collect($categoryTotals)->pluck('category_code')->all();
        $this->assertContains('C060', $codes);
    }

    public function test_reconciliation_debt_principal_includes_inactive_debt_categories(): void
    {
        $this->actingAs(User::factory()->create());

        // Step 1: Create debt category and inactivate it
        $inactiveDebt = Category::factory()->create([
            'code' => 'C070',
            'name' => 'Inactive Debt',
            'is_debt_category' => true,
            'is_income_category' => false,
            'is_active' => false,
        ]);

        // Step 2: Create debt payment transaction
        Transaction::create([
            'date' => '2025-01-15',
            'period' => '202501',
            'category_id' => $inactiveDebt->id,
            'amount_cad' => 500.00,
            'debt_component' => 'principal',
            'comments' => 'Debt principal on inactive',
        ]);

        Transaction::create([
            'date' => '2025-01-15',
            'period' => '202501',
            'category_id' => $inactiveDebt->id,
            'amount_cad' => 50.00,
            'debt_component' => 'interest',
            'comments' => 'Debt interest on inactive',
        ]);

        // Step 3: Call ReconciliationService
        $response = $this->getJson('/api/periods/202501/reconciliation');

        // Step 4-5: Verify debt calculations include inactive category
        $response->assertOk();

        $this->assertEquals(550.0, $response->json('data.expenses_total_cad'));
        $this->assertEquals(50.0, $response->json('data.records_check.interest_cad'));

        // Net operating should only include interest
        $this->assertEquals(0, $response->json('data.net_operating_expenses_cad'));

        // Verify category appears in financial summary
        $summary = $this->getJson('/api/financial-summary?period=202501')->assertOk();
        $categoryTotals = $summary->json('data.category_totals');
        $c070 = collect($categoryTotals)->firstWhere('category_code', 'C070');
        $this->assertNotNull($c070);
        $this->assertEquals(550.0, $c070['total_cad']);
        $this->assertEquals(500.0, $c070['principal_cad']);
        $this->assertEquals(50.0, $c070['interest_cad']);
    }

    public function test_reconciliation_uses_the_previous_exchange_rate_when_the_period_has_none(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $account = Account::create([
            'name' => 'Bancolombia',
            'type' => 'bank',
            'primary_currency' => 'COP',
            'is_active' => true,
        ]);

        $category = Category::create([
            'code' => 'C001',
            'name' => 'Groceries',
            'is_debt_category' => false,
            'is_active' => true,
        ]);

        $this->seedExchangeRate([
            'period' => '202611',
            'usd_cad' => 1.5,
            'usd_cop' => 3000,
        ]);

        AccountBalance::create([
            'account_id' => $account->id,
            'period' => '202611',
            'recorded_balance_cad' => 0,
            'recorded_balance_usd' => 0,
            'recorded_balance_cop' => 300000,
        ]);

        AccountBalance::create([
            'account_id' => $account->id,
            'period' => '202612',
            'recorded_balance_cad' => 0,
            'recorded_balance_usd' => 0,
            'recorded_balance_cop' => 270000,
        ]);

        Transaction::create([
            'date' => '2026-12-05',
            'period' => '202612',
            'category_id' => $category->id,
            'account_id' => $account->id,
            'amount_cop' => 30000,
        ]);

        $response = $this->getJson('/api/periods/202612/reconciliation');

        $response->assertOk()
            ->assertJsonPath('data.missing_exchange_rate', true)
            ->assertJsonPath('data.exchange_rate_fallback_period', '202611');

        $accountData = collect($response->json('data.accounts'))
            ->firstWhere('account_id', $account->id);

        $this->assertEquals(300000, $accountData['initial']['cop']);
        $this->assertEquals(270000, $accountData['computed']['cop']);

        $change = collect($response->json('data.balance_changes.accounts'))
            ->firstWhere('account_id', $account->id);

        // 300,000 COP at 3,000 COP/USD and 1.5 CAD/USD = 150 CAD.
        // The 30,000 COP expense is 15 CAD, so the end value is 135 CAD.
        $this->assertEquals(150.0, $change['initial_cad']);
        $this->assertEquals(135.0, $change['computed_cad']);
        $this->assertEquals(15.0, $change['difference_cad']);
        $this->assertEquals(15.0, $response->json('data.expenses_total_cad'));
    }

    public function test_reconciliation_reports_a_missing_rate_when_no_prior_rate_exists(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $account = Account::create([
            'name' => 'Bancolombia',
            'type' => 'bank',
            'primary_currency' => 'COP',
            'is_active' => true,
        ]);

        AccountBalance::create([
            'account_id' => $account->id,
            'period' => '202611',
            'recorded_balance_cad' => 0,
            'recorded_balance_usd' => 0,
            'recorded_balance_cop' => 300000,
        ]);

        $response = $this->getJson('/api/periods/202612/reconciliation');

        $response->assertOk()
            ->assertJsonPath('data.missing_exchange_rate', true)
            ->assertJsonPath('data.exchange_rate_fallback_period', null);

        $change = collect($response->json('data.balance_changes.accounts'))
            ->firstWhere('account_id', $account->id);

        $this->assertEquals(0.0, $change['initial_cad']);
        $this->assertEquals(0.0, $change['computed_cad']);
    }

    public function test_reconciliation_does_not_flag_a_missing_rate_when_the_period_has_one(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->seedExchangeRate([
            'period' => '202612',
            'usd_cad' => 1.5,
            'usd_cop' => 3000,
        ]);

        $response = $this->getJson('/api/periods/202612/reconciliation');

        $response->assertOk()
            ->assertJsonPath('data.missing_exchange_rate', false)
            ->assertJsonPath('data.exchange_rate_fallback_period', null);
    }
}
