<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table): void {
            $table->string('type')->default('expense')->after('name');
        });

        // A root category and its children share the type used by most of their transactions.
        $incomeRootIds = DB::table('transactions')
            ->join('categories', 'categories.id', '=', 'transactions.category_id')
            ->whereIn('transactions.type', ['income', 'expense'])
            ->selectRaw('COALESCE(categories.parent_id, categories.id) as root_id')
            ->groupBy('root_id')
            ->havingRaw("SUM(transactions.type = 'income') > SUM(transactions.type = 'expense')")
            ->pluck('root_id');

        foreach ($incomeRootIds->chunk(500) as $rootIds) {
            DB::table('categories')
                ->where(fn (Builder $query) => $query->whereIn('id', $rootIds)->orWhereIn('parent_id', $rootIds))
                ->update(['type' => 'income']);
        }
    }

    public function down(): void
    {
        Schema::table('categories', function (Blueprint $table): void {
            $table->dropColumn('type');
        });
    }
};
