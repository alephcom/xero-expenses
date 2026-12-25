<?php

use App\Enums\McpAccess;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organisations', function (Blueprint $table) {
            // Off until an admin opts in: connecting an assistant sends expense data to its provider.
            $table->string('mcp_access', 16)->default(McpAccess::Off->value);
        });

        Schema::create('mcp_audit_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('client_name')->nullable();
            $table->string('tool', 64);
            $table->string('summary');
            $table->json('details');
            $table->timestamp('created_at');

            $table->index(['organisation_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_audit_entries');

        Schema::table('organisations', function (Blueprint $table) {
            $table->dropColumn('mcp_access');
        });
    }
};
