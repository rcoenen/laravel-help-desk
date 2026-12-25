<?php

namespace JeffersonGoncalves\HelpDesk\Mail;

enum SenderCheckResult: string
{
    case Passed = 'passed';
    case Failed = 'failed';
    case Unknown = 'unknown';
}
