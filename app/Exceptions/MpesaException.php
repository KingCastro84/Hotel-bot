<?php

namespace App\Exceptions;

use RuntimeException;

/** Something went wrong talking to Safaricom. The message is safe to log, not to show customers. */
class MpesaException extends RuntimeException
{
}
