<?php

namespace App\Mcp\Prompts;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('month_end_review')]
#[Description('Work through the expense lines still to review for a month.')]
class MonthEndReview extends Prompt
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
            Help me finish the month-end expense review for {$organisation}, for {$month}.

            1. Check the sync status. If the last sync was before the end of the month, tell me before going on.
            2. Get every line that is not reviewed yet, reading all pages.
            3. Summarise them by account and by supplier, with a total per currency.
            4. List the lines that need a closer look and why: possible duplicates, amounts unusual for the supplier, missing descriptions, or an account that doesn't seem to fit.
            5. List changes that failed to reach Xero, if any.
            6. Ask me which lines to mark as reviewed. Don't mark any until I answer.
            TEXT);
    }
}
