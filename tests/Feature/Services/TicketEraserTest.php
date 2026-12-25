<?php

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use JeffersonGoncalves\HelpDesk\Events\TicketErased;
use JeffersonGoncalves\HelpDesk\Models\InboundEmail;
use JeffersonGoncalves\HelpDesk\Models\PendingFileDeletion;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Models\TicketAttachment;
use JeffersonGoncalves\HelpDesk\Models\TicketComment;
use JeffersonGoncalves\HelpDesk\Services\AttachmentService;
use JeffersonGoncalves\HelpDesk\Services\FileEraser;
use JeffersonGoncalves\HelpDesk\Services\TicketEraser;
use JeffersonGoncalves\HelpDesk\Tests\TestUser;

beforeEach(function () {
    Storage::fake('local');

    $this->ticket = Ticket::factory()->create();
});

function attachTo(Ticket $ticket, string $name = 'report.pdf'): TicketAttachment
{
    return app(AttachmentService::class)->store(
        $ticket,
        UploadedFile::fake()->create($name, 5),
        TestUser::firstOrCreate(['email' => 'uploader@example.com'], ['name' => 'Uploader']),
    );
}

/** A disk that refuses to delete the given path for as long as $broken is set. */
function breakDiskFor(string $path, bool &$broken): void
{
    $disk = Storage::disk('local');

    Storage::set('local', new class($disk->getDriver(), $disk->getAdapter(), $disk->getConfig(), $path, $broken) extends FilesystemAdapter
    {
        public function __construct($driver, $adapter, array $config, private string $path, private bool &$broken)
        {
            parent::__construct($driver, $adapter, $config);
        }

        public function delete($paths)
        {
            return $this->broken && $paths === $this->path ? false : parent::delete($paths);
        }
    });
}

it('erases a deleted ticket with its rows, inbound emails and files, and nothing of another ticket', function () {
    $other = Ticket::factory()->create();
    $kept = attachTo($other);
    $keptMail = InboundEmail::factory()->create(['ticket_id' => $other->id]);

    $attachment = attachTo($this->ticket);
    Storage::disk('local')->put(dirname($attachment->file_path).'/lost-its-row.txt', 'x');

    $comment = TicketComment::factory()->create(['ticket_id' => $this->ticket->id, 'email_message_id' => 'half@example.com']);
    $comment->delete();
    InboundEmail::factory()->create(['ticket_id' => $this->ticket->id]);
    InboundEmail::factory()->create(['comment_id' => $comment->id]);
    InboundEmail::factory()->create(['message_id' => 'half@example.com']);

    $this->ticket->delete();

    Event::fake([TicketErased::class]);

    app(TicketEraser::class)->erase($this->ticket);

    expect(Ticket::withTrashed()->pluck('id')->all())->toBe([$other->id])
        ->and(TicketComment::withTrashed()->count())->toBe(0)
        ->and(TicketAttachment::pluck('id')->all())->toBe([$kept->id])
        ->and(InboundEmail::where('status', '!=', 'erased')->pluck('id')->all())->toBe([$keptMail->id])
        ->and(InboundEmail::where('status', 'erased')->whereNotNull('from_address')->orWhereNotNull('text_body')->whereKeyNot($keptMail->id)->count())->toBe(0)
        ->and(PendingFileDeletion::count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([$kept->file_path]);

    Event::assertDispatched(TicketErased::class, fn (TicketErased $event): bool => $event->ticketId === $this->ticket->id
        && $event->referenceNumber === $this->ticket->reference_number);
});

it('keeps a file that fails listed, and erases it on the next try', function () {
    $first = attachTo($this->ticket)->file_path;
    $second = attachTo($this->ticket)->file_path;

    $broken = true;
    breakDiskFor($second, $broken);

    app(TicketEraser::class)->erase($this->ticket);

    Storage::disk('local')->assertMissing($first);
    Storage::disk('local')->assertExists($second);

    $listed = PendingFileDeletion::where('is_directory', false)->sole();

    expect(Ticket::withTrashed()->count())->toBe(0)
        ->and($listed->path)->toBe($second)
        ->and($listed->attempts)->toBe(1)
        ->and($listed->last_error)->not->toBeEmpty()
        ->and($listed->context)->toBe($this->ticket->reference_number);

    $this->artisan('help-desk:erase-files')->assertExitCode(1);

    $broken = false;

    $this->artisan('help-desk:erase-files')->assertExitCode(0);

    Storage::disk('local')->assertMissing(dirname($second));
    expect(PendingFileDeletion::count())->toBe(0);
});

it('erases nothing when an outer transaction rolls back', function () {
    $path = attachTo($this->ticket)->file_path;

    Event::fake([TicketErased::class]);

    try {
        DB::transaction(function () {
            app(TicketEraser::class)->erase($this->ticket);

            throw new RuntimeException('The rest of the deletion failed.');
        });
    } catch (RuntimeException) {
    }

    Storage::disk('local')->assertExists($path);
    Event::assertNotDispatched(TicketErased::class);
    expect($this->ticket->fresh())->not->toBeNull()
        ->and(TicketAttachment::count())->toBe(1)
        ->and(PendingFileDeletion::count())->toBe(0);
});

it('refuses to list the root of a disk', function (string $path) {
    app(FileEraser::class)->schedule([['disk' => 'local', 'path' => $path, 'is_directory' => true]]);
})->with(['', '/', 'accounts/..'])->throws(InvalidArgumentException::class);

it('leaves the email of someone else that has the same message id', function () {
    $this->ticket->update(['email_message_id' => '<same@example.com>']);
    InboundEmail::factory()->processed()->create(['message_id' => '<same@example.com>', 'provider_id' => 'a', 'ticket_id' => $this->ticket->id]);
    $other = InboundEmail::factory()->create(['message_id' => '<same@example.com>', 'provider' => 'resend', 'provider_id' => 'b']);

    app(TicketEraser::class)->erase($this->ticket);

    expect($other->fresh())->status->toBe('pending')->from_address->not->toBeNull();
});

it('deletes a stored attachment when the transaction around it rolls back', function () {
    $kept = attachTo($this->ticket)->file_path;

    try {
        DB::transaction(function () {
            attachTo($this->ticket);

            throw new RuntimeException('The next file failed.');
        });
    } catch (RuntimeException) {
    }

    expect(Storage::disk('local')->allFiles())->toBe([$kept]);
});
