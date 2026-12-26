<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_settings', function (Blueprint $table): void {
            $table->string('key', 64)->primary();
            $table->string('value');
            $table->timestamps();
        });

        Schema::create('admin_audit_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 64);
            $table->string('summary', 500);
            $table->timestamp('created_at');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('suspended_at')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->unsignedInteger('session_version')->default(0);
            // Invited as a new customer and yet to connect their own organisation.
            $table->boolean('awaiting_own_organisation')->default(false);
        });

        Schema::table('organisations', function (Blueprint $table): void {
            $table->timestamp('suspended_at')->nullable();
        });

        // An invitation without an organisation is for a new customer, who connects their own.
        Schema::table('invitations', function (Blueprint $table): void {
            $table->unsignedBigInteger('organisation_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('invitations')->whereNull('organisation_id')->delete();
        Schema::table('invitations', function (Blueprint $table): void {
            $table->unsignedBigInteger('organisation_id')->nullable(false)->change();
        });
        Schema::table('organisations', fn (Blueprint $table) => $table->dropColumn('suspended_at'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['suspended_at', 'last_login_at', 'session_version', 'awaiting_own_organisation']));
        Schema::dropIfExists('admin_audit_entries');
        Schema::dropIfExists('app_settings');
    }
};
