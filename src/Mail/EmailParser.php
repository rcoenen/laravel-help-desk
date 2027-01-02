<?php

namespace JeffersonGoncalves\HelpDesk\Mail;

class EmailParser
{
    /**
     * The line that mail clients put above a quoted message, in English, French,
     * Portuguese, Spanish and Italian, and in German, Dutch and Swedish.
     *
     * @var list<string>
     */
    protected const ATTRIBUTION_PATTERNS = [
        '/^On\s.+\swrote\s*:$/iu',
        '/^Le\s.+\sa\s+écrit\s*:$/iu',
        '/^Em\s.+\sescreveu\s*:$/iu',
        '/^El\s.+\sescribió\s*:$/iu',
        '/^Il\s.+\sha\s+scritto\s*:$/iu',
        '/^Am\s.+\sschrieb\s.+>\s*:$/iu',
        '/^Op\s.+\sschreef\s.+>\s*:$/iu',
        '/^Den\s.+\sskrev\s.+>\s*:$/iu',
    ];

    /**
     * A time and not a date: 10:12, 10.12 or 10h12, but not 10.12.2027.
     */
    protected const TIME_PATTERN = '/(?<![\d.])\d{1,2}[:.h]\d{2}(?![\d.])/i';

    /**
     * "________" or "-----Original Message-----" at the end of a text.
     */
    protected const DIVIDER_PATTERN = '/(^|\n)[ \t]*(_{20,}|-{5,}[^\n-]{0,40}(message|bericht|nachricht|mensaje|mensagem)[^\n-]{0,40}-{5,})$/iu';

    public function parse(array $rawData): array
    {
        return [
            'message_id' => $this->extractMessageId($rawData),
            'in_reply_to' => $rawData['in_reply_to'] ?? $rawData['In-Reply-To'] ?? null,
            'references' => $rawData['references'] ?? $rawData['References'] ?? null,
            'auto_submitted' => $rawData['auto_submitted'] ?? $rawData['Auto-Submitted'] ?? null,
            'from_address' => $this->extractFromAddress($rawData),
            'from_name' => $this->extractFromName($rawData),
            'to_addresses' => $this->extractAddresses($rawData, 'to'),
            'cc_addresses' => $this->extractAddresses($rawData, 'cc'),
            'subject' => $rawData['subject'] ?? $rawData['Subject'] ?? null,
            'text_body' => $this->extractTextBody($rawData),
            'html_body' => $rawData['html_body'] ?? $rawData['body-html'] ?? $rawData['html'] ?? null,
            'attachments' => $rawData['attachments'] ?? [],
        ];
    }

    protected function extractMessageId(array $data): string
    {
        return $data['message_id']
            ?? $data['Message-Id']
            ?? $data['Message-ID']
            ?? '<'.uniqid('helpdesk-', true).'@generated>';
    }

    protected function extractFromAddress(array $data): ?string
    {
        if (isset($data['from_address'])) {
            return $data['from_address'];
        }

        foreach (['from', 'From', 'sender'] as $key) {
            if (isset($data[$key])) {
                return is_string($data[$key]) ? $this->parseEmailFromString($data[$key]) : null;
            }
        }

        return null;
    }

    protected function extractFromName(array $data): ?string
    {
        if (isset($data['from_name'])) {
            return $data['from_name'];
        }

        $from = $data['from'] ?? $data['From'] ?? null;

        if ($from && is_string($from)) {
            return $this->parseNameFromString($from);
        }

        return null;
    }

    protected function extractAddresses(array $data, string $field): array
    {
        $key = $field.'_addresses';
        if (isset($data[$key]) && is_array($data[$key])) {
            return $data[$key];
        }

        $value = $data[$field] ?? $data[ucfirst($field)] ?? null;

        if (is_string($value)) {
            return array_map('trim', explode(',', $value));
        }

        if (is_array($value)) {
            return $value;
        }

        return [];
    }

