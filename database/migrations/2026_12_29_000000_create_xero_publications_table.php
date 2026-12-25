<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('xero_publications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained()->cascadeOnDelete();
            // One per document: a retry or a new approval reuses the row.
            $table->foreignId('document_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('target_kind', 16);
            $table->string('xero_transaction_id', 64);
            $table->string('xero_attachment_id', 64)->nullable();
            $table->string('attachment_filename');
            $table->json('payload');
            $table->string('status', 16);
            $table->text('error')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at');
            $table->timestamps();

            $table->index(['organisation_id', 'xero_transaction_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('xero_publications');
    }
};
