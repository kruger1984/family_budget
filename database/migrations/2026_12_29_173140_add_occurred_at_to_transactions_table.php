<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table): void {
            $table->dateTime('occurred_at')->nullable()->after('description');
        });

        DB::update('UPDATE transactions SET occurred_at = COALESCE(created_at, updated_at, ?)', [now()]);

        Schema::table('transactions', function (Blueprint $table): void {
            $table->dateTime('occurred_at')->nullable(false)->change();
            $table->index('occurred_at');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table): void {
            $table->dropIndex(['occurred_at']);
            $table->dropColumn('occurred_at');
        });
    }
};