    protected function extractTextBody(array $data): ?string
    {
        $body = $data['text_body']
            ?? $data['body-plain']
            ?? $data['text']
            ?? $data['body']
            ?? null;

        if ($body) {
            return $this->cleanTextBody($body);
        }

        return null;
    }

    /**
     * Remove the earlier message a mail client quotes below a reply. Text the
     * sender wrote below or between quoted lines is kept, with the quote.
     */
    public function cleanTextBody(string $body): string
    {
        $lines = explode("\n", $body);

        foreach ($lines as $i => $line) {
            // Some clients do not mark the earlier message with ">", although
            // it can contain a marked quote of its own further down
            $unmarkedQuote = $this->isEnglishAttribution($line)
                && $this->isAttribution($line)
                && ! $this->isFollowedByMarkedQuote($lines, $i);

            if ($unmarkedQuote || preg_match('/^---+\s*Original Message/i', trim($line))) {
                $lines = array_slice($lines, 0, $i);

                break;
            }
        }

        $end = count($lines);

        while ($end > 0 && preg_match('/^\s*(>|$)/', $lines[$end - 1])) {
            $end--;
        }

        // Without a quote at the end there is no attribution to remove
        if (! preg_grep('/^\s*>/', array_slice($lines, $end))) {
            return trim(implode("\n", $lines));
        }

        // Mail clients wrap a long "On ... wrote:" over two or three lines
        for ($length = 1; $length <= min(3, $end) && trim($lines[$end - $length]) !== ''; $length++) {
            $parts = array_map('trim', array_slice($lines, $end - $length, $length));
            $attribution = implode(' ', $parts);
            array_pop($parts);

            if ($length === 1
                ? $this->isEnglishAttribution($attribution) || $this->isAttribution($attribution)
                : $this->isAttribution($attribution) && $this->isStartOfAttribution(implode(' ', $parts))) {
                $end -= $length;

                break;
            }
        }

        return trim(implode("\n", array_slice($lines, 0, $end)));
    }

    /**
     * The answer in an email that answers a ticket, without the earlier message
     * below it. Stricter than cleanTextBody(): what is not clearly an earlier
     * message stays, because it can be the sender's own answer below a question.
     * Not for the first email of a ticket, where it can be what they forward. An
     * email that holds nothing else is kept whole.
     */
    public function cleanReply(string $body): string
    {
        $lines = explode("\n", $body);
        $end = $this->findMailHeader($lines);

        if ($end === null) {
            $end = count($lines);

            while ($end > 0 && preg_match('/^\s*(>|$)/', $lines[$end - 1])) {
                $end--;
            }

            if (! preg_grep('/^\s*>/', array_slice($lines, $end))) {
                return trim($body);
            }

            $end -= $this->attributionLength($lines, $end);
        }

        $reply = trim(implode("\n", array_slice($lines, 0, $end)));
        $reply = trim((string) preg_replace(self::DIVIDER_PATTERN, '', $reply));

        return $reply === '' ? trim($body) : $reply;
    }

    /**
     * The first line of the header Outlook puts above an earlier message that it
     * does not mark. A sender can type "From:" too, so the header lines have to
     * follow directly, among them a subject and when it was sent, with a time.
     *
     * @param  list<string>  $lines
     */
    protected function findMailHeader(array $lines): ?int
    {
        foreach (preg_grep('/^\s*(from|van|von|de|da)\s*:\s*\S/iu', $lines) ?: [] as $i => $line) {
            $time = $subject = false;

            foreach (array_slice($lines, $i + 1, 7) as $header) {
                if (preg_match('/^\s*(sent|verzonden|gesendet|envoyé|enviado( el| em)?|enviada|date|datum|fecha|data)\s*:/iu', $header)) {
                    $time = $time || preg_match(self::TIME_PATTERN, $header);
                } elseif (preg_match('/^\s*(subject|onderwerp|betreff|objet|asunto|assunto)\s*:/iu', $header)) {
                    $subject = true;
                } elseif (! preg_match('/^(\s*(to|aan|an|à|para|a|b?cc|kopie|copie|cópia|reply-to)\s*:|[ \t]+\S)/iu', $header)) {
                    break;
                }
            }

            if ($time && $subject) {
                return $i;
            }
        }

        return null;
    }

