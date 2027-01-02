<?php

use JeffersonGoncalves\HelpDesk\Mail\EmailParser;

beforeEach(function () {
    $this->parser = new EmailParser;
});

it('extracts basic fields from email data', function () {
    $result = $this->parser->parse([
        'message_id' => '<test@example.com>',
        'from' => 'John Doe <john@example.com>',
        'to' => 'support@example.com',
        'subject' => 'Test Subject',
        'text_body' => 'Hello, I need help.',
    ]);

    expect($result['message_id'])->toBe('<test@example.com>')
        ->and($result['from_address'])->toBe('john@example.com')
        ->and($result['from_name'])->toBe('John Doe')
        ->and($result['to_addresses'])->toBe(['support@example.com'])
        ->and($result['subject'])->toBe('Test Subject')
        ->and($result['text_body'])->toBe('Hello, I need help.');
});

it('handles plain email address without name', function () {
    $result = $this->parser->parse([
        'from' => 'john@example.com',
        'to' => 'support@example.com',
    ]);

    expect($result['from_address'])->toBe('john@example.com')
        ->and($result['from_name'])->toBeNull();
});

it('handles multiple to addresses', function () {
    $result = $this->parser->parse([
        'from' => 'john@example.com',
        'to' => 'support@example.com, admin@example.com',
    ]);

    expect($result['to_addresses'])
        ->toHaveCount(2)
        ->sequence(
            fn ($item) => $item->toBe('support@example.com'),
            fn ($item) => $item->toBe('admin@example.com'),
        );
});

it('removes quoted reply from text body', function () {
    $body = "Thanks for the help.\n\nOn Mon, Jan 1, 2024 John Doe wrote:\n> Previous message";

    expect($this->parser->cleanTextBody($body))->toBe('Thanks for the help.');
});

it('removes the attribution line of a quoted reply', function (string $attribution) {
    expect($this->parser->cleanTextBody("Thanks, that works.\r\n\r\n{$attribution}\r\n\r\n> Did you try again?\r\n>\r\n> Support\r\n"))
        ->toBe('Thanks, that works.');
})->with([
    'one line' => 'On Mon, Jan 1, 2024 at 10:00 AM Support <support@example.com> wrote:',
    'without an address' => 'On 1/1/24 10:00, Support wrote:',
    'wrapped' => "On Mon, Jan 1, 2024 at 10:00\u{202F}AM Example Company Support Desk <\r\nsupport@example.com> wrote:",
    'wrapped before the address' => "On Mon, Jan 1, 2024 at 10:00 AM Example Company Support Desk\r\n<support@example.com> wrote:",
    'wrapped inside the name' => "On Monday, January 1, 2024 at 10:00 AM Example Company Customer Support\r\nDesk <support@example.com> wrote:",
    'wrapped at a narrow width' => "On Monday, March 4, 2024 at 9:15 AM Jane van der Berg\r\n<jane@example.com> wrote:",
    'wrapped over three lines' => "On Monday, March 4, 2024 at 9:15 AM Example\r\nCompany Support Desk <\r\nsupport@example.com> wrote:",
    'Portuguese' => 'Em seg., 1 de jan. de 2024 às 10:00, Suporte <support@example.com> escreveu:',
    'French' => "Le lun. 1 janv. 2024 à 10:00, Support <support@example.com> a écrit\u{00A0}:",
    'German, wrapped' => "Am Mo., 1. Jan. 2024 um 10:00 Uhr schrieb Example Company Support <\r\nsupport@example.com>:",
    'Dutch' => 'Op ma 1 jan 2024 om 10:00 schreef Support <support@example.com>:',
    'Spanish' => 'El lun, 1 ene 2024 a las 10:00, Support (<support@example.com>) escribió:',
    'Italian' => 'Il giorno lun 1 gen 2024 alle ore 10:00 Support <support@example.com> ha scritto:',
    'Swedish' => 'Den mån 1 jan. 2024 kl 10:00 skrev Support <support@example.com>:',
]);

