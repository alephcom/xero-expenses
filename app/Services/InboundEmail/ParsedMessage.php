<?php

namespace App\Services\InboundEmail;

use ZBateson\MailMimeParser\Header\HeaderConsts;
use ZBateson\MailMimeParser\IMessage;
use ZBateson\MailMimeParser\Message;

final class ParsedMessage
{
    private function __construct(private readonly IMessage $message) {}

    public static function parse(string $raw): self
    {
        return new self(Message::from($raw, false));
    }

    /** Null unless there is exactly one From header holding exactly one address. */
    public function from(): ?string
    {
        $headers = $this->message->getAllHeadersByName(HeaderConsts::FROM);

        if (count($headers) !== 1) {
            return null;
        }

        $header = $this->message->getHeader(HeaderConsts::FROM);
        $addresses = method_exists($header, 'getAddresses') ? $header->getAddresses() : [];

        if (count($addresses) !== 1) {
            return null;
        }

        $email = mb_strtolower(trim($addresses[0]->getEmail()));

        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    public function subject(): ?string
    {
        return $this->message->getHeaderValue(HeaderConsts::SUBJECT);
    }

    public function messageId(): ?string
    {
        $id = trim((string) $this->message->getHeaderValue(HeaderConsts::MESSAGE_ID), " <>\t");

        return $id === '' ? null : $id;
    }

    /**
     * Only the first header: it is the one the receiving server added. Later ones may have been
     * written by the sender.
     */
    public function firstAuthenticationResults(): ?string
    {
        $header = $this->message->getHeader('Authentication-Results');

        return $header?->getRawValue();
    }

    /** The message as readable text. HTML is reduced to text, so nothing remote is ever loaded. */
    public function bodyText(): string
    {
        $texts = [$this->textOf($this->message)];

        // A forwarded message with nothing attached may itself be the receipt (one level deep).
        foreach ($this->message->getAllAttachmentParts() as $part) {
            if (mb_strtolower((string) $part->getContentType()) !== 'message/rfc822') {
                continue;
            }

            $inner = Message::from((string) $part->getBinaryContentStream()?->getContents(), false);

            if ($inner->getAllAttachmentParts() === []) {
                $texts[] = $this->textOf($inner);
            }
        }

        return trim(implode("\n\n", array_filter($texts)));
    }

    private function textOf(IMessage $message): string
    {
        $text = trim((string) $message->getTextContent());
        $html = (string) $message->getHtmlContent();
        $fromHtml = $html === '' ? '' : HtmlText::convert($html);

        // Receipts often carry a stub text part ("view in your browser") beside the real HTML one.
        return mb_strlen($fromHtml) > mb_strlen($text) ? $fromHtml : $text;
    }

    /**
     * Attachments, including those inside forwarded messages (one level deep).
     *
     * @return list<Attachment>
     */
    public function attachments(): array
    {
        return $this->attachmentsOf($this->message, true);
    }

    /** @return list<Attachment> */
    private function attachmentsOf(IMessage $message, bool $openForwarded): array
    {
        $found = [];

        foreach ($message->getAllAttachmentParts() as $part) {
            $mime = mb_strtolower((string) $part->getContentType('application/octet-stream'));
            // Raw bytes: the parser's text content converts character sets, which would damage a file.
            $contents = (string) $part->getBinaryContentStream()?->getContents();

            if ($mime === 'message/rfc822' && $openForwarded) {
                array_push($found, ...$this->attachmentsOf(Message::from($contents, false), false));

                continue;
            }

            $found[] = new Attachment(
                name: (string) ($part->getFilename() ?: 'attachment'),
                mime: $mime,
                contents: $contents,
                inline: $part->getContentDisposition('') === 'inline' || (string) $part->getContentId() !== '',
            );
        }

        return $found;
    }
}