    /**
     * How many lines right above a marked quote read like "On ... wrote:". Mail
     * clients put a date and a time in it, and wrap a long one.
     *
     * @param  list<string>  $lines
     */
    protected function attributionLength(array $lines, int $end): int
    {
        foreach ([1, 2] as $length) {
            $parts = array_map('trim', array_slice($lines, max(0, $end - $length), $length));
            $line = implode(' ', $parts);

            // A sentence of the sender can stand right above it
            if ($length <= $end
                && strlen($line) <= 500
                && ($length === 1 || ! preg_match('/[.!?]$/', $parts[0]))
                && preg_match('/\b(19|20)\d{2}\b|\b\d{1,2}([-\/.])\d{1,2}\2\d{2}\b/', $line)
                && preg_match(self::TIME_PATTERN, $line)
                && preg_match('/^(on|op|am|le|el|em|no dia|il|den)\s.*\b(wrote|geschreven|geschrieben|écrit|scritto|(schreef|schrieb|escribió|escreveu|skrev)\b[^:]*)\s*:$/iu', $line)) {
                return $length;
            }
        }

        return 0;
    }

    /**
     * Whether a line reads like "On Mon, Jan 1, 2024 at 10:00 AM Jane Doe
     * <jane@example.com> wrote:": the wording of a mail client in one of the
     * languages above, a year, a time and an address in angle brackets. Any
     * other line is kept, because it can be text of the sender.
     */
    protected function isAttribution(string $line): bool
    {
        $line = trim($line);

        if (strlen($line) > 300
            || ! preg_match('/\b\d{4}\b/', $line)
            || ! preg_match('/\d[:.]\d{2}/', $line)
            || ! preg_match('/<\s*[^\s<>@]+@[^\s<>@]+>/', $line)) {
            return false;
        }

        foreach (self::ATTRIBUTION_PATTERNS as $pattern) {
            if (preg_match($pattern, $line)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a line is the first part of an attribution that a mail client
     * wrapped: after the time it holds nothing but a name, or it breaks off at
     * the address. A sentence of the sender above an attribution goes on in
     * other words.
     */
    protected function isStartOfAttribution(string $line): bool
    {
        $time = '\d[:.]\d{2}(?::\d{2})?+(?:\s*[AP]M)?+(?:\s+(?:GMT|UTC)[^\s,]*)?+,?+(?:\s+Uhr)?+(?:\s+(?:schrieb|schreef|skrev))?+';
        $name = '(?:\s+(?:van|von|de|der|den|del|da|di|dos|du|la))*\s+[\p{Lu}\p{Lo}"\'(][^\s<]*';

        return (bool) preg_match("/{$time}(?:(?:{$name})*\s*<|(?:{$name})+(?<![.!?]))$/u", $line);
    }

    /**
     * Whether the first line with text below a line is marked with ">".
     *
     * @param  list<string>  $lines
     */
    protected function isFollowedByMarkedQuote(array $lines, int $index): bool
    {
        do {
            $next = trim($lines[++$index] ?? '');
        } while ($next === '' && $index < count($lines));

        return str_starts_with($next, '>');
    }

    protected function isEnglishAttribution(string $line): bool
    {
        return (bool) preg_match('/^On .+ wrote:$/i', trim($line));
    }

    protected function parseEmailFromString(string $value): ?string
    {
        return Mailbox::parse($value)?->address;
    }

    protected function parseNameFromString(string $value): ?string
    {
        return Mailbox::parse($value)?->name;
    }
}
