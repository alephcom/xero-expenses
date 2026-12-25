<?php

use App\Exceptions\XeroReauthorizationRequiredException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('line_reviews', function (Blueprint $table): void {
            // From here on xero_push_error is only about the invoicing details.
            $table->text('xero_note_push_error')->nullable()->after('xero_push_error');
        });

        // Existing errors came from sending everything, so they are about both.
        DB::table('line_reviews')->whereNotNull('xero_push_error')
            ->update(['xero_note_push_error' => DB::raw('xero_push_error')]);
    }

    public function down(): void
    {
        // Reconnecting Xero retries the whole line by this message, so it goes before any other error.
        DB::table('line_reviews')->whereNotNull('xero_note_push_error')
            ->where(fn ($q) => $q->whereNull('xero_push_error')
                ->orWhere('xero_note_push_error', XeroReauthorizationRequiredException::MESSAGE))
            ->update(['xero_push_error' => DB::raw('xero_note_push_error')]);

        Schema::table('line_reviews', function (Blueprint $table): void {
            $table->dropColumn('xero_note_push_error');
        });
    }
};
