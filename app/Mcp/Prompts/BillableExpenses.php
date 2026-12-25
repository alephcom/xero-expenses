<?php

namespace App\Mcp\Prompts;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('billable_expenses')]
#[Description('Find expenses that should be invoiced to customers and suggest who to bill.')]
class BillableExpenses extends Prompt
{
    public function arguments(): array
    {
        return [
            new Argument('organisation', 'Organisation name. Leave out to be asked.'),
            new Argument('month', 'Month as YYYY-MM. Leave out for last month.'),
        ];
    }

    public function handle(Request $request): Response
    {
        $input = $request->validate([
            'organisation' => ['nullable', 'string', 'max:255'],
            'month' => ['nullable', 'date_format:Y-m'],
        ]);
        $organisation = $input['organisation'] ?? 'the organisation I choose (ask me if there is more than one)';
        $month = $input['month'] ?? 'last month';

        return Response::text(<<<TEXT
            Help me find expenses to invoice to customers for {$organisation}, for {$month}.

            1. List the lines already flagged for invoicing that have no customer yet.
            2. From the rest, pick lines that look billable: the description or reference names a customer, or similar lines were linked to one before.
            3. Look up each suggested customer in the contacts, and show me a table with the line, amount, suggested customer and your reason. Say when you are unsure.
            4. Ask me which suggestions to apply, then preview and confirm those changes with me.
            TEXT);
    }
}
