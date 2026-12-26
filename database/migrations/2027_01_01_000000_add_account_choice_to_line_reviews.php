<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('line_reviews', function (Blueprint $table): void {
            $table->uuid('chosen_account_id')->nullable();
        });

        Schema::table('xero_accounts', function (Blueprint $table): void {
            $table->boolean('is_archived')->default(false);
        });

        // Null until the next sync, and unknown counts as paid.
        Schema::table('xero_transactions', function (Blueprint $table): void {
            $table->boolean('has_payments')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('line_reviews', fn (Blueprint $table) => $table->dropColumn('chosen_account_id'));
        Schema::table('xero_accounts', fn (Blueprint $table) => $table->dropColumn('is_archived'));
        Schema::table('xero_transactions', fn (Blueprint $table) => $table->dropColumn('has_payments'));
    }
};
