<?php

declare(strict_types=1);

namespace Drupal\trash;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\trash\Handler\TrashHandlerInterface;

/**
 * Provides an interface for the Trash manager.
 */
interface TrashManagerInterface {

  /**
   * Determines whether an entity type is supported by Trash.
   *
   * @param \Drupal\Core\Entity\EntityTypeInterface $entity_type
   *   An entity type object.
   *
   * @return bool
   *   TRUE if the entity type is supported, FALSE otherwise.
   */
  public function isEntityTypeSupported(EntityTypeInterface $entity_type): bool;

  /**
   * Determines whether Trash integration is enabled for an entity type/bundle.
   *
   * @param \Drupal\Core\Entity\EntityTypeInterface|string $entity_type
   *   An entity type object or ID.
   * @param string|null $bundle
   *   (optional) The bundle name.
   *
   * @return bool
   *   TRUE if the entity type/bundle is enabled, FALSE otherwise.
   */
  public function isEntityTypeEnabled(EntityTypeInterface|string $entity_type, ?string $bundle = NULL): bool;

  /**
   * Gets the IDs of all entity types which can use the Trash.
   *
   * @return string[]
   *   An array of all trash-enabled entity type IDs.
   */
  public function getEnabledEntityTypes(): array;

  /**
   * Enables Trash integration for an entity type.
   *
   * @param \Drupal\Core\Entity\EntityTypeInterface $entity_type
   *   An entity type object.
   *
   * @throws \InvalidArgumentException
   *   Thrown when Trash integration can not be enabled or is already enabled
   *   for an entity type.
   */
  public function enableEntityType(EntityTypeInterface $entity_type): void;

  /**
   * Disables Trash integration for an entity type.
   *
   * @param \Drupal\Core\Entity\EntityTypeInterface $entity_type
   *   An entity type object.
   */
  public function disableEntityType(EntityTypeInterface $entity_type): void;

  /**
   * Determines whether entity and views queries should be altered.
   *
   * @return bool
   *   TRUE whether Trash should alter entity and views queries.
   */
  public function shouldAlterQueries(): bool;

  /**
   * Determines the current trash context.
   *
   * @return string
   *   One of 'active', 'inactive' or 'ignore'.
   */
  public function getTrashContext(): string;

  /**
   * Sets the current trash context.
   *
   * @param string $context
   *   One of 'active', 'inactive' or 'ignore'.
   *
   * @return $this
   */
  public function setTrashContext(string $context): static;

  /**
   * Executes the given callback function in a specific trash context.
   *
   * @param string $context
   *   One of 'active', 'inactive' or 'ignore'.
   * @param callable(): T $function
   *   The callback to be executed.
   *
   * @return mixed
   *   The callable's return value.
   *
   * @template T
   * @phpstan-return T
   */
  public function executeInTrashContext($context, callable $function): mixed;

  /**
   * Runs a soft-delete or restore operation in a transaction or savepoint.
   *
   * Operations can be nested, like the soft-delete of a menu link together with
   * its node. The callbacks of a nested operation are kept until the outermost
   * operation ends. A nested operation that fails runs its own callbacks
   * immediately.
   *
   * @param \Drupal\Core\Database\Connection $connection
   *   The database connection of the entity storage. Nested operations must use
   *   the same connection.
   * @param callable(): T $function
   *   The operation. An exception thrown by it rolls back the transaction, runs
   *   the registered callbacks and is thrown again.
   *
   * @return mixed
   *   The callable's return value.
   *
   * @template T
   * @phpstan-return T
   */
  public function executeOperation(Connection $connection, callable $function): mixed;

  /**
   * Determines whether a soft-delete or restore operation is running.
   *
   * @return bool
   *   TRUE if an operation is running, FALSE otherwise.
   */
  public function isOperationActive(): bool;

  /**
   * Adds a callback that runs after the current operation ends.
   *
   * The callbacks run in order of their registration after a commit, and in
   * reverse order after a rollback. The entity caches can hold state that was
   * rolled back, so a callback must reset them before it loads an entity. A
   * callback that throws is logged and doesn't stop the other callbacks. The
   * callbacks are lost when the process exits.
   *
   * Outside an operation, the callback is attached to the active database
   * transaction, if there is one, and runs immediately otherwise. This covers
   * the trash hooks invoked by the save that removes a translation.
   *
   * When the caller has a transaction open around the operation, the callbacks
   * run when that root transaction ends. A rollback to a savepoint of the
   * caller can't be detected, so a callback must compare the stored entity with
   * the expected state before it changes anything outside the database. The
   * same check covers a rollback that failed, for example after a MySQL DDL
   * statement committed the transaction.
   *
   * @param callable(bool): void $callback
   *   The callback. It receives TRUE after a commit and FALSE after a failure.
   *   A DDL statement can have committed the changes made before the failure.
   */
  public function addOperationCallback(callable $callback): void;

  /**
   * Registers a trash handler.
   *
   * @param \Drupal\trash\Handler\TrashHandlerInterface $handler
   *   The trash handler service.
   * @param string $entity_type_id
   *   The entity type ID the handler is registered for.
   */
  public function addHandler(TrashHandlerInterface $handler, string $entity_type_id): void;

  /**
   * Gets the trash handler for a given entity type.
   *
   * @param string $entity_type_id
   *   The entity type ID.
   *
   * @return \Drupal\trash\Handler\TrashHandlerInterface|null
   *   The trash handler for the given entity type, or NULL if the entity type
   *   is not enabled.
   *
   * @see \Drupal\trash\Handler\TrashHandlerPass
   */
  public function getHandler(string $entity_type_id): ?TrashHandlerInterface;

  /**
   * Gets the base field definition for the 'deleted' field.
   *
   * @return \Drupal\Core\Field\BaseFieldDefinition
   *   The base field definition.
   */
  public function getDeletedFieldDefinition(): BaseFieldDefinition;

}
