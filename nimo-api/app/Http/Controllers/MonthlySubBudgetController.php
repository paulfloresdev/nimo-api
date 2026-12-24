<?php

namespace App\Http\Controllers;

use App\Models\Card;
use App\Models\MonthlySubBudget;
use App\Models\MonthlySubBudgetTransaction;
use App\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class MonthlySubBudgetController extends Controller
{
    public function index(Request $request)
    {
        $validated = $request->validate([
            'year' => 'required|integer|min:2000|max:2100',
            'month' => 'required|integer|min:1|max:12',
            'include_transactions' => 'sometimes|boolean',
        ]);

        $query = MonthlySubBudget::where('user_id', $request->user()->id)
            ->where('year', $validated['year'])
            ->where('month', $validated['month'])
            ->orderBy('name');

        if ($request->boolean('include_transactions', true)) {
            $query->with([
                'transactions' => function ($transactions) use ($request) {
                    $transactions
                        ->where('transactions.user_id', $request->user()->id)
                        ->without('user')
                        ->with([
                            'category',
                            'type',
                            'card' => fn ($card) => $card->without('user')->with(['bank', 'network', 'type']),
                        ]);
                },
            ]);
        } else {
            $query->without('adjustmentTransaction')->withSummaryMetrics();
        }

        $items = $query->get();

        return response()->json([
            'message' => 'Consulta realizada exitosamente.',
            'data' => $items,
        ], 200);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'year' => 'required|integer|min:2000|max:2100',
            'month' => 'required|integer|min:1|max:12',
            'name' => 'required|string|max:64',
            'planned_amount' => ['required', 'numeric', 'min:0.01', 'regex:/^\d+(\.\d{1,2})?$/'],
            'category_id' => 'required|integer|exists:categories,id',
            'card_id' => 'required|integer|exists:cards,id',
        ]);

        $user = $request->user();
        $this->assertCardBelongsToUser($validated['card_id'], $user->id);

        $subBudget = DB::transaction(function () use ($validated, $user) {
            $subBudget = MonthlySubBudget::create([
                ...$validated,
                'user_id' => $user->id,
                'active' => true,
            ]);

            $adjustment = Transaction::create([
                'concept' => 'Presupuesto ' . $validated['name'],
                'amount' => $validated['planned_amount'] * -1,
                'transaction_date' => $this->endOfMonth($validated['year'], $validated['month']),
                'accounting_date' => $this->endOfMonth($validated['year'], $validated['month']),
                'place' => null,
                'notes' => 'Ajuste automatico de subpresupuesto mensual',
                'category_id' => $validated['category_id'],
                'type_id' => 2,
                'card_id' => $validated['card_id'],
                'user_id' => $user->id,
            ]);

            $subBudget->adjustment_transaction_id = $adjustment->id;
            $subBudget->save();

            return $subBudget->fresh();
        });

        return response()->json([
            'message' => 'Subpresupuesto creado exitosamente.',
            'data' => $subBudget,
        ], 201);
    }

    public function update(Request $request, MonthlySubBudget $monthlySubBudget)
    {
        $this->assertOwnsBudget($monthlySubBudget, $request->user()->id);

        $validated = $request->validate([
            'name' => 'required|string|max:64',
            'planned_amount' => ['required', 'numeric', 'min:0.01', 'regex:/^\d+(\.\d{1,2})?$/'],
            'category_id' => 'required|integer|exists:categories,id',
            'card_id' => 'required|integer|exists:cards,id',
            'active' => 'sometimes|boolean',
        ]);

        $this->assertCardBelongsToUser($validated['card_id'], $request->user()->id);

        $monthlySubBudget->update([
            ...$validated,
            'active' => $request->boolean('active', $monthlySubBudget->active),
        ]);
        $monthlySubBudget->recalculateAdjustment();

        return response()->json([
            'message' => 'Subpresupuesto actualizado exitosamente.',
            'data' => $monthlySubBudget->fresh(),
        ], 200);
    }

    public function destroy(Request $request, MonthlySubBudget $monthlySubBudget)
    {
        $this->assertOwnsBudget($monthlySubBudget, $request->user()->id);

        $validated = $request->validate([
            'delete_mode' => ['sometimes', Rule::in(['budget_only', 'delete_all', 'selected'])],
            'transaction_ids' => 'sometimes|array',
            'transaction_ids.*' => 'integer|exists:transactions,id',
        ]);

        $deleteMode = $validated['delete_mode'] ?? 'budget_only';
        $selectedIds = collect($validated['transaction_ids'] ?? []);

        DB::transaction(function () use ($monthlySubBudget, $deleteMode, $selectedIds, $request) {
            $linkedIds = $monthlySubBudget->transactions()
                ->pluck('transactions.id')
                ->push($monthlySubBudget->adjustment_transaction_id)
                ->filter()
                ->unique();

            $deleteIds = collect();

            if ($deleteMode === 'delete_all') {
                $deleteIds = $linkedIds;
            }

            if ($deleteMode === 'selected') {
                $deleteIds = $selectedIds->intersect($linkedIds);
            }

            if ($deleteMode === 'budget_only') {
                $deleteIds = collect([$monthlySubBudget->adjustment_transaction_id])->filter();
            }

            MonthlySubBudgetTransaction::where('monthly_sub_budget_id', $monthlySubBudget->id)->delete();
            $monthlySubBudget->delete();

            if ($deleteIds->isNotEmpty()) {
                Transaction::where('user_id', $request->user()->id)->whereIn('id', $deleteIds)->delete();
            }
        });

        return response()->json([
            'message' => 'Subpresupuesto eliminado exitosamente.',
        ], 200);
    }

    public function availableTransactions(Request $request, MonthlySubBudget $monthlySubBudget)
    {
        $this->assertOwnsBudget($monthlySubBudget, $request->user()->id);

        $transactions = Transaction::where('user_id', $request->user()->id)
            ->where('id', '!=', $monthlySubBudget->adjustment_transaction_id)
            ->where('type_id', 2)
            ->where('category_id', $monthlySubBudget->category_id)
            ->whereYear('accounting_date', $monthlySubBudget->year)
            ->whereMonth('accounting_date', $monthlySubBudget->month)
            ->whereDoesntHave('monthlySubBudgetLinks')
            ->with(['category', 'type', 'card.bank', 'card.network', 'card.type'])
            ->orderByDesc('accounting_date')
            ->get();

        return response()->json([
            'message' => 'Consulta realizada exitosamente.',
            'data' => $transactions,
        ], 200);
    }

    public function attachTransactions(Request $request, MonthlySubBudget $monthlySubBudget)
    {
        $this->assertOwnsBudget($monthlySubBudget, $request->user()->id);

        $validated = $request->validate([
            'transaction_ids' => 'required|array|min:1',
            'transaction_ids.*' => 'integer|exists:transactions,id',
        ]);

        $transactions = Transaction::where('user_id', $request->user()->id)
            ->whereIn('id', $validated['transaction_ids'])
            ->when($monthlySubBudget->adjustment_transaction_id, fn ($query, $id) => $query->where('id', '!=', $id))
            ->where('type_id', 2)
            ->where('category_id', $monthlySubBudget->category_id)
            ->whereYear('accounting_date', $monthlySubBudget->year)
            ->whereMonth('accounting_date', $monthlySubBudget->month)
            ->whereDoesntHave('monthlySubBudgetLinks')
            ->get();

        foreach ($transactions as $transaction) {
            MonthlySubBudgetTransaction::firstOrCreate([
                'monthly_sub_budget_id' => $monthlySubBudget->id,
                'transaction_id' => $transaction->id,
            ]);
        }

        $monthlySubBudget->recalculateAdjustment();

        return response()->json([
            'message' => 'Movimientos vinculados exitosamente.',
            'data' => $monthlySubBudget->fresh(),
        ], 200);
    }

    public function detachTransaction(Request $request, MonthlySubBudget $monthlySubBudget, Transaction $transaction)
    {
        $this->assertOwnsBudget($monthlySubBudget, $request->user()->id);

        abort_if($transaction->user_id !== $request->user()->id, 404);

        $summary = DB::transaction(function () use ($monthlySubBudget, $transaction, $request) {
            $lockedBudget = MonthlySubBudget::whereKey($monthlySubBudget->id)->lockForUpdate()->firstOrFail();
            $this->assertOwnsBudget($lockedBudget, $request->user()->id);

            $deleted = MonthlySubBudgetTransaction::where('monthly_sub_budget_id', $lockedBudget->id)
                ->where('transaction_id', $transaction->id)
                ->delete();

            abort_if($deleted === 0, 404, 'El movimiento no está vinculado a este subpresupuesto.');

            $lockedBudget->recalculateAdjustment();

            return $this->summaryFor($lockedBudget->id, $request->user()->id);
        });

        return response()->json([
            'message' => 'Movimiento desvinculado exitosamente.',
            'data' => $summary,
        ], 200);
    }

    public function linkedTransactions(Request $request, MonthlySubBudget $monthlySubBudget)
    {
        $this->assertOwnsBudget($monthlySubBudget, $request->user()->id);

        $validated = $request->validate([
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:1|max:100',
            'concept' => 'sometimes|nullable|string|max:64',
            'amount_min' => ['sometimes', 'nullable', 'numeric', 'min:0', 'regex:/^\d+(\.\d{1,2})?$/'],
            'amount_max' => ['sometimes', 'nullable', 'numeric', 'min:0', 'regex:/^\d+(\.\d{1,2})?$/'],
            'card_type_id' => ['sometimes', 'nullable', Rule::in([1, 2])],
            'card_id' => 'sometimes|nullable|integer',
        ]);

        if (isset($validated['amount_min'], $validated['amount_max'])
            && (float) $validated['amount_max'] < (float) $validated['amount_min']) {
            abort(422, 'El monto máximo debe ser mayor o igual al monto mínimo.');
        }

        if (isset($validated['card_id']) && ! isset($validated['card_type_id'])) {
            abort(422, 'Selecciona el tipo de tarjeta antes de seleccionar una tarjeta.');
        }

        if (isset($validated['card_id'])) {
            $card = Card::where('id', $validated['card_id'])
                ->where('user_id', $request->user()->id)
                ->first();
            abort_if(! $card || $card->type_id !== (int) $validated['card_type_id'], 422, 'La tarjeta no es válida para el tipo seleccionado.');
        }

        $transactions = $monthlySubBudget->transactions()
            ->where('transactions.user_id', $request->user()->id)
            ->when($monthlySubBudget->adjustment_transaction_id, fn ($query, $id) => $query->where('transactions.id', '!=', $id))
            ->when(filled($validated['concept'] ?? null), function ($query) use ($validated) {
                $escaped = strtr(trim($validated['concept']), ['!' => '!!', '%' => '!%', '_' => '!_']);
                $query->whereRaw("transactions.concept LIKE ? ESCAPE '!'", ["%{$escaped}%"]);
            })
            ->when(isset($validated['amount_min']), fn ($query) => $query->whereRaw('ABS(transactions.amount) >= CAST(? AS DECIMAL(20, 2))', [(float) $validated['amount_min']]))
            ->when(isset($validated['amount_max']), fn ($query) => $query->whereRaw('ABS(transactions.amount) <= CAST(? AS DECIMAL(20, 2))', [(float) $validated['amount_max']]))
            ->when(isset($validated['card_type_id']), fn ($query) => $query->whereHas('card', fn ($card) => $card->where('type_id', $validated['card_type_id'])))
            ->when(isset($validated['card_id']), fn ($query) => $query->where('transactions.card_id', $validated['card_id']))
            ->without('user')
            ->with([
                'category',
                'type',
                'card' => fn ($query) => $query->without('user')->with(['bank', 'network', 'type']),
            ])
            ->orderByDesc('transactions.accounting_date')
            ->orderByDesc('transactions.id')
            ->paginate($validated['per_page'] ?? 10, ['*'], 'page', $validated['page'] ?? 1);

        return response()->json([
            'message' => 'Consulta realizada exitosamente.',
            'data' => $transactions,
        ], 200);
    }

    public function recalculate(Request $request, MonthlySubBudget $monthlySubBudget)
    {
        $this->assertOwnsBudget($monthlySubBudget, $request->user()->id);

        $monthlySubBudget->recalculateAdjustment();

        return response()->json([
            'message' => 'Subpresupuesto recalculado exitosamente.',
            'data' => $monthlySubBudget->fresh(),
        ], 200);
    }

    private function assertOwnsBudget(MonthlySubBudget $monthlySubBudget, int $userId): void
    {
        abort_if($monthlySubBudget->user_id !== $userId, 403, 'No tienes permisos para este subpresupuesto.');
    }

    private function assertCardBelongsToUser(int $cardId, int $userId): void
    {
        abort_if(!Card::where('id', $cardId)->where('user_id', $userId)->exists(), 422, 'La tarjeta no pertenece al usuario actual.');
    }

    private function summaryFor(int $budgetId, int $userId): MonthlySubBudget
    {
        return MonthlySubBudget::where('id', $budgetId)
            ->where('user_id', $userId)
            ->with('adjustmentTransaction')
            ->withSummaryMetrics()
            ->firstOrFail();
    }

    private function endOfMonth(int $year, int $month): string
    {
        return Carbon::create($year, $month, 1)->endOfMonth()->toDateString();
    }
}
