<?php

namespace App\Support;

use Illuminate\Contracts\Database\Query\Builder;

class TextSearch
{
    /**
     * Match rows where any column contains the text, with % and _ taken literally. The escape character is
     * declared because SQLite has none by default, and isn't a backslash because databases quote that differently.
     *
     * @param  list<string>  $columns  trusted column names, never user input
     */
    public static function whereContains(Builder $query, array $columns, string $text): void
    {
        $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text).'%';

        $query->where(function (Builder $q) use ($columns, $pattern): void {
            foreach ($columns as $column) {
                $q->orWhereRaw("{$column} like ? escape '!'", [$pattern]);
            }
        });
    }
}
