<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\Currency;
use App\Enums\TransactionType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\GetTransactionsRequest;
use App\Http\Requests\Api\TransactionRequest;
use App\Http\Resources\Api\TransactionResource;
use App\Models\Account;
use App\Models\Transaction;
use App\QueryFilters\Account as FilterAccount;
use App\QueryFilters\Category;
use App\QueryFilters\DateRange;
use App\QueryFilters\Sort;
use App\QueryFilters\Type;
use App\Support\Http\ApiResponse;
use App\Support\ValueObjects\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class TransactionController extends Controller
{
    use AuthorizesRequests;

    /**
     * Retries for deadlocks between transactions that touch the same accounts.
     */
    private const int DEADLOCK_ATTEMPTS = 3;

    public function index(GetTransactionsRequest $request): JsonResponse
    {
        $user = $request->user();
        $activeFamily = $request->attributes->get('active_family');

        $inContext = function (Builder $query) use ($user, $activeFamily): void {
            $query->whereNull('deleted_at')->where(function (Builder $q) use ($user, $activeFamily): void {
                $q->where('user_id', $user->id)
                    ->whereNull('family_id');

                if ($activeFamily) {
                    $q->orWhere('family_id', $activeFamily->id);
                }
            });
        };

        $query = Transaction::query()
            ->with([
                'category.parent',
                'user',
                // The sender of an incoming transfer may be inaccessible, so its name and balance must stay hidden.
                'account' => fn (Relation $relation) => $relation->where(function (Builder $q) use ($user): void {
                    $q->where(fn (Builder $personal) => $personal->where('user_id', $user->id)->whereNull('family_id'))
                        ->orWhereIn('family_id', $user->families()->select('families.id'));
                }),
            ])
            ->where(fn (Builder $q) => $q->whereHas('account', $inContext)->orWhereHas('targetAccount', $inContext));

        $transactions = resolve(Pipeline::class)
            ->send($query)
            ->through([
                FilterAccount::class,
                Category::class,
                Type::class,
                DateRange::class,
                Sort::class,
            ])
            ->thenReturn()
            ->paginate($request->integer('limit', 20));

        return ApiResponse::paginate(
            paginator: $transactions,
            data: TransactionResource::collection($transactions)->resolve(),
        );
    }

    /**
     * @throws Throwable
     */
    public function store(TransactionRequest $request): JsonResponse
    {
        $data = $this->withUtcDate($request->validated());

        $this->authorizeAccounts($data['account_id'], $data['target_account_id'] ?? null);

        $data['amount'] = new Money(
            $data['amount'],
            Currency::from($data['currency'])
        );

        $transaction = DB::transaction(
            fn (): Transaction => Transaction::query()->create([...$data, 'user_id' => $request->user()->id]),
            self::DEADLOCK_ATTEMPTS
        );

        return ApiResponse::success(
            data: TransactionResource::make($this->loadAccounts($transaction)),
            message: 'Transaction created successfully.',
            status: 201
        );
    }

    public function show(Transaction $transaction): JsonResponse
    {
        $this->authorize('view', $transaction);

        return ApiResponse::success(
            data: TransactionResource::make($transaction->load('user'))
        );
    }

    /**
     * @throws Throwable
     */
    public function update(TransactionRequest $request, Transaction $transaction): JsonResponse
    {
        $data = $this->withUtcDate($request->validated());

        $transaction = DB::transaction(function () use ($transaction, $data): Transaction {
            $transaction = $this->lockTransaction($transaction);

            $this->authorize('update', $transaction);
            $this->authorizeAccounts(
                $transaction->account_id,
                $transaction->target_account_id,
                $data['account_id'],
                $data['target_account_id'] ?? null,
            );

            $data['amount'] = new Money($data['amount'], Currency::from($data['currency']));

            $transaction->update($data);

            return $transaction;
        }, self::DEADLOCK_ATTEMPTS);

        return ApiResponse::success(
            data: TransactionResource::make($this->loadAccounts($transaction)),
            message: 'Transaction updated successfully',
        );
    }

    /**
     * @throws Throwable
     */
    public function destroy(Transaction $transaction): Response
    {
        DB::transaction(function () use ($transaction): void {
            $transaction = $this->lockTransaction($transaction);

            $this->authorize('delete', $transaction);
            $this->authorizeAccounts($transaction->account_id, $transaction->target_account_id);

            $transaction->delete();
        }, self::DEADLOCK_ATTEMPTS);

        return response()->noContent();
    }

    /**
     * Re-read the transaction under a lock so that concurrent requests do not revert the same balance twice.
     */
    private function lockTransaction(Transaction $transaction): Transaction
    {
        return Transaction::query()->lockForUpdate()->findOrFail($transaction->id);
    }

    /**
     * Eloquent drops the offset when it formats a date, so convert it to UTC first.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withUtcDate(array $data): array
    {
        if (isset($data['occurred_at'])) {
            $data['occurred_at'] = Date::parse($data['occurred_at'])->utc();
        }

        return $data;
    }

    private function loadAccounts(Transaction $transaction): Transaction
    {
        return $transaction->load(
            $transaction->type === TransactionType::Transfer ? ['user', 'account', 'targetAccount'] : ['user', 'account']
        );
    }

    /**
     * Ensure the user has access to every account whose balance the transaction affects.
     */
    private function authorizeAccounts(int|string|null ...$accountIds): void
    {
        foreach (Account::withTrashed()->findMany(array_filter($accountIds)) as $account) {
            $this->authorize('create', [Transaction::class, $account]);
        }
    }
}
