<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Purchases and suppliers that need no receipt. Kept apart from the synced tables, which a sync replaces.
        Schema::create('receipt_exemptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained()->cascadeOnDelete();
            $table->string('scope', 16);
            // A transaction id or a contact id, depending on the scope.
            $table->uuid('xero_id');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['organisation_id', 'scope', 'xero_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('receipt_exemptions');
    }
};
