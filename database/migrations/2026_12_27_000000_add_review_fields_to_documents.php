<?php

use App\Models\Document;
use App\Models\DocumentExtraction;
use App\Services\Documents\DocumentFields;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TEXT = ['kind', 'supplier_name', 'supplier_tax_number', 'supplier_qst_number', 'invoice_number', 'amounts_include_tax'];

    private const AMOUNTS = ['subtotal', 'gst', 'hst', 'pst', 'qst', 'tip', 'rounding', 'total'];

    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            foreach (self::TEXT as $column) {
                $table->string($column)->nullable();
            }
            $table->date('document_date')->nullable();
            $table->date('due_date')->nullable();
            $table->string('currency_code', 3)->nullable();
            foreach (self::AMOUNTS as $column) {
                $table->decimal($column, 15, 4)->nullable();
            }

            // Comparable forms of the supplier and number, for finding duplicates.
            $table->string('supplier_key')->nullable();
            $table->string('invoice_key')->nullable();

            $table->unsignedInteger('revision')->default(0);
            $table->timestamp('edited_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();

            $table->index(['organisation_id', 'supplier_key']);
        });

        Schema::create('document_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('document_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->string('description', 1000)->nullable();
            $table->decimal('quantity', 15, 4)->nullable();
            $table->decimal('unit_amount', 15, 4)->nullable();
            $table->decimal('line_amount', 15, 4)->nullable();
            $table->timestamps();
        });

        // Documents read before this migration get their fields from the latest reading.
        Document::withoutGlobalScopes()->lazyById()->each(function (Document $document): void {
            $data = DocumentExtraction::withoutGlobalScopes()
                ->where('document_id', $document->id)
                ->whereNotNull('data')
                ->latest('id')
                ->first()?->data;

            if ($data !== null) {
                app(DocumentFields::class)->applyReading($document, $data);
            }
        });
    }

    public function down(): void
    {
        // The reviewed values are about to be dropped, so nothing may stay marked as reviewed.
        DB::table('documents')->where('status', 'ready')->update(['status' => 'needs_review']);

        Schema::dropIfExists('document_lines');

        Schema::table('documents', function (Blueprint $table) {
            $table->dropIndex(['organisation_id', 'supplier_key']);
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn([
                ...self::TEXT, ...self::AMOUNTS, 'document_date', 'due_date', 'currency_code',
                'supplier_key', 'invoice_key', 'revision', 'edited_at', 'reviewed_at',
            ]);
        });
    }
};
