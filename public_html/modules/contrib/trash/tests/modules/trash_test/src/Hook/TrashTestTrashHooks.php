<?php

declare(strict_types=1);

namespace Drupal\trash_test\Hook;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\file\FileInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Records trash lifecycle hook invocations for tests.
 *
 * Recording is armed by setting 'record_trash_hooks' to TRUE in the
 * 'trash_test' key-value collection. Each invocation is appended to the
 * 'trash_hook_calls' entry with the hook name, the entity type ID and ID,
 * and the langcodes or timestamps context the hook received.
 */
class TrashTestTrashHooks {

  /**
   * The source and target URIs of the recorded hook_file_move() calls.
   *
   * Kept in memory, since a rollback would remove database records.
   *
   * @var list<array{string|null, string|null}>
   */
  public static array $fileMoves = [];

  public function __construct(
    #[Autowire(service: 'keyvalue')]
    protected KeyValueFactoryInterface $keyValueFactory,
  ) {}

  /**
   * Implements hook_entity_pre_trash_delete().
   */
  #[Hook('entity_pre_trash_delete')]
  public function entityPreTrashDelete(EntityInterface $entity, array $langcodes): void {
    $this->record('entity_pre_trash_delete', $entity, $langcodes);
  }

  /**
   * Implements hook_entity_trash_delete().
   */
  #[Hook('entity_trash_delete')]
  public function entityTrashDelete(EntityInterface $entity, array $langcodes): void {
    $this->record('entity_trash_delete', $entity, $langcodes);
    $this->failFor('failing_post_hook', $entity);
  }

  /**
   * Implements hook_entity_pre_trash_restore().
   */
  #[Hook('entity_pre_trash_restore')]
  public function entityPreTrashRestore(EntityInterface $entity, array $langcodes): void {
    $this->record('entity_pre_trash_restore', $entity, $langcodes);
  }

  /**
   * Implements hook_entity_trash_restore().
   */
  #[Hook('entity_trash_restore')]
  public function entityTrashRestore(EntityInterface $entity, array $deleted_timestamps): void {
    $this->record('entity_trash_restore', $entity, $deleted_timestamps);
    $this->failFor('failing_post_hook', $entity);
  }

  /**
   * Implements hook_entity_presave().
   *
   * Fails the save of the entity whose UUID is in the 'failing_save' entry of
   * the 'trash_test' key-value collection, like a module whose hook throws.
   */
  #[Hook('entity_presave')]
  public function entityPresave(EntityInterface $entity): void {
    $this->failFor('failing_save', $entity);
  }

  /**
   * Implements hook_file_move().
   *
   * Appends the URIs to static::$fileMoves when recording is armed.
   */
  #[Hook('file_move')]
  public function fileMove(FileInterface $file, FileInterface $source): void {
    if ($this->keyValueFactory->get('trash_test')->get('record_trash_hooks')) {
      static::$fileMoves[] = [$source->getFileUri(), $file->getFileUri()];
    }
  }

  /**
   * Throws an exception for the entity whose UUID is in a key-value entry.
   */
  protected function failFor(string $key, EntityInterface $entity): void {
    if ($entity->uuid() !== NULL && $this->keyValueFactory->get('trash_test')->get($key) === $entity->uuid()) {
      throw new \RuntimeException("The '$key' entry is set for this entity.");
    }
  }

  /**
   * Appends a hook invocation to the log when recording is armed.
   */
  protected function record(string $hook, EntityInterface $entity, array $context): void {
    $store = $this->keyValueFactory->get('trash_test');
    if (!$store->get('record_trash_hooks')) {
      return;
    }
    $calls = $store->get('trash_hook_calls', []);
    $calls[] = [
      'hook' => $hook,
      'entity_type_id' => $entity->getEntityTypeId(),
      'entity_id' => $entity->id(),
      'context' => $context,
    ];
    $store->set('trash_hook_calls', $calls);
  }

}
