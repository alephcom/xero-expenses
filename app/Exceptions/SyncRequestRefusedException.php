<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A Xero sync was not started. The message is safe to show to the user.
 */
class SyncRequestRefusedException extends RuntimeException {}
