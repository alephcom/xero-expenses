<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per spend money transaction or bill, whatever it is coded to, for matching receipts.
        Schema::create('xero_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained()->cascadeOnDelete();
            $table->uuid('xero_transaction_id');
            $table->string('source_kind', 16);
            $table->date('occurred_on');
            $table->decimal('total', 15, 4);
            $table->decimal('total_tax', 15, 4)->nullable();
            $table->string('currency_code', 3);
            $table->uuid('xero_contact_id')->nullable();
            $table->string('reference', 500)->nullable();
            $table->string('status', 32)->nullable();
            $table->boolean('has_attachments')->default(false);
            $table->boolean('is_reconciled')->nullable();
            $table->timestamp('xero_updated_at')->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();

            $table->unique(['organisation_id', 'xero_transaction_id']);
            $table->index(['organisation_id', 'occurred_on']);
        });

        Schema::create('xero_tax_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained()->cascadeOnDelete();
            $table->string('tax_type');
            $table->string('name');
            $table->decimal('effective_rate', 9, 4)->nullable();
            $table->json('components')->nullable();
            $table->string('status', 32)->nullable();
            $table->boolean('applies_to_expenses')->default(false);
            $table->timestamps();

            $table->unique(['organisation_id', 'tax_type']);
        });

        Schema::table('xero_accounts', function (Blueprint $table) {
            $table->string('tax_type')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('xero_accounts', function (Blueprint $table) {
            $table->dropColumn('tax_type');
        });
        Schema::dropIfExists('xero_tax_rates');
        Schema::dropIfExists('xero_transactions');
    }
};
