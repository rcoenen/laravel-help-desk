<?php

use App\Models\User;
use JeffersonGoncalves\HelpDesk\Notifications\GuestReplyNotification;
use JeffersonGoncalves\HelpDesk\Notifications\GuestTicketConfirmationNotification;

return [

    /*
    |--------------------------------------------------------------------------
    | Driver
    |--------------------------------------------------------------------------
    |
    | Where the help desk data lives, from this application's point of view.
    |
    | "database" reads and writes it directly, through the connection below.
    |
    | "api" reaches a central application over a signed HTTP API and holds no
    | credentials for the support database at all. It serves the end-user side
    | only: operator actions throw, naming what to use instead.
    |
    */

    'driver' => env('HELPDESK_DRIVER', 'database'),

    /*
    |--------------------------------------------------------------------------
    | Database Connection
    |--------------------------------------------------------------------------
    |
    | The connection used by the help desk tables and migrations. Leave it null
    | to use the application's default connection. Point it at another
    | connection when several applications share one help desk database — for
    | example when satellite apps only expose the end-user side and the tickets
    | live in a central support database.
    |
    */

    'connection' => env('HELPDESK_DB_CONNECTION'),

    /*
    |--------------------------------------------------------------------------
    | Originating Application
    |--------------------------------------------------------------------------
    |
    | Identifies this application on the tickets it creates, so a shared help
    | desk database can tell them apart. Leave the key null in a single
    | application installation.
    |
    | With "scope_to_app" enabled, this application only ever reads its own
    | tickets. Leave it off in the central application that handles them all.
    |
    */

    'app' => [
        'key' => env('HELPDESK_APP_KEY'),
        'name' => env('HELPDESK_APP_NAME'),
    ],

    'scope_to_app' => env('HELPDESK_SCOPE_TO_APP', false),

    /*
    |--------------------------------------------------------------------------
    | Signed API
    |--------------------------------------------------------------------------
    |
    | Used when satellite applications reach the help desk over HTTP instead of
    | a shared database connection.
    |
    | "tolerance" is how many seconds a request's timestamp may be away from
    | now, in either direction. A nonce is also required and consumed once, so
    | a captured request cannot simply be replayed inside that window.
    |
    | Each client is keyed by its app key — the same value tickets carry — and
    | holds a list of secrets. Keep the current one first and the previous one
    | second to rotate without a flag day: deploy the new secret, roll the
    | satellites, then drop the old entry.
    |
    | The signature proves which application is calling. The acting user is
    | asserted by that application, so a leaked secret can impersonate any user
    | of that application and none of another.
    |
    */

    'api' => [
        /*
        | The satellite half. Only the "api" driver reads these: the URL of the
        | central application, and this application's own shared secret.
        */
        'url' => env('HELPDESK_API_URL'),
        'secret' => env('HELPDESK_API_SECRET'),
        'timeout' => env('HELPDESK_API_TIMEOUT', 10),

        /*
        | A file sent over the API travels base64 encoded inside the JSON body,
        | so it grows by a third and is held in memory on both sides. This cap
        | is therefore smaller than ticket.max_file_size, and deliberately so:
        | it is the ceiling of the inline approach, not a policy about files.
        | Larger attachments want a signed upload URL instead.
        */
        'max_inline_attachment' => env('HELPDESK_API_MAX_INLINE_ATTACHMENT', 2048), // KB

        'prefix' => 'help-desk/api',

        'middleware' => ['throttle:60,1'],

        'tolerance' => env('HELPDESK_API_TOLERANCE', 300),

        /*
        | Each client also declares the actor types it may act as — the morph
        | aliases its users are stored under. An application that claims an
        | actor type it did not register is rejected, so a satellite cannot
        | open a ticket that appears to come from another one.
        |
        | No clients means no API routes are registered at all.
        */
        'clients' => [
            // 'app-a' => [
            //     'secrets' => [
            //         env('HELPDESK_SECRET_APP_A'),
            //         env('HELPDESK_SECRET_APP_A_PREVIOUS'),
            //     ],
            //     'actor_types' => ['app-a-user'],
            // ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Models
    |--------------------------------------------------------------------------
    |
    | Define the models used by the help desk system. The user model is the
    | model that creates tickets, while the operator model is the model
    | that handles and manages tickets.
    |
    */

    'models' => [
        'user' => User::class,
        'operator' => User::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Ticket Settings
    |--------------------------------------------------------------------------
    */

    'ticket' => [
        'reference_prefix' => 'HD',
        'default_status' => 'open',
        'default_priority' => 'medium',
        'allowed_extensions' => [
            'jpg', 'jpeg', 'png', 'gif', 'pdf',
            'doc', 'docx', 'xls', 'xlsx', 'csv',
            'txt', 'zip',
        ],
        'max_file_size' => 10240, // KB
        'max_attachments_per_comment' => 5,
        'attachment_disk' => env('HELPDESK_ATTACHMENT_DISK', 'local'),
        'attachment_path' => 'help-desk/attachments',
        'auto_close_days' => null,
        'allow_reopen' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Email Settings
    |--------------------------------------------------------------------------
    */

    'email' => [
        'enabled' => env('HELPDESK_EMAIL_ENABLED', true),

        'from' => [
            'address' => env('HELPDESK_FROM_ADDRESS', env('MAIL_FROM_ADDRESS')),
            'name' => env('HELPDESK_FROM_NAME', env('MAIL_FROM_NAME')),
        ],

        'subject_prefix' => '[Help Desk #:reference]',
        'threading_enabled' => true,

        'inbound' => [
            'driver' => env('HELPDESK_INBOUND_DRIVER', null),

            'imap' => [
                'host' => env('HELPDESK_IMAP_HOST'),
                'port' => env('HELPDESK_IMAP_PORT', 993),
                'encryption' => env('HELPDESK_IMAP_ENCRYPTION', 'ssl'),
                'validate_cert' => env('HELPDESK_IMAP_VALIDATE_CERT', true),
                'username' => env('HELPDESK_IMAP_USERNAME'),
                'password' => env('HELPDESK_IMAP_PASSWORD'),
                'folder' => env('HELPDESK_IMAP_FOLDER', 'INBOX'),
                'mark_as_read' => true,
                'move_processed_to' => null,
                'poll_interval' => 5,
            ],

            'mailgun' => [
                'signing_key' => env('HELPDESK_MAILGUN_SIGNING_KEY'),
            ],

            'sendgrid' => [
                'webhook_username' => env('HELPDESK_SENDGRID_WEBHOOK_USERNAME'),
                'webhook_password' => env('HELPDESK_SENDGRID_WEBHOOK_PASSWORD'),
            ],

            'resend' => [
                'api_key' => env('HELPDESK_RESEND_API_KEY', env('RESEND_API_KEY')),
                'webhook_secret' => env('HELPDESK_RESEND_WEBHOOK_SECRET'),
            ],

            'postmark' => [
                'webhook_username' => env('HELPDESK_POSTMARK_WEBHOOK_USERNAME'),
                'webhook_password' => env('HELPDESK_POSTMARK_WEBHOOK_PASSWORD'),
            ],

            /*
            | Whether a ticket number in the subject is enough to add a mail
            | to that ticket. Anyone can type one, so turn it off when only an
            | answer to one of your own mails should join a ticket.
            */
            'match_subject_reference' => true,

            /*
            | The slug of the department that takes an email when none of its
            | addresses belongs to a channel. Null sends it to the first active
            | department.
            */
            'fallback_department' => env('HELPDESK_INBOUND_FALLBACK_DEPARTMENT'),

            /*
            | The names under which the receiving mail server signs its
            | Authentication-Results header, for example "mx.example.net". Only
            | those are believed. With none, no sender counts as verified.
            */
            'trusted_authserv_ids' => array_filter(explode(',', (string) env('HELPDESK_INBOUND_TRUSTED_AUTHSERV_IDS', ''))),

            /*
            | Mail to a department that accepts guests only joins a ticket, and
            | only gets a confirmation, when its sender is verified. False skips
            | that check, so a forged address is taken for the real one.
            */
            'verify_sender' => env('HELPDESK_INBOUND_VERIFY_SENDER', true),

            /*
            | Classes implementing Contracts\InboundEmailFilter. The first one
            | that handles an email keeps it from becoming a ticket or a reply.
            */
            'filters' => [],

            /*
            | Used by help-desk:recover-inbound, which you schedule yourself.
            | It asks the provider for the emails of the last "lookback_days"
            | and brings in the missing ones older than "grace_minutes"; newer
            | ones are left to the webhook. It also retries what is pending or
            | failed, "max_attempts" times, with a pause that doubles from
            | "first_pause_minutes" to at most a day.
            */
            'recovery' => [
                'lookback_days' => 29,
                'grace_minutes' => 60,
                'max_attempts' => 24,
                'first_pause_minutes' => 10,
            ],

            'store_raw_payload' => env('HELPDESK_STORE_RAW_PAYLOAD', false),
            'retention_days' => 30,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Webhook Settings
    |--------------------------------------------------------------------------
    */

    'webhooks' => [
        'prefix' => 'help-desk/webhooks',

        /*
        | Middleware applied to all inbound webhook routes. A throttle is
        | enabled by default to mitigate abuse. Each webhook route also
        | applies its own signature/credential verification middleware,
        | which fails closed when the corresponding secret is not set.
        */
        'middleware' => ['throttle:60,1'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Notification Settings
    |--------------------------------------------------------------------------
    */

    'notifications' => [
        'channels' => ['mail'],

        'notify_on' => [
            'ticket_created' => true,
            'ticket_assigned' => true,
            'ticket_status_changed' => true,
            'comment_added' => true,
            'ticket_closed' => true,

            // Operators: the assigned one, or else every operator of the
            // department who has not turned email off for it (the
            // email_notifications column on help_desk_department_operator).
            'operator_new_ticket' => true,
            'operator_requester_reply' => true,
        ],

        'queue' => env('HELPDESK_NOTIFICATION_QUEUE', 'default'),

        /*
        | Mails to a requester without an account. "reply" carries the text of
        | a staff reply and is used for departments with reply_text_in_mail,
        | whatever notify_on.comment_added says: for them the mail is the
        | answer, not a notice about it. "confirmation" tells them a message
        | arrived, for departments with mail_confirmation. To use your own
        | words, name a class that extends the one given here. For only the
        | body, name a Blade view in "reply_view" or "confirmation_view"; the
        | subject stays a translation line. Both receive the $ticket, and the
        | reply also the $comment and its $text, plain text to be escaped.
        |
        | The files of a reply go along. "max_reply_attachments_size" is for a
        | form to check before it sends: mail grows them by a third, and many
        | mail servers refuse more than 25 MB.
        */
        'guest' => [
            'reply' => GuestReplyNotification::class,
            'reply_view' => null,
            'max_reply_attachments_size' => 15360, // KB, all files together
            // Slugs of departments whose mailed replies take no files.
            'departments_without_reply_files' => [],
            'confirmation' => GuestTicketConfirmationNotification::class,
            'confirmation_view' => null,
            // Whether they are told that their ticket changed status or closed.
            'status' => true,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Feedback (CSAT) Settings
    |--------------------------------------------------------------------------
    |
    | How many days after a ticket reaches a closed or resolved state a
    | requester may still submit satisfaction feedback for it.
    |
    */

    'feedback' => [
        'window_days' => 14,

        // Reopens a ticket automatically when the submitted rating is at or
        // below the threshold. Off by default: this changes what happens
        // after a customer submits feedback, and an existing install should
        // not have its tickets start reopening themselves without opting in.
        'auto_reopen' => [
            'enabled' => false,
            'rating_threshold' => 1,
            'comment' => 'Ticket automatically reopened due to a low satisfaction rating.',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Register Default Listeners
    |--------------------------------------------------------------------------
    |
    | When enabled, the package will automatically register its default
    | event listeners for notifications and history logging.
    |
    */

    'register_default_listeners' => true,

];
