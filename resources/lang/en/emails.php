<?php

return [
    'inbound' => [
        'processed' => 'Inbound email processed successfully.',
        'failed' => 'Failed to process inbound email.',
        'ignored' => 'Inbound email ignored.',
        'auto_reply' => 'Automatic reply, not added to a ticket.',
        'duplicate' => 'Duplicate email detected, skipping.',
        'no_sender' => 'Could not determine sender email address.',
        'no_user' => 'No user found for email address :email.',
        'ticket_created' => 'New ticket created from email.',
        'comment_added' => 'Comment added to ticket from email.',
        'attachment_type_refused' => 'Attachment ":name" was not kept: this file type is not allowed.',
        'attachment_size_refused' => 'Attachment ":name" was not kept: the file is too large.',
        'over_limit' => 'This sender reached the daily limit of new tickets.',
        'related_ticket' => 'This email seems to belong to ticket :reference, but it did not qualify as an answer to it.',
        'sender_not_verified' => 'The sender of this email could not be verified. The address may be forged.',
        'no_fallback_department' => 'No department matches the configured fallback ":slug".',
    ],

    'threading' => [
        'matched_by_header' => 'Matched to ticket via email header.',
        'matched_by_reference' => 'Matched to ticket via subject reference.',
        'no_match' => 'No existing ticket found, creating new ticket.',
    ],

    'channels' => [
        'imap' => 'IMAP',
        'mailgun' => 'Mailgun',
        'sendgrid' => 'SendGrid',
    ],

    'errors' => [
        'driver_not_installed' => 'The :driver driver requires the :package package. Please install it via: composer require :package',
        'connection_failed' => 'Failed to connect to mail server: :error',
        'invalid_signature' => 'Invalid webhook signature.',
        'channel_not_found' => 'Email channel not found.',
        'channel_inactive' => 'Email channel is not active.',
        'processing_error' => 'Error processing email: :error',
    ],
];
