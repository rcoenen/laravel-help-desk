<?php

namespace JeffersonGoncalves\HelpDesk\Exceptions;

/**
 * The provider has the email but does not hand out its content, because the
 * account was over its quota when it arrived.
 */
class EmailContentLockedException extends EmailProcessingException {}
