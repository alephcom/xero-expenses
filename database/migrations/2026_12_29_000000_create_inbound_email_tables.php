<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbound_addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained()->cascadeOnDelete();
            $table->string('token', 64)->unique();
            $table->timestamp('disabled_at')->nullable();
            $table->timestamps();
        });

        Schema::create('allowed_senders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained()->cascadeOnDelete();
            // An email address, or a whole domain.
            $table->string('value', 191);
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['organisation_id', 'value']);
        });

        Schema::create('inbound_emails', function (Blueprint $table) {
            $table->id();
            // Null when the recipient matched no active address.
            $table->foreignId('organisation_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('delivery_key', 191)->unique();
            $table->string('recipient');
            $table->string('envelope_from')->nullable();
            $table->string('header_from')->nullable();
            $table->string('subject')->nullable();
            $table->string('message_id')->nullable();
            $table->text('auth_results')->nullable();
            $table->string('status');
            $table->string('reason')->nullable();
            $table->string('raw_path');
            $table->unsignedBigInteger('size');
            $table->foreignId('released_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('released_at')->nullable();
            $table->timestamps();

            $table->index(['organisation_id', 'status']);
            $table->index(['organisation_id', 'created_at']);
        });

        Schema::create('inbound_email_parts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('inbound_email_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('name');
            $table->string('mime', 150);
            $table->unsignedBigInteger('size');
            $table->char('sha256', 64);
            $table->string('outcome');
            $table->string('reason')->nullable();
            $table->foreignId('document_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['inbound_email_id', 'position']);
            $table->index(['organisation_id', 'sha256']);
        });

        Schema::table('documents', function (Blueprint $table) {
            $table->foreignId('inbound_email_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('inbound_email_id');
        });

        Schema::dropIfExists('inbound_email_parts');
        Schema::dropIfExists('inbound_emails');
        Schema::dropIfExists('allowed_senders');
        Schema::dropIfExists('inbound_addresses');
    }
};
