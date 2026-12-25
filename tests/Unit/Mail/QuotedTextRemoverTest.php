<?php

use JeffersonGoncalves\HelpDesk\Mail\QuotedTextRemover;

it('removes quoted replies across supported languages and wrapped attributions', function (string $body, string $expected) {
    expect(QuotedTextRemover::strip($body))->toBe($expected);
})->with([
    'english gmail' => [
        "Thanks for the update.\n\nOn Mon, Jan 1, 2024 at 10:00 AM Alice <alice@example.com> wrote:\n> Earlier message\n> Line two",
        'Thanks for the update.',
    ],
    'english wrapped over two lines' => [
        "Got it, thanks.\n\nOn Mon, Jan 1, 2024 at 10:00 AM Alice Example\n<alice@example.com> wrote:\n> Previous message",
        'Got it, thanks.',
    ],
    'english apple mail with blank line' => [
        "Sounds good.\n\nOn 1 Jan 2024, at 10:00, Alice <alice@example.com> wrote:\n\n> Previous message",
        'Sounds good.',
    ],
    'dutch gmail' => [
        "Bedankt!\n\nOp ma 1 jan. 2024 om 10:00 schreef Alice <alice@example.com>:\n> Eerder bericht",
        'Bedankt!',
    ],
    'dutch wrapped over two lines' => [
        "Prima, bedankt.\n\nOp ma 1 jan. 2024 om 10:00 schreef Alice Example\n<alice@example.com>:\n> Eerder bericht",
        'Prima, bedankt.',
    ],
    'dutch apple mail' => [
        "Akkoord.\n\nOp 1 jan 2024, om 10:00 heeft Alice <alice@example.com> het volgende geschreven:\n\n> Eerder bericht",
        'Akkoord.',
    ],
    'german gmail' => [
        "Vielen Dank.\n\nAm Mo., 1. Jan. 2024 um 10:00 Uhr schrieb Alice <alice@example.com>:\n> Vorherige Nachricht",
        'Vielen Dank.',
    ],
    'french gmail with nbsp' => [
        "Merci !\n\nLe lun. 1 janv. 2024 à 10:00, Alice <alice@example.com> a écrit\u{00A0}:\n> Message précédent",
        'Merci !',
    ],
    'spanish gmail' => [
        "Gracias.\n\nEl lun, 1 ene 2024 a las 10:00, Alice <alice@example.com> escribió:\n> Mensaje anterior",
        'Gracias.',
    ],
    'portuguese gmail' => [
        "Obrigado.\n\nEm seg., 1 de jan. de 2024 às 10:00, Alice <alice@example.com> escreveu:\n> Mensagem anterior",
        'Obrigado.',
    ],
    'outlook english separator and header block' => [
        "We fixed it.\n\n-----Original Message-----\nFrom: Alice <alice@example.com>\nSent: Monday, January 1, 2024 10:00 AM\nTo: Support <support@example.com>\nSubject: Re: Help\n\nOriginal text here.",
        'We fixed it.',
    ],
    'outlook dutch separator and header block' => [
        "Opgelost.\n\n-----Oorspronkelijk bericht-----\nVan: Alice <alice@example.com>\nVerzonden: maandag 1 januari 2024 10:00\nAan: Support <support@example.com>\nOnderwerp: Re: Hulp\n\nOorspronkelijke tekst.",
        'Opgelost.',
    ],
    'outlook german header block without separator' => [
        "Erledigt.\n\nVon: Alice <alice@example.com>\nGesendet: Montag, 1. Januar 2024 10:00\nAn: Support <support@example.com>\nBetreff: Aw: Hilfe\n\nAlter Text.",
        'Erledigt.',
    ],
    'outlook underscore divider' => [
        "Reply text.\n\n________________________________\nFrom: Alice <alice@example.com>\nSent: Monday, January 1, 2024 10:00 AM\nTo: Bob <bob@example.com>\nSubject: Hi\n\nOld text.",
        'Reply text.',
    ],
    'trailing greater-than block only' => [
        "Yes, please proceed.\n\n> Can we go ahead?\n> Let us know.",
        'Yes, please proceed.',
    ],
]);

it('keeps the original text when stripping would leave nothing or only whitespace', function () {
    $onlyQuote = "> Previous message\n> Still quoted";
    $onlyAttributionAndQuote = "On Mon, Jan 1, 2024 at 10:00 AM Alice wrote:\n> Previous message";
    $onlyOutlook = "From: Alice <alice@example.com>\nSent: Monday, January 1, 2024 10:00 AM\nTo: Bob <bob@example.com>\nSubject: Hi\n\nOld body.";

    expect(QuotedTextRemover::strip($onlyQuote))->toBe($onlyQuote)
        ->and(QuotedTextRemover::strip($onlyAttributionAndQuote))->toBe($onlyAttributionAndQuote)
        ->and(QuotedTextRemover::strip($onlyOutlook))->toBe($onlyOutlook);
});

it('never strips inline or bottom answers below a quote', function () {
    $inline = "See below:\n\nOn Mon, Jan 1, 2024 at 10:00 AM Alice wrote:\n> Question 1?\nAnswer 1.\n> Question 2?\nAnswer 2.";
    $bottom = "> Earlier message line 1\n> Earlier message line 2\n\nYes, I agree!";

    expect(QuotedTextRemover::strip($inline))->toBe($inline)
        ->and(QuotedTextRemover::strip($bottom))->toBe($bottom);
});

it('does not treat ordinary sentences starting with On or Op or From/Sent prose as markers', function () {
    $english = "On our side, the team wrote:\nWe will ship tomorrow.\n\nOn Monday everything should be live.";
    $dutch = "Op dit moment werkt alles goed.\nOp maandag schreef ik een korte notitie.";
    $prose = "From: Amsterdam warehouse\nSent: yesterday afternoon\nPlease check the shipment.";

    expect(QuotedTextRemover::strip($english))->toBe($english)
        ->and(QuotedTextRemover::strip($dutch))->toBe($dutch)
        ->and(QuotedTextRemover::strip($prose))->toBe($prose);
});

it('handles very long hostile input without catastrophic backtracking', function () {
    $longLine = 'On 2024-01-01 '.str_repeat('word ', 5000).'wrote:';
    $manyQuotes = "Keep me.\n\n".str_repeat("> quoted line\n", 5000).'Bottom answer stays.';

    $start = microtime(true);
    expect(QuotedTextRemover::strip($longLine."\n> quoted"))->toBe($longLine)
        ->and(QuotedTextRemover::strip($manyQuotes))->toBe($manyQuotes);
    expect(microtime(true) - $start)->toBeLessThan(1.0);
});
