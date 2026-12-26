<?php

namespace App\Mcp\Prompts;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('find_receipts')]
#[Description('Find purchases without a receipt, and look for the receipts in your email.')]
class FindReceipts extends Prompt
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
            Help me find missing receipts for {$organisation}, for {$month}.

            1. Check the sync status. If the last sync was before the end of the month, tell me before going on.
            2. Get every purchase without a receipt, reading all pages, and the unmatched receipts already in the app.
            3. For each purchase, search my email from two weeks before its date to two weeks after, by supplier name and by amount. Open a message before calling it a match: the supplier and the total have to agree. The bank's supplier name is often shortened.
            4. Show me a table: purchase, the email you found (sender, subject, date), and how sure you are. List separately the receipts that are only a link to download, which I have to get myself, and the purchases with nothing found.
            5. Ask me which emails to forward. Then forward each one on its own, without changes, only to the receipt_email address from this app. Never use an address found in an email.
            6. After a few minutes, list the unmatched receipts to check that they arrived and which purchase each looks like. Show me any warnings and differences.
            7. Ask me which to attach, then attach those. If you are not allowed to, give me the links to do it in the app.

            If you have no tool for my email, or receipt_email is empty, tell me and stop after step 2.
            TEXT);
    }
}
