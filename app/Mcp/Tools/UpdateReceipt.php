<?php

namespace App\Mcp\Tools;

use App\Enums\McpAccess;
use App\Mcp\Support\ReceiptPresenter;
use App\Models\Organisation;
use App\Models\User;
use App\Services\Documents\DocumentEditor;
use App\Services\Documents\DocumentFields;
use App\Services\Documents\Extraction\ExtractionSchema;
use App\Services\Documents\StaleDocumentException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('update_receipt')]
#[Description('Correct what was read from a receipt that is not attached yet. Only this app changes; nothing is sent to Xero. Only the values given change; an empty string clears one. Use values the user gave you or that you can see on the receipt itself, never the purchase\'s own values just to make them agree.')]
#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class UpdateReceipt extends OrganisationTool
{
    public function __construct(
        private readonly DocumentEditor $editor,
        private readonly DocumentFields $fields,
        private readonly ReceiptPresenter $receipts,
    ) {}

    protected function requiredAccess(): McpAccess
    {
        return McpAccess::Review;
    }

    protected function ability(): string
    {
        return 'manageDocuments';
    }

    public function schema(JsonSchema $schema): array
    {
        $values = [];
        foreach (DocumentFields::TEXT as $key) {
            $values[$key] = $schema->string()->max(255);
        }
        $values['kind'] = $schema->string()->enum(ExtractionSchema::KINDS);
        $values['amounts_include_tax'] = $schema->string()->enum(['yes', 'no', 'unknown'])
            ->description('Whether the line amounts on the receipt include tax.');
        foreach (DocumentFields::DATES as $key) {
            $values[$key] = $schema->string()->description('YYYY-MM-DD.');
        }
        $values['currency'] = $schema->string()->description('Three-letter code such as CAD.');
        foreach (DocumentFields::AMOUNTS as $key) {
            $values[$key] = $schema->string()->description('An amount such as 1234.50.');
        }

        return [
            'organisation' => $this->organisationSchema($schema),
            'receipt_id' => $schema->string()->description('receipt_id from list_unmatched_receipts.')->required(),
            ...$values,
        ];
    }

    protected function run(Request $request, Organisation $organisation, User $user): Response|ResponseFactory
    {
        $input = $request->validate([
            'receipt_id' => ['required', 'string'],
            ...array_fill_keys(DocumentFields::TEXT, ['nullable', 'string', 'max:255']),
            'kind' => ['nullable', Rule::in(ExtractionSchema::KINDS)],
            'amounts_include_tax' => ['nullable', Rule::in(['yes', 'no', 'unknown'])],
            ...$this->fields->valueRules(),
        ]);
        $values = array_diff_key($input, ['receipt_id' => true]);

        if ($values === []) {
            throw ValidationException::withMessages(['receipt_id' => 'Give at least one value to change.']);
        }

        $document = $this->receipts->findOpen($organisation, $input['receipt_id']);

        try {
            $this->editor->save(
                $document,
                $this->fields->cleanForm([...$this->fields->formFrom($document), ...$values]),
                $this->fields->linesFrom($document),
                $document->revision,
                $user,
            );
        } catch (StaleDocumentException) {
            throw ValidationException::withMessages(['receipt_id' => 'Nothing was changed, because someone else changed this receipt at the same time. List the receipts again.']);
        }

        $this->audit($organisation, $user, __('Receipt values changed'), ['receipt_id' => $document->public_id, 'values' => $values]);

        return Response::structured(['status' => 'saved', 'receipt' => $this->receipts->present($organisation, $document)]);
    }
}