it('removes an earlier message that is not marked as a quote', function (string $quote) {
    expect($this->parser->cleanTextBody("Thanks, that works.\n\n{$quote}"))->toBe('Thanks, that works.');
})->with([
    'attribution' => "On Monday, January 1, 2024 at 10:00:00 AM GMT+1, Support <support@example.com> wrote:\n\nDid you try again?",
    'separator' => "-----Original Message-----\nFrom: Support <support@example.com>\nSent: Monday, January 1, 2024 10:00 AM\n\nDid you try again?",
    'attribution, with a marked quote at the end' => "On Monday, January 1, 2024 at 10:00:00 AM GMT+1, Support <support@example.com> wrote:\n\nDid you try again?\n\n> It fails.",
    'attribution, with a marked quote in the middle' => "On Monday, January 1, 2024 at 10:00:00 AM GMT+1, Support <support@example.com> wrote:\n\nDid you try again?\n\n> It fails.\n\nSupport team",
]);

it('keeps everything the sender wrote', function (string $body) {
    expect($this->parser->cleanTextBody($body))->toBe($body);
})->with([
    'answer below the quote' => "On Mon, Jan 1, 2024 at 10:00 AM Support <support@example.com> wrote:\n> Did you try again?\n\nYes, it still fails.",
    'answers between the quoted lines' => "See below.\n\n> Which version?\n1.16\n\n> Which browser?\nFirefox",
    'answer below a quote without marks' => "Am Mo., 1. Jan. 2024 um 10:00 Uhr schrieb Support <support@example.com>:\nHaben Sie es noch einmal versucht?\n\nJa, es geht immer noch nicht.",
    'a pasted log line' => "The log says:\n2024-05-01 10:22:11 delivery to <jane@example.com> failed:\n550 User unknown\n\nCan you fix this before Friday?",
    'a sentence that looks like an attribution' => 'On Monday your colleague wrote: send us the invoice. Here it is.',
]);

it('keeps a line above a quote that only has the parts of an attribution', function () {
    $line = 'Delivery failed on 2024-05-01 at 10:22 for <jane@example.com>:';

    expect($this->parser->cleanTextBody("{$line}\n> 550 User unknown"))->toBe($line);
});

it('keeps a line of the sender directly above an attribution', function (string $line, string $attribution) {
    expect($this->parser->cleanTextBody("{$line}\n{$attribution}\n> When did you order?"))->toStartWith($line);
})->with([
    'long, ending with the time' => ['I ordered this product from your shop on Monday 12 March 2024 at 10:00 AM', 'Support <support@example.com> wrote:'],
    'long' => ['I ordered this product on 12 March 2024 at 10:00 and it has never arrived.', 'Support <support@example.com> wrote:'],
    'long, starting like an attribution' => ['On 12 March 2024 at 10:00 I ordered this product and it has never arrived', 'Support <support@example.com> wrote:'],
    'only a date and a time' => ['On 12 March 2024 at 10:00 AM', 'Support <support@example.com> wrote:'],
    'invalid UTF-8' => ["I ordered this caf\xE9 table on 12 March 2024 at 10:00 and it has never arrived.", 'Support <support@example.com> wrote:'],
    'English' => ['On 12 March 2024 at 10:00 I ordered it.', 'Support <support@example.com> wrote:'],
    'German' => ['Bestellt am 12.03.2024 um 10:00', 'Support <support@example.com> schrieb:'],
    'without a name' => ['Ordered 12.03.2024 at 10:00', '<support@example.com> wrote:'],
]);

it('generates message id when missing', function () {
    $result = $this->parser->parse([
        'from' => 'john@example.com',
        'to' => 'support@example.com',
    ]);

    expect($result['message_id'])
        ->toStartWith('<helpdesk-')
        ->toEndWith('@generated>');
});

it('handles in_reply_to and references headers', function () {
    $result = $this->parser->parse([
        'from' => 'john@example.com',
        'to' => 'support@example.com',
        'in_reply_to' => '<original@example.com>',
        'references' => '<ref1@example.com> <ref2@example.com>',
    ]);

    expect($result['in_reply_to'])->toBe('<original@example.com>')
        ->and($result['references'])->toBe('<ref1@example.com> <ref2@example.com>');
});

