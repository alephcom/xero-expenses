<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('line_reviews', function (Blueprint $table): void {
            $table->timestamp('invoicing_push_pending_at')->nullable()->after('xero_billable_link_id');
        });
    }

    public function down(): void
    {
        Schema::table('line_reviews', function (Blueprint $table): void {
            $table->dropColumn('invoicing_push_pending_at');
        });
    }
};
