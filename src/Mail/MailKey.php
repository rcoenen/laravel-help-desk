<?php

namespace JeffersonGoncalves\HelpDesk\Mail;

use JeffersonGoncalves\HelpDesk\Models\InboundEmail;

class MailKey
{
    /**
     * A hash that is equal for two copies of one email and differs between two
     * emails, or null when too little is known to tell.
     */
    public static function for(InboundEmail $inboundEmail): ?string
    {
        if ($inboundEmail->fetched_at === null || blank($inboundEmail->from_address)) {
            return null;
        }

        $parts = [
            'message_id' => trim((string) $inboundEmail->message_id),
            'from' => mb_strtolower(trim((string) $inboundEmail->from_address)),
            'text' => self::text($inboundEmail),
            'attachments' => collect($inboundEmail->attachments ?? [])->pluck('hash')->sort()->values()->all(),
        ];

        if ($parts['message_id'] === '') {
            $sentAt = $inboundEmail->header('date');

            if (blank($sentAt)) {
                return null;
            }

            $parts['subject'] = trim((string) $inboundEmail->subject);
            $parts['sent_at'] = trim((string) $sentAt);
        }

        return hash('sha256', (string) json_encode($parts, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    protected static function text(InboundEmail $inboundEmail): string
    {
        $text = filled($inboundEmail->text_body) ? $inboundEmail->text_body : (string) $inboundEmail->html_body;

        return trim(str_replace(["\r\n", "\r"], "\n", (string) $text));
    }
}
