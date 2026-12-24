<?php

namespace Tests\Feature;

use App\Models\AccountType;
use App\Models\Bank;
use App\Models\Card;
use App\Models\Category;
use App\Models\MonthlySubBudget;
use App\Models\MonthlySubBudgetTransaction;
use App\Models\Network;
use App\Models\Transaction;
use App\Models\TransactionType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MonthlySubBudgetTransactionsTest extends TestCase
{
    use RefreshDatabase;

    private function fixtures(): array
    {
        $user = User::factory()->create();
        $category = Category::create(['name' => 'Comida', 'icon' => 'Utensils']);
        $accountType = AccountType::create(['type' => 'DEBIT']);
        $bank = Bank::create(['name' => 'Banco', 'type' => 'BANK']);
        $network = Network::create(['name' => 'Visa']);
        $card = Card::create(['numbers' => '1234', 'color' => '#000000', 'type_id' => $accountType->id, 'bank_id' => $bank->id, 'network_id' => $network->id, 'user_id' => $user->id]);
        $transactionType = TransactionType::create(['type' => 'EXPENSE']);
        $budget = MonthlySubBudget::create(['user_id' => $user->id, 'year' => 2026, 'month' => 12, 'name' => 'Comida', 'planned_amount' => 1000, 'category_id' => $category->id, 'card_id' => $card->id, 'active' => true]);

        return compact('user', 'category', 'card', 'transactionType', 'budget');
    }

    private function transaction(array $fixtures, string $concept, float $amount = -100): Transaction
    {
        return Transaction::create(['concept' => $concept, 'amount' => $amount, 'transaction_date' => '2026-12-10', 'accounting_date' => '2026-12-10', 'category_id' => $fixtures['category']->id, 'type_id' => $fixtures['transactionType']->id, 'card_id' => $fixtures['card']->id, 'user_id' => $fixtures['user']->id]);
    }

    public function test_compact_index_omits_transactions_and_returns_metrics(): void
    {
        $data = $this->fixtures();
        $transaction = $this->transaction($data, 'Mercado', -250);
        MonthlySubBudgetTransaction::create(['monthly_sub_budget_id' => $data['budget']->id, 'transaction_id' => $transaction->id]);

        $response = $this->actingAs($data['user'])->getJson('/api/monthly-sub-budgets?year=2026&month=12&include_transactions=0');

        $response->assertOk()->assertJsonPath('data.0.transactions_count', 1)->assertJsonPath('data.0.spent_amount', 250)->assertJsonMissingPath('data.0.transactions');

        $this->actingAs($data['user'])->getJson('/api/monthly-sub-budgets?year=2026&month=12')
            ->assertOk()->assertJsonCount(1, 'data.0.transactions');
    }

    public function test_linked_transactions_are_paginated_filtered_and_owned(): void
    {
        $data = $this->fixtures();
        foreach (range(1, 11) as $index) {
            $transaction = $this->transaction(
                $data,
                $index === 1 ? 'Super %_ \\ literal' : "Compra {$index}",
                $index === 1 ? -101 : -100,
            );
            MonthlySubBudgetTransaction::create(['monthly_sub_budget_id' => $data['budget']->id, 'transaction_id' => $transaction->id]);
        }

        $this->actingAs($data['user'])->getJson("/api/monthly-sub-budgets/{$data['budget']->id}/transactions?per_page=10")
            ->assertOk()->assertJsonPath('data.total', 11)->assertJsonCount(10, 'data.data');

        $this->actingAs($data['user'])->getJson("/api/monthly-sub-budgets/{$data['budget']->id}/transactions?concept=%25")
            ->assertOk()->assertJsonPath('data.total', 1);

        $this->actingAs($data['user'])->getJson("/api/monthly-sub-budgets/{$data['budget']->id}/transactions?concept=%5F")
            ->assertOk()->assertJsonPath('data.total', 1);

        $this->actingAs($data['user'])->getJson("/api/monthly-sub-budgets/{$data['budget']->id}/transactions?concept=%5C")
            ->assertOk()->assertJsonPath('data.total', 1);

        $this->actingAs($data['user'])->getJson("/api/monthly-sub-budgets/{$data['budget']->id}/transactions?amount_min=100&amount_max=100")
            ->assertOk()->assertJsonPath('data.total', 10);

        $this->actingAs($data['user'])->getJson("/api/monthly-sub-budgets/{$data['budget']->id}/transactions?amount_min=101&amount_max=100")
            ->assertUnprocessable();

        $this->actingAs($data['user'])->getJson("/api/monthly-sub-budgets/{$data['budget']->id}/transactions?page=0")
            ->assertUnprocessable();
    }

    public function test_foreign_pivot_transaction_is_never_listed_or_detached(): void
    {
        $data = $this->fixtures();
        $foreignUser = User::factory()->create();
        $foreignTransaction = Transaction::create([
            'concept' => 'Movimiento ajeno',
            'amount' => -120,
            'transaction_date' => '2026-12-10',
            'accounting_date' => '2026-12-10',
            'category_id' => $data['category']->id,
            'type_id' => $data['transactionType']->id,
            'card_id' => $data['card']->id,
            'user_id' => $foreignUser->id,
        ]);
        MonthlySubBudgetTransaction::create([
            'monthly_sub_budget_id' => $data['budget']->id,
            'transaction_id' => $foreignTransaction->id,
        ]);

        $this->actingAs($data['user'])->getJson("/api/monthly-sub-budgets/{$data['budget']->id}/transactions")
            ->assertOk()->assertJsonPath('data.total', 0);
        $this->actingAs($data['user'])->getJson('/api/monthly-sub-budgets?year=2026&month=12')
            ->assertOk()->assertJsonPath('data.0.transactions', []);
        $this->actingAs($data['user'])->deleteJson("/api/monthly-sub-budgets/{$data['budget']->id}/transactions/{$foreignTransaction->id}")
            ->assertNotFound();
        $this->assertDatabaseHas('monthly_sub_budget_transactions', ['monthly_sub_budget_id' => $data['budget']->id, 'transaction_id' => $foreignTransaction->id]);
    }

    public function test_rejects_foreign_cards_and_card_type_mismatches(): void
    {
        $data = $this->fixtures();
        $foreignUser = User::factory()->create();
        $credit = AccountType::create(['type' => 'CREDIT']);
        $foreignCard = Card::create([
            'numbers' => '9999', 'color' => '#ffffff', 'type_id' => $credit->id,
            'bank_id' => $data['card']->bank_id, 'network_id' => $data['card']->network_id,
            'user_id' => $foreignUser->id,
        ]);

        $this->actingAs($data['user'])->getJson("/api/monthly-sub-budgets/{$data['budget']->id}/transactions?card_type_id=1&card_id={$foreignCard->id}")
            ->assertUnprocessable();
        $this->actingAs($data['user'])->getJson("/api/monthly-sub-budgets/{$data['budget']->id}/transactions?card_type_id={$credit->id}&card_id={$data['card']->id}")
            ->assertUnprocessable();
    }

    public function test_foreign_budget_and_unlinked_transaction_are_not_exposed_or_detached(): void
    {
        $data = $this->fixtures();
        $other = User::factory()->create();
        $transaction = $this->transaction($data, 'Mercado');

        $this->actingAs($other)->getJson("/api/monthly-sub-budgets/{$data['budget']->id}/transactions")->assertForbidden();
        $this->actingAs($data['user'])->deleteJson("/api/monthly-sub-budgets/{$data['budget']->id}/transactions/{$transaction->id}")->assertNotFound();
    }

    public function test_detaching_a_link_updates_the_compact_summary_without_deleting_the_transaction(): void
    {
        $data = $this->fixtures();
        $transaction = $this->transaction($data, 'Mercado', -250);
        MonthlySubBudgetTransaction::create(['monthly_sub_budget_id' => $data['budget']->id, 'transaction_id' => $transaction->id]);

        $this->actingAs($data['user'])->deleteJson("/api/monthly-sub-budgets/{$data['budget']->id}/transactions/{$transaction->id}")
            ->assertOk()->assertJsonPath('data.transactions_count', 0)->assertJsonPath('data.spent_amount', 0);

        $this->assertDatabaseHas('transactions', ['id' => $transaction->id]);
        $this->assertDatabaseMissing('monthly_sub_budget_transactions', ['monthly_sub_budget_id' => $data['budget']->id, 'transaction_id' => $transaction->id]);
    }

    public function test_detach_rolls_back_when_adjustment_recalculation_fails(): void
    {
        $data = $this->fixtures();
        $linked = $this->transaction($data, 'Mercado', -250);
        $adjustment = $this->transaction($data, 'Presupuesto Comida', -750);
        $data['budget']->update(['adjustment_transaction_id' => $adjustment->id]);
        MonthlySubBudgetTransaction::create(['monthly_sub_budget_id' => $data['budget']->id, 'transaction_id' => $linked->id]);

        Transaction::updating(function (Transaction $transaction) use ($adjustment) {
            if ($transaction->is($adjustment)) {
                throw new \RuntimeException('Fallo deliberado al recalcular');
            }
        });

        try {
            $this->withoutExceptionHandling();
            $this->actingAs($data['user'])->deleteJson("/api/monthly-sub-budgets/{$data['budget']->id}/transactions/{$linked->id}");
            $this->fail('La desvinculación debía propagar el fallo de recálculo.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Fallo deliberado al recalcular', $exception->getMessage());
        } finally {
            Transaction::flushEventListeners();
        }

        $this->assertDatabaseHas('monthly_sub_budget_transactions', ['monthly_sub_budget_id' => $data['budget']->id, 'transaction_id' => $linked->id]);
    }
}
