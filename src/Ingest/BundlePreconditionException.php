<?php

namespace Drupal\flat_deposit\Ingest;

/**
 * A bundle job cannot start; nothing has been prepared or moved yet.
 *
 * The job fails as an ordinary, retryable failure instead of entering
 * operator recovery.
 */
class BundlePreconditionException extends \RuntimeException {
}