it('removes the earlier message from an answer, and nothing the sender typed', function (string $body, ?string $reply = null) {
    expect($this->parser->cleanReply($body))->toBe($reply ?? $body)
        ->and($this->parser->cleanReply(str_replace("\n", "\r\n", $body)))->toBe(str_replace("\n", "\r\n", $reply ?? $body));
})->with([
    'English' => ["Thanks.\n\nOn Mon, Jan 1, 2024 at 10:00 AM Alice <alice@example.com> wrote:\n> Earlier\n> message", 'Thanks.'],
    'English over two lines' => ["Thanks.\n\nOn Mon, Jan 1, 2024 at 10:00 AM Alice Example\n<alice@example.com> wrote:\n> Earlier", 'Thanks.'],
    'English without an address, over two lines' => ["Thanks.\n\nOn Monday, January 4, 2027 at 10:12 AM,\nSupport wrote:\n> Earlier", 'Thanks.'],
    'English without marks, which can hold answers' => ["See my answers below.\n\nOn Mon, Jan 4, 2027 at 10:12 AM Support <s@example.com> wrote:\n\nDate of birth?\n3 May 1990"],
    'Apple Mail' => ["Thanks.\n\nOn 1 Jan 2024, at 10:00, Alice <alice@example.com> wrote:\n\n> Earlier", 'Thanks.'],
    'Dutch' => ["Bedankt!\n\nOp ma 1 jan. 2024 om 10:00 schreef Alice <alice@example.com>:\n> Eerder", 'Bedankt!'],
    'Dutch over two lines' => ["Bedankt!\n\nOp ma 1 jan. 2024 om 10:00 schreef Alice Example <\nalice@example.com>:\n> Eerder", 'Bedankt!'],
    'Dutch Apple Mail' => ["Akkoord.\n\nOp 1 jan 2024, om 10:00 heeft Alice van een Lange Naam\n<alice@example.com> het volgende geschreven:\n\n> Eerder", 'Akkoord.'],
    'Dutch Thunderbird, two levels' => ["Dank.\n\nOp 04-01-2027 om 10:12 schreef Support:\n> Eerder\n>> Nog eerder", 'Dank.'],
    'German' => ["Vielen Dank.\n\nAm Mo., 1. Jan. 2024 um 10:00 Uhr schrieb Alice <alice@example.com>:\n> Vorher", 'Vielen Dank.'],
    'French' => ["Merci !\n\nLe lun. 1 janv. 2024 à 10:00, Alice <alice@example.com> a écrit\u{00A0}:\n> Avant", 'Merci !'],
    'Spanish' => ["Gracias.\n\nEl lun, 1 ene 2024 a las 10:00, Alice <alice@example.com> escribió:\n> Antes", 'Gracias.'],
    'Portuguese' => ["Obrigado.\n\nEm seg., 1 de jan. de 2024 às 10:00, Alice <alice@example.com> escreveu:\n> Antes", 'Obrigado.'],
    'marks only' => ["Yes, please.\n\n> Can we go ahead?\n> Let us know.", 'Yes, please.'],
    'Outlook' => ["Thanks.\n\nFrom: Support <s@example.com>\nSent: Monday, January 4, 2027 10:12 AM\nTo: Jan\nSubject: Hi\n\nEarlier", 'Thanks.'],
    'Outlook with a divider' => ["Thanks.\n\n________________________________\nFrom: Alice <alice@example.com>\nSent: Monday, January 1, 2024 10:00 AM\nTo: Bob\nSubject: Hi\n\nEarlier", 'Thanks.'],
    'Outlook with a banner' => ["Thanks.\n\n-----Original Message-----\nFrom: Alice\nSent: Monday, January 1, 2024 10:00 AM\nTo: Bob\nSubject: Hi\n\nEarlier", 'Thanks.'],
    'Dutch Outlook with a banner' => ["Opgelost.\n\n-----Oorspronkelijk bericht-----\nVan: Alice\nVerzonden: maandag 1 januari 2024 10:00\nAan: Bob\nOnderwerp: Hulp\n\nEerder", 'Opgelost.'],
    'Dutch Outlook with a date' => ["Dank.\n\nVan: Support <s@example.com>\nDatum: maandag 4 januari 2027 om 10:12\nAan: Jan\nCC: Piet\nOnderwerp: Re: vraag\n\nEerder", 'Dank.'],
    'German Outlook' => ["Erledigt.\n\nVon: Alice\nGesendet: Montag, 1. Januar 2024 10:00\nAn: Bob\nBetreff: Aw: Hilfe\n\nVorher", 'Erledigt.'],
    'French Outlook' => ["Merci.\n\nDe : Support <s@example.com>\nEnvoyé : lundi 4 janvier 2027 10:12\nÀ : Jan\nObjet : Re: q\n\nAvant", 'Merci.'],
    'a sentence right above the attribution' => ["On Monday I can come.\nOn 4 Jan 2027 at 10:12 Jane wrote:\n> Earlier", 'On Monday I can come.'],
    'nothing but a quote' => ["> Earlier\n> message"],
    'nothing but a quote with its attribution' => ["On Mon, Jan 1, 2024 at 10:00 AM Alice wrote:\n> Earlier"],
    'nothing but an Outlook message' => ["From: Alice\nSent: Monday, January 1, 2024 10:00 AM\nTo: Bob\nSubject: Hi\n\nEarlier"],
    'answers between the quotes' => ["See below:\n\nOn Mon, Jan 1, 2024 at 10:00 AM Alice wrote:\n> Question 1?\nAnswer 1.\n> Question 2?\nAnswer 2."],
    'an answer below the quote' => ["Op ma 4 jan 2027 om 10:12 schreef Support <s@example.com>:\n> Eerder\n\nMijn antwoord"],
    'typed hours' => ["Hier de gegevens.\nVan: Bakkerij Jansen\nAantal: 32 uur\nTotaal: 2500 euro\nKlopt dit?\nGroet, Jan"],
    'typed answers' => ["Details below.\nFrom: March 2026\nTotal: 2500 euro\nAnswer: yes, still working there\nPlease confirm."],
    'a typed journey' => ["Our flight:\nFrom: Hanoi\nTo: Amsterdam\nDate: 3 January\nSubject: visit\nIs that fine?"],
    'a typed journey with a time' => ["Mijn reis:\nVan: Hanoi\nNaar: Amsterdam\nDatum: 12 januari 10:30\nOnderwerp: ophalen\nKan dat?"],
    'a typed appointment' => ["Van: Jan <jan@example.nl>\nDatum: 12 januari om 10:30\nWat moet ik meenemen?"],
    'a typed date that looks like a time' => ["Mijn vraag:\nVan: Jan\nDatum: 12.01.2027\nOnderwerp: salaris"],
    'typed lines about a parcel' => ["Ik heb het pakket gestuurd.\nVan: Utrecht\nVerzonden: 12 januari om 10:30\nHet is nog niet aangekomen, wat nu?"],
    'an answer right below the attribution' => ["Zie onder.\n\nOp ma 4 jan 2027 om 10:12 schreef Support <s@example.com>:\nMijn antwoord is ja.\n> Gaat u akkoord?", "Zie onder.\n\nOp ma 4 jan 2027 om 10:12 schreef Support <s@example.com>:\nMijn antwoord is ja."],
    'a typed sentence with a date above a quote' => ["On 4 January 2027 I wrote to my employer and he answered:\n> No", 'On 4 January 2027 I wrote to my employer and he answered:'],
    'a typed sentence about a page above a quote' => ["On page 3 of the letter the IND wrote:\n> Rejected", 'On page 3 of the letter the IND wrote:'],
    'a typed amount above a quote' => ["Op mijn loonstrook staat 14.50 per uur, mijn werkgever schreef:\n> klopt", 'Op mijn loonstrook staat 14.50 per uur, mijn werkgever schreef:'],
    'a typed time above a quote' => ["On Monday at 10.30 my boss wrote:\n> No", 'On Monday at 10.30 my boss wrote:'],
    'a typed line in dashes above a quote' => ["-- geen bericht gekregen --\n> Eerder", '-- geen bericht gekregen --'],
    'typed dashes' => ["See below\n--- Original message from bank ---\nThe account is closed"],
    'typed prose' => ["From: Amsterdam warehouse\nSent: yesterday afternoon\nPlease check the shipment."],
    'a typed sentence above a mark' => ["Kijk:\nOp mijn loonstrook staat 2.500 euro, mijn werkgever schreef:\n> klopt", "Kijk:\nOp mijn loonstrook staat 2.500 euro, mijn werkgever schreef:"],
    'a typed line in dashes above a header' => ["-- Ja, akkoord --\nVan: Support\nVerzonden: maandag 4 januari 2027 10:12\nOnderwerp: Hulp\n\nEerder", '-- Ja, akkoord --'],
]);

it('cleans a very long email in time', function (string $line) {
    $start = microtime(true);
    $this->parser->cleanReply(str_repeat($line, 30000)."\n> Earlier");

    expect(microtime(true) - $start)->toBeLessThan(1.0);
})->with([
    'header lines' => "From: x\nTo: y\n",
    'attributions' => "On 4 Jan 2027 at 10:12 x wrote:\n",
    'one line' => 'On 4 Jan 2027 wrote ',
]);
