<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('icon')->nullable();
            $table->string('color')->nullable();
            $table->foreignId('parent_id')
                ->nullable()
                ->constrained('categories')
                ->cascadeOnDelete();
            $table->foreignId('family_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->softDeletes();

            // NULL values are never equal in a unique index, so deleted categories do not reserve their names.
            $table->boolean('is_active')->nullable()->virtualAs('CASE WHEN deleted_at IS NULL THEN 1 END');

            $table->unique(['name', 'family_id', 'parent_id', 'is_active'], 'cat_family_parent_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('categories');
    }
};
