<?php

namespace App\Enums;

/** One part of a line review to send to Xero, for when only that part was agreed to. */
enum LineReviewPush: string
{
    case Invoicing = 'invoicing';
    case Note = 'note';
}
