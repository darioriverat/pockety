<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Support\CategoryTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransactionDebitTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Category $groceries;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->actingAs($this->user);
        CategoryTemplate::seedForUser((int) $this->user->id);

        $this->groceries = Category::query()
            ->forUser((int) $this->user->id)
            ->where('code', 'C001')
            ->firstOrFail();
    }

    public function test_debit_is_allowed_on_a_liability_and_reduces_what_is_owed(): void
    {
        $liability = $this->createAccount('Visa', 'liability');

        $response = $this->postJson('/api/transactions', $this->payload([
            'account_id' => $liability->id,
            'is_debit' => true,
            'comments' => 'liability-debit',
        ]));

        $response->assertCreated()
            ->assertJsonPath('data.is_debit', true)
            ->assertJsonPath('data.is_credit', false)
            ->assertJsonPath('data.account_id', $liability->id);

        $stored = Transaction::query()->findOrFail($response->json('data.id'));
        $this->assertSame(-1, $stored->balanceSign(true));
    }

    public function test_debit_is_rejected_on_each_asset_account_type(): void
    {
        foreach (['bank', 'investment', 'receivable'] as $type) {
            $account = $this->createAccount(ucfirst($type).' account', $type);

            $response = $this->postJson('/api/transactions', $this->payload([
                'account_id' => $account->id,
                'is_debit' => true,
                'comments' => "debit-{$type}",
            ]));

            $response->assertStatus(422)
                ->assertJsonPath('error', 'Debit transactions can only be recorded on a liability account.');
        }

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_debit_is_rejected_without_an_account(): void
    {
        $response = $this->postJson('/api/transactions', $this->payload([
            'is_debit' => true,
        ]));

        $response->assertStatus(422)
            ->assertJsonPath('error', 'Debit transactions can only be recorded on a liability account.');

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_a_regular_charge_on_a_liability_stays_an_increase(): void
    {
        $liability = $this->createAccount('Visa', 'liability');

        $response = $this->postJson('/api/transactions', $this->payload([
            'account_id' => $liability->id,
            'is_debit' => false,
        ]));

        $response->assertCreated()
            ->assertJsonPath('data.is_debit', false)
            ->assertJsonPath('data.account_id', $liability->id);

        $stored = Transaction::query()->findOrFail($response->json('data.id'));
        $this->assertSame(1, $stored->balanceSign(true));
    }

    public function test_a_transaction_cannot_be_both_a_credit_and_a_debit(): void
    {
        $liability = $this->createAccount('Visa', 'liability');

        $response = $this->postJson('/api/transactions', $this->payload([
            'account_id' => $liability->id,
            'is_credit' => true,
            'is_debit' => true,
        ]));

        $response->assertStatus(422)
            ->assertJsonPath('error', 'A transaction cannot be both a credit and a debit.');

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_a_debit_cannot_also_be_a_debt_payment(): void
    {
        $liability = $this->createAccount('Visa', 'liability');

        $response = $this->postJson('/api/transactions', $this->payload([
            'account_id' => $liability->id,
            'is_debit' => true,
            'is_debt_payment' => true,
        ]));

        $response->assertStatus(422)
            ->assertJsonPath('error', 'A debit transaction cannot also be a debt payment.');

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_moving_a_debit_onto_an_asset_is_rejected(): void
    {
        $liability = $this->createAccount('Visa', 'liability');
        $bank = $this->createAccount('RBC Checking', 'bank');

        $created = $this->postJson('/api/transactions', $this->payload([
            'account_id' => $liability->id,
            'is_debit' => true,
        ]));
        $created->assertCreated();

        $response = $this->putJson('/api/transactions/'.$created->json('data.id'), [
            'date' => '2025-02-20',
            'period' => '202502',
            'category_id' => $this->groceries->id,
            'account_id' => $bank->id,
            'amount_cad' => 25,
            'is_debit' => true,
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('error', 'Debit transactions can only be recorded on a liability account.');

        $this->assertSame($liability->id, Transaction::query()->find($created->json('data.id'))->account_id);
    }

    public function test_clearing_the_account_on_a_debit_is_rejected(): void
    {
        $liability = $this->createAccount('Visa', 'liability');

        $created = $this->postJson('/api/transactions', $this->payload([
            'account_id' => $liability->id,
            'is_debit' => true,
        ]));
        $created->assertCreated();

        $this->putJson('/api/transactions/'.$created->json('data.id'), [
            'date' => '2025-02-20',
            'period' => '202502',
            'category_id' => $this->groceries->id,
            'account_id' => null,
            'amount_cad' => 25,
            'is_debit' => true,
        ])->assertStatus(422)
            ->assertJsonPath('error', 'Debit transactions can only be recorded on a liability account.');
    }

    public function test_duplicate_keeps_a_debit_on_a_liability_account(): void
    {
        $liability = $this->createAccount('Visa', 'liability');
        $source = Transaction::create([
            'date' => '2025-02-20',
            'period' => '202502',
            'category_id' => $this->groceries->id,
            'account_id' => $liability->id,
            'amount_cad' => 25,
            'is_debit' => true,
            'comments' => 'source-debit',
        ]);

        $response = $this->postJson("/api/transactions/{$source->id}/duplicate");

        $response->assertCreated()
            ->assertJsonPath('data.is_debit', true)
            ->assertJsonPath('data.account_id', $liability->id);

        $this->assertNotSame($source->id, $response->json('data.id'));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'date' => '2025-02-20',
            'period' => '202502',
            'category_id' => $this->groceries->id,
            'amount_cad' => 25,
            'comments' => 'liability-reduction',
        ], $overrides);
    }

    private function createAccount(string $name, string $type): Account
    {
        return Account::create([
            'name' => $name,
            'type' => $type,
            'primary_currency' => 'CAD',
            'is_active' => true,
        ]);
    }
}
