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
            // Changes with every edit, so finishing an older push can't be taken for finishing the latest one.
            $table->uuid('invoicing_push_token')->nullable()->after('invoicing_push_pending_at');
        });
    }

    public function down(): void
    {
        Schema::table('line_reviews', function (Blueprint $table): void {
            $table->dropColumn(['invoicing_push_pending_at', 'invoicing_push_token']);
        });
    }
};
