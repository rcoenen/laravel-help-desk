<?php

use Illuminate\Notifications\Notification;
use JeffersonGoncalves\HelpDesk\Enums\TicketStatus;
use JeffersonGoncalves\HelpDesk\Models\Department;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Models\TicketComment;
use JeffersonGoncalves\HelpDesk\Notifications\GuestReplyNotification;
use JeffersonGoncalves\HelpDesk\Tests\TestUser;
use Symfony\Component\Mime\Email;

/**
 * Discovers every notification in src/Notifications and resolves its
 * constructor arguments by type so a newly added notification that forgets
 * MarksMailAsAutomated fails here automatically.
 */
it('marks every package notification as automated mail', function () {
    $requester = TestUser::create(['name' => 'Jane Requester', 'email' => 'jane@example.com']);
    $author = TestUser::create(['name' => 'Agent Smith', 'email' => 'agent@example.com']);
    $department = Department::create(['name' => 'Support', 'slug' => 'support', 'is_active' => true]);

    $ticket = Ticket::create([
        'department_id' => $department->id,
        'user_type' => $requester->getMorphClass(),
        'user_id' => $requester->id,
        'title' => 'Test Ticket',
        'description' => 'Test description',
        'status' => TicketStatus::Open,
    ]);

    $comment = TicketComment::create([
        'ticket_id' => $ticket->id,
        'body' => 'A reply.',
        'type' => 'reply',
        'is_internal' => false,
        'author_type' => $author->getMorphClass(),
        'author_id' => $author->id,
    ]);

    $directory = dirname(__DIR__, 3).'/src/Notifications';
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory));
    $classes = [];

    foreach ($iterator as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $relative = str_replace(
            [$directory.DIRECTORY_SEPARATOR, '.php', DIRECTORY_SEPARATOR],
            ['', '', '\\'],
            $file->getPathname()
        );
        $class = 'JeffersonGoncalves\\HelpDesk\\Notifications\\'.$relative;

        if (! class_exists($class) || ! is_subclass_of($class, Notification::class)) {
            continue;
        }

        if ((new ReflectionClass($class))->isAbstract()) {
            continue;
        }

        // Carries what a person wrote, to a person: not automated mail.
        if ($class === GuestReplyNotification::class) {
            continue;
        }

        $classes[] = $class;
    }

    sort($classes);

    expect($classes)->not->toBeEmpty();

    $fixtures = [
        Ticket::class => $ticket,
        TicketComment::class => $comment,
        TicketStatus::class => TicketStatus::Open,
    ];

    $previousThreading = config('help-desk.email.threading_enabled');

    try {
        foreach ([true, false] as $threadingEnabled) {
            config()->set('help-desk.email.threading_enabled', $threadingEnabled);

            foreach ($classes as $class) {
                $reflection = new ReflectionClass($class);
                $args = [];

                foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
                    $type = $parameter->getType();

                    if ($type instanceof ReflectionNamedType && array_key_exists($type->getName(), $fixtures)) {
                        $args[] = $fixtures[$type->getName()];
                    } elseif ($parameter->isDefaultValueAvailable()) {
                        $args[] = $parameter->getDefaultValue();
                    } else {
                        test()->fail("Cannot instantiate {$class}: add a fixture for parameter \${$parameter->getName()}.");
                    }
                }

                $notification = $reflection->newInstanceArgs($args);
                $mail = $notification->toMail($requester);
                $symfonyMessage = new Email;

                foreach ($mail->callbacks as $callback) {
                    $callback($symfonyMessage);
                }

                $headers = $symfonyMessage->getHeaders();
                $context = "{$class} (threading_enabled=".($threadingEnabled ? 'true' : 'false').')';

                expect($headers->get('Auto-Submitted')?->getBodyAsString())
                    ->toBe('auto-generated', "Missing or wrong Auto-Submitted header on {$context}")
                    ->and($headers->get('X-Auto-Response-Suppress')?->getBodyAsString())
                    ->toBe('OOF, AutoReply', "Missing or wrong X-Auto-Response-Suppress header on {$context}");
            }
        }
    } finally {
        config()->set('help-desk.email.threading_enabled', $previousThreading);
    }
});
