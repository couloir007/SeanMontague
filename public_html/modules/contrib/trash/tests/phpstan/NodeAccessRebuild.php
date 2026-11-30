<?php

declare(strict_types=1);

namespace Drupal\node;

/**
 * Stub of core's NodeAccessRebuild for static analysis below Drupal 11.4.
 *
 * @see phpstan-bootstrap.php
 */
class NodeAccessRebuild {

  /**
   * Rebuilds the node access database.
   */
  public function rebuild(bool $batch_mode = FALSE): void {}

  /**
   * Performs a batch operation of the rebuild.
   */
  public function batchOperation(array &$context): void {}

}
