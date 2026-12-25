<?php

namespace App\Services\InboundEmail;

final class HtmlText
{
    public static function convert(string $html): string
    {
        $html = self::withoutHidden(mb_scrub($html));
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

    /**
     * Drop comments and elements whose content is never shown. Done by searching, not with one
     * expression, which gives up on large blocks and would take the whole message with it.
     */
    private static function withoutHidden(string $html): string
    {
        $kept = '';
        $copied = 0;
        $offset = 0;
        $unclosed = [];

        while (preg_match('#<!--|<(script|style|head|title)\b#i', $html, $match, PREG_OFFSET_CAPTURE, $offset)) {
            [$opening, $start] = $match[0];
            $closing = $opening === '<!--' ? '-->' : '</'.strtolower($match[1][0]).'>';
            $offset = $start + strlen($opening);
            $end = isset($unclosed[$closing]) ? false : stripos($html, $closing, $offset);

            if ($end === false) {
                $unclosed[$closing] = true;

                continue;
            }

            $kept .= substr($html, $copied, $start - $copied).' ';
            $copied = $offset = $end + strlen($closing);
        }

        return $kept.substr($html, $copied);
    }
}
