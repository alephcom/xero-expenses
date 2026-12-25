<?php

namespace App\Enums;

/** One part of a line review to send to Xero, for when only that part was agreed to. */
enum LineReviewPush: string
{
    case Invoicing = 'invoicing';
    case Note = 'note';

    /** The line review column that holds why sending this part failed. */
    public function errorColumn(): string
    {
        return match ($this) {
            self::Invoicing => 'xero_push_error',
            self::Note => 'xero_note_push_error',
        };
    }

    /** @return list<self> the parts to send: one, or all of them for null */
    public static function parts(?self $only): array
    {
        return $only === null ? self::cases() : [$only];
    }
}
