<?php

namespace App\Services\InboundEmail;

final class HtmlText
{
    public static function convert(string $html): string
    {
        $html = (string) preg_replace('#<(script|style|head|title)\b[^>]*>.*?</\1\s*>#is', ' ', mb_scrub($html));
        $html = (string) preg_replace('#<!--.*?-->#s', ' ', $html);
        // Table cells stay on their row; rows and blocks start new lines.
        $html = (string) preg_replace('#</t[dh]\s*>#i', "\t", $html);
        $html = (string) preg_replace('#<(br|/p|/div|/tr|/li|/h[1-6]|/table)\b[^>]*>#i', "\n", $html);

        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace(["\r", "\u{00A0}"], ['', ' '], $text);
        $text = (string) preg_replace("/[ \t]*\t[ \t]*/", '   ', $text);
        $text = (string) preg_replace('/ {4,}/', '   ', $text);
        $text = (string) preg_replace("/[ \t]*\n[ \t]*/", "\n", $text);

        return trim((string) preg_replace("/\n{3,}/", "\n\n", $text));
    }
}
