<?php

namespace App\Mcp\Resources;

use Laravel\Mcp\Response;
use Laravel\Mcp\Server\AppResource;
use Laravel\Mcp\Server\Attributes\AppMeta;
use Laravel\Mcp\Server\Attributes\Description;

/**
 * The page itself holds no data; it renders the results of show_review_table and calls tools as the user.
 */
#[Description('Interactive table for reviewing expense lines.')]
#[AppMeta]
class ReviewTableApp extends AppResource
{
    public function handle(): Response
    {
        return Response::view('mcp.review-table-app', ['title' => __('Expense review')]);
    }
}
