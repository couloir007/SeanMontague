<?php

declare(strict_types=1);

namespace Drupal\trash;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Transaction;
use Drupal\Core\Utility\Error;
use Psr\Log\LoggerInterface;

/**
 * A soft-delete or restore operation, with its transaction and callbacks.
 *
 * @internal
 *
 * @see \Drupal\trash\TrashManagerInterface::executeOperation()
 * @see \Drupal\trash\TrashManagerInterface::addOperationCallback()
 */
final class TrashOperation {

  /**
   * The callbacks that run after the operation ends.
   *
   * @var list<callable(bool): void>
   */
  private array $callbacks = [];

  public function __construct(
    private readonly Connection $connection,
    private readonly LoggerInterface $logger,
    private ?Transaction $transaction = NULL,
    private readonly ?TrashOperation $parent = NULL,
  ) {}

  /**
   * Adds a callback that runs after the operation ends.
   *
   * @param callable(bool): void $callback
   *   The callback.
   */
  public function addCallback(callable $callback): void {
    $this->callbacks[] = $callback;
  }

  /**
   * Commits the operation.
   *
   * The callbacks of a nested operation are handed to its parent.
   */
  public function commit(): void {
    if ($this->parent) {
      // Move the callbacks before the release of the savepoint, so a failed
      // release leaves them with the operation that is rolled back for it.
      array_push($this->parent->callbacks, ...$this->callbacks);
      $this->transaction = NULL;
      return;
    }

    try {
      // Leave the commit to the destructor: an explicit commit can throw after
      // a MySQL DDL statement committed the transaction.
      $this->transaction = NULL;
    }
    catch (\Throwable $e) {
      $this->runCallbacks(FALSE);
      throw $e;
    }

    // Wait for the end of the caller's transaction, if there is one.
    if ($this->connection->inTransaction()) {
      $this->connection->transactionManager()->addPostTransactionCallback($this->runCallbacks(...));
    }
    else {
      $this->runCallbacks(TRUE);
    }
  }

  /**
   * Rolls back the operation and runs its callbacks.
   *
   * A failed rollback is logged, so the caller gets the exception thrown by the
   * operation.
   */
  public function rollBack(): void {
    try {
      $this->transaction?->rollBack();
    }
    catch (\Throwable $e) {
      Error::logException($this->logger, $e);
    }
    // The destructor ends the transaction if the rollback failed, before the
    // callbacks read the stored state.
    try {
      $this->transaction = NULL;
    }
    catch (\Throwable $e) {
      Error::logException($this->logger, $e);
    }
    $this->runCallbacks(FALSE);
  }

  /**
   * Runs the callbacks, and logs the ones that throw.
   *
   * @param bool $committed
   *   TRUE after a commit, FALSE after a failure.
   */
  private function runCallbacks(bool $committed): void {
    foreach ($committed ? $this->callbacks : array_reverse($this->callbacks) as $callback) {
      try {
        $callback($committed);
      }
      catch (\Throwable $e) {
        Error::logException($this->logger, $e);
      }
    }
  }

}
