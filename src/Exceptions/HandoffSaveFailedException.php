<?php

namespace STS\ZipStream\Exceptions;

use RuntimeException;

/**
 * The hand-off server took a saveTo() but didn't finish it. PHP doesn't retry:
 * the failure would likely repeat, and the server may already have been writing.
 */
class HandoffSaveFailedException extends RuntimeException
{
}
