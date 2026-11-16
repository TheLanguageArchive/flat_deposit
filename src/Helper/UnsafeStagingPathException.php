<?php

namespace Drupal\flat_deposit\Helper;

/**
 * Thrown when a name cannot safely be used as a staging directory segment.
 *
 * Extends FlatBundleException so FlatBundleHelper::moveBundleData() treats
 * it as an ordinary, non-destructive move failure.
 */
class UnsafeStagingPathException extends FlatBundleException
{
}
