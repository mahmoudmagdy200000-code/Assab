<?php

namespace Modules\Admin\Exceptions;

use RuntimeException;

/** MySQL reported a ticket allocator lock timeout before the ticket write. */
final class SupportTicketNumberLockTimeout extends RuntimeException {}
