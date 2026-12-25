<?php

namespace App\Services\Documents\Extraction;

/**
 * Every value is a required string, with "" meaning "not on the document": the API limits how many
 * nullable (union) fields a strict schema may have.
 */
final class ExtractionSchema
{
    public const KINDS = ['receipt', 'invoice', 'credit_note', 'statement', 'other'];

    public const FIELDS = [
        'supplier_name' => 'Business that issued the document',
        'supplier_tax_number' => 'GST/HST registration number, e.g. 123456789 RT 0001',
        'supplier_qst_number' => 'QST registration number, e.g. 1234567890 TQ 0001',
        'invoice_number' => 'Invoice or receipt number',
        'document_date' => 'Date of the document as YYYY-MM-DD',
        'due_date' => 'Payment due date as YYYY-MM-DD',
        'currency' => 'ISO 4217 code, e.g. CAD',
        'subtotal' => 'Total before tax',
        'gst' => 'GST (TPS)',
        'hst' => 'HST (TVH)',
        'pst' => 'PST or RST',
        'qst' => 'QST (TVQ)',
        'tip' => 'Tip or gratuity',
        'rounding' => 'Cash rounding adjustment, negative if it lowers the total',
        'total' => 'Amount paid or payable',
        'notes' => 'Anything unreadable or uncertain',
    ];

    public const LINE_FIELDS = [
        'description' => 'What was bought',
        'quantity' => 'Quantity',
        'unit_amount' => 'Price per unit',
        'amount' => 'Line total as printed',
    ];

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        $string = fn (string $description): array => ['type' => 'string', 'description' => $description];

        return self::object([
            'kind' => ['type' => 'string', 'enum' => self::KINDS],
            'documents_in_file' => ['type' => 'integer', 'description' => 'Number of separate receipts or invoices in the file'],
            ...array_map($string, self::FIELDS),
            'amounts_include_tax' => ['type' => 'string', 'enum' => ['yes', 'no', 'unknown'], 'description' => 'Whether the line amounts already include tax'],
            'lines' => ['type' => 'array', 'items' => self::object(array_map($string, self::LINE_FIELDS))],
        ]);
    }

    /**
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    private static function object(array $properties): array
    {
        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => array_keys($properties),
            'additionalProperties' => false,
        ];
    }
}
