<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('account_requests', function (Blueprint $table): void {
            $table->string('decision', 16)->nullable()->after('handled_at');
            $table->foreignId('handled_by')->nullable()->after('decision')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('account_requests', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('handled_by');
            $table->dropColumn('decision');
        });
    }
};
