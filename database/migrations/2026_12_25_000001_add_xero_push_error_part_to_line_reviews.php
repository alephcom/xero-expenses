<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('line_reviews', function (Blueprint $table) {
            // Which part of the push failed (see LineReviewPush); null means all of it.
            $table->string('xero_push_error_part', 16)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('line_reviews', function (Blueprint $table) {
            $table->dropColumn('xero_push_error_part');
        });
    }
};
