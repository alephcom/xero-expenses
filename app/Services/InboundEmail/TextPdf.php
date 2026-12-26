<?php

namespace App\Services\InboundEmail;

use Dompdf\Dompdf;
use Dompdf\Options;

/** A receipt written in the email itself, as a PDF that can be reviewed and attached in Xero. */
class TextPdf
{
    private const MAX_CHARACTERS = 30_000;

    public function make(string $from, string $subject, string $text): string
    {
        if (mb_strlen($text) > self::MAX_CHARACTERS) {
            $text = mb_substr($text, 0, self::MAX_CHARACTERS)."\n\n[".__('The rest of this message was left out.').']';
        }

        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setDefaultFont('DejaVu Sans');
        $options->setTempDir(sys_get_temp_dir());
        $options->setFontCache(sys_get_temp_dir());

        // Everything from the message is escaped: it is shown as text, never as markup.
        $html = '<html><head><meta charset="utf-8"><style>body{font-family:"DejaVu Sans";font-size:10px}'
            .'div{white-space:pre-wrap;word-wrap:break-word}</style></head><body>'
            .'<p><b>'.e(__('From')).':</b> '.e($from).'<br><b>'.e(__('Subject')).':</b> '.e($subject).'</p><hr>'
            .'<div>'.e($text).'</div></body></html>';

        $pdf = new Dompdf($options);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('letter');
        $pdf->render();

        return (string) $pdf->output();
    }
}
