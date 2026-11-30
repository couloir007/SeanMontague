<?php

declare(strict_types=1);

namespace Drupal\trash;

use Drupal\node\NodeAccessRebuild;

/**
 * Rebuilds node access grants for trashed nodes too.
 *
 * Core's rebuild deletes every node_access record and then writes grants back
 * only for the nodes its entity query and load return. In the 'active' trash
 * context trashed nodes are hidden from both, so they would lose all their
 * grants and become invisible to users without 'bypass node access', for
 * example in the trash listing.
 *
 * @see \Drupal\node\NodeAccessRebuild
 */
class TrashNodeAccessRebuild extends NodeAccessRebuild {

  /**
   * The trash manager.
   */
  protected TrashManagerInterface $trashManager;

  /**
   * Sets the trash manager.
   *
   * @param \Drupal\trash\TrashManagerInterface $trash_manager
   *   The trash manager.
   */
  public function setTrashManager(TrashManagerInterface $trash_manager): void {
    $this->trashManager = $trash_manager;
  }

  /**
   * {@inheritdoc}
   */
  public function rebuild(bool $batch_mode = FALSE): void {
    $this->trashManager->executeInTrashContext('ignore', fn () => parent::rebuild($batch_mode));
  }

  /**
   * {@inheritdoc}
   */
  public function batchOperation(array &$context): void {
    $this->trashManager->executeInTrashContext('ignore', function () use (&$context) {
      parent::batchOperation($context);
    });
  }

}
