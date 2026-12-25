<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use JeffersonGoncalves\HelpDesk\Facades\HelpDesk;
use JeffersonGoncalves\HelpDesk\Models\Category;
use JeffersonGoncalves\HelpDesk\Models\Department;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Services\TicketService;
use JeffersonGoncalves\HelpDesk\Tests\TestUser;

class AboutUuidStub extends Model
{
    protected $table = 'help_desk_tickets';

    protected $primaryKey = 'uuid';

    public $incrementing = false;

    protected $keyType = 'string';
}

beforeEach(function () {
    $this->user = TestUser::create([
        'name' => 'Test User',
        'email' => 'about@example.com',
    ]);

    $this->department = Department::factory()->create();
});

it('attaches a ticket to a model via TicketService::create and resolves the relation', function () {
    $ticket = app(TicketService::class)->create([
        'department_id' => $this->department->id,
        'title' => 'Help with department',
        'description' => 'Details',
        'about' => $this->department,
    ], $this->user);

    $fresh = $ticket->fresh();

    expect($fresh->about_type)->toBe($this->department->getMorphClass())
        ->and($fresh->about_id)->toBe((string) $this->department->getKey())
        ->and($fresh->about)->toBeInstanceOf(Department::class)
        ->and($fresh->about->is($this->department))->toBeTrue();
});

it('allows null for about and omits it cleanly', function () {
    $withNull = app(TicketService::class)->create([
        'department_id' => $this->department->id,
        'title' => 'No subject record',
        'description' => 'Details',
        'about' => null,
    ], $this->user);

    $withoutKey = HelpDesk::createTicket([
        'department_id' => $this->department->id,
        'title' => 'Also no subject record',
        'description' => 'Details',
    ], $this->user);

    expect($withNull->fresh()->about_type)->toBeNull()
        ->and($withNull->fresh()->about_id)->toBeNull()
        ->and($withNull->fresh()->about)->toBeNull()
        ->and($withoutKey->fresh()->about_type)->toBeNull()
        ->and($withoutKey->fresh()->about_id)->toBeNull();
});

it('throws InvalidArgumentException when about is neither a model nor null', function (mixed $invalid) {
    expect(fn () => app(TicketService::class)->create([
        'department_id' => $this->department->id,
        'title' => 'Invalid about',
        'description' => 'Details',
        'about' => $invalid,
    ], $this->user))->toThrow(InvalidArgumentException::class);
})->with([
    'string' => 'order-1',
    'integer' => 123,
    'array' => [['id' => 1]],
    'stdClass' => fn () => new stdClass,
    'boolean' => false,
]);

it('scopes tickets to the exact record even when another model type has the same id', function () {
    $department = Department::factory()->create();
    $department->forceFill(['id' => 500])->save();

    $category = Category::factory()->create(['department_id' => $this->department->id]);
    $category->forceFill(['id' => 500])->save();

    $departmentTicket = Ticket::factory()->about($department)->create([
        'department_id' => $this->department->id,
    ]);
    $categoryTicket = Ticket::factory()->about($category)->create([
        'department_id' => $this->department->id,
    ]);
    Ticket::factory()->create([
        'department_id' => $this->department->id,
    ]);

    $departmentResults = Ticket::query()->about($department)->pluck('id')->all();
    $categoryResults = Ticket::query()->about($category)->pluck('id')->all();

    expect($departmentResults)->toBe([$departmentTicket->id])
        ->and($categoryResults)->toBe([$categoryTicket->id]);
});

it('supports models with string UUID primary keys', function () {
    $uuid = (string) Str::uuid();
    $source = Ticket::factory()->create([
        'department_id' => $this->department->id,
        'uuid' => $uuid,
    ]);
    $record = AboutUuidStub::query()->findOrFail($source->uuid);

    $ticket = app(TicketService::class)->create([
        'department_id' => $this->department->id,
        'title' => 'UUID subject',
        'description' => 'Details',
        'about' => $record,
    ], $this->user);

    expect($ticket->fresh()->about_id)->toBe($uuid)
        ->and($ticket->fresh()->about)->toBeInstanceOf(AboutUuidStub::class)
        ->and($ticket->fresh()->about->getKey())->toBe($uuid)
        ->and(Ticket::query()->about($record)->pluck('id')->all())->toBe([$ticket->id]);
});
