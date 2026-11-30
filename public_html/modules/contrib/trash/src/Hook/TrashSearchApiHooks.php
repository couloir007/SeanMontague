<?php

declare(strict_types=1);

namespace Drupal\trash\Hook;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;
use Drupal\search_api\Plugin\search_api\datasource\ContentEntityTrackingManager;
use Drupal\trash\Trash;
use Drupal\trash\TrashManagerInterface;
use Drupal\workspaces\Event\WorkspacePostPublishEvent;
use Drupal\workspaces\WorkspaceInformationInterface;
use Drupal\workspaces\WorkspaceManagerInterface;
use Drupal\wse\Event\WorkspaceEvents;
use Drupal\wse\Event\WorkspaceRevertEvent;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Keeps Search API indexes in sync with the trash state of entities.
 *
 * Search API treats a trash or restore as an entity update and queues a
 * reindex. A fully trashed entity can't be loaded, so the "Trash status"
 * processor never sees it. The item then stays on the server or loses its
 * tracker row, depending on the index's "delete_on_fail" option. This class
 * updates the tracker and the server directly.
 *
 * Search API indexes hold Live content, so a trash or restore made in a
 * workspace only reaches them when the workspace is published.
 */
class TrashSearchApiHooks implements EventSubscriberInterface {

  /**
   * Entities that this class marked to be skipped by Search API tracking.
   *
   * @var \WeakMap<\Drupal\Core\Entity\ContentEntityInterface, true>
   */
  private \WeakMap $skippedEntities;

  public function __construct(
    protected TrashManagerInterface $trashManager,
    protected EntityTypeManagerInterface $entityTypeManager,
    #[Autowire(service: 'search_api.entity_datasource.tracking_manager')]
    protected ?ContentEntityTrackingManager $trackingManager = NULL,
    protected ?WorkspaceManagerInterface $workspaceManager = NULL,
    protected ?WorkspaceInformationInterface $workspaceInformation = NULL,
  ) {
    $this->skippedEntities = new \WeakMap();
  }

  /**
   * Implements hook_entity_pre_trash_delete() and hook_entity_pre_trash_restore().
   *
   * Without this, Search API reindexes the item inside the workspace. It can't
   * load a trashed entity there, so "delete_on_fail" removes the Live item.
   */
  #[Hook('entity_pre_trash_delete')]
  #[Hook('entity_pre_trash_restore')]
  public function skipWorkspaceTracking(EntityInterface $entity): void {
    if (!$this->trackingManager || !$entity instanceof ContentEntityInterface || !$this->isWorkspaceChange($entity)) {
      return;
    }
    // PHPStan treats every magic entity property as a field.
    // @phpstan-ignore assign.propertyType
    $entity->search_api_skip_tracking = TRUE;
    $this->skippedEntities[$entity] = TRUE;
  }

  /**
   * Implements hook_entity_update().
   *
   * Removes the flag set by skipWorkspaceTracking(), so later saves of the same
   * object are tracked again. The trash post events don't fire for every save
   * that fired a pre event, so they can't be used for this.
   */
  #[Hook('entity_update', order: Order::Last)]
  public function clearSkipTracking(EntityInterface $entity): void {
    // Search API reads the flag in its own hook_entity_update(), so this runs
    // last.
    if ($entity instanceof ContentEntityInterface && isset($this->skippedEntities[$entity])) {
      unset($entity->search_api_skip_tracking, $this->skippedEntities[$entity]);
    }
  }

  /**
   * Implements hook_entity_trash_delete().
   */
  #[Hook('entity_trash_delete')]
  public function entityTrashDelete(EntityInterface $entity, array $langcodes): void {
    if (!$this->isWorkspaceChange($entity)) {
      $this->trackAfterOperation($entity, $langcodes, TRUE);
    }
  }

  /**
   * Implements hook_entity_trash_restore().
   */
  #[Hook('entity_trash_restore')]
  public function entityTrashRestore(EntityInterface $entity, array $deleted_timestamps): void {
    if (!$this->isWorkspaceChange($entity)) {
      $this->trackAfterOperation($entity, array_keys($deleted_timestamps), FALSE);
    }
  }

  /**
   * Syncs the indexes after a workspace is published.
   */
  public function onPostPublish(WorkspacePostPublishEvent $event): void {
    $this->syncRevisions($event->getPublishedRevisionIds());
  }

  /**
   * Syncs the indexes after a published workspace is reverted.
   */
  public function onPostRevert(WorkspaceRevertEvent $event): void {
    $this->syncRevisions($event->getRevertToRevisions());
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    $events = [];
    if (class_exists(WorkspacePostPublishEvent::class)) {
      $events[WorkspacePostPublishEvent::class][] = ['onPostPublish'];
    }
    if (class_exists(WorkspaceEvents::class)) {
      $events[WorkspaceEvents::WORKSPACE_POST_REVERT][] = ['onPostRevert'];
    }
    return $events;
  }

  /**
   * Checks whether a save of this entity only changes a workspace.
   */
  protected function isWorkspaceChange(EntityInterface $entity): bool {
    return $this->workspaceManager?->hasActiveWorkspace()
      && $this->workspaceInformation?->isEntitySupported($entity);
  }

  /**
   * Updates the indexes to match the trash state of revisions now in Live.
   *
   * A workspace can both trash and restore entities, and the publish and revert
   * operations don't fire the trash hooks. Inserting an item that's already
   * tracked doesn't change anything.
   *
   * @param array<string, array<int|string, int|string>> $revision_ids
   *   Entity IDs, keyed by revision ID and grouped by entity type ID.
   */
  protected function syncRevisions(array $revision_ids): void {
    if (!$this->trackingManager) {
      return;
    }

    $indexes = [];
    $items = [];
    $this->trashManager->executeInTrashContext('ignore', function () use ($revision_ids, &$indexes, &$items): void {
      $this->workspaceManager?->executeOutsideWorkspace(function () use ($revision_ids, &$indexes, &$items): void {
        foreach ($revision_ids as $entity_type_id => $ids) {
          $storage = $this->entityTypeManager->getStorage($entity_type_id);
          if (!$storage instanceof RevisionableStorageInterface || !$this->trashManager->isEntityTypeEnabled($entity_type_id)) {
            continue;
          }

          foreach ($storage->loadMultipleRevisions(array_keys($ids)) as $revision) {
            if (!$revision instanceof ContentEntityInterface || !$this->trashManager->isEntityTypeEnabled($entity_type_id, $revision->bundle())) {
              continue;
            }

            $langcodes = ['trackItemsDeleted' => [], 'trackItemsInserted' => []];
            foreach (array_keys($revision->getTranslationLanguages()) as $langcode) {
              $method = Trash::entityIsDeleted($revision->getTranslation($langcode)) ? 'trackItemsDeleted' : 'trackItemsInserted';
              $langcodes[$method][] = $langcode;
            }
            foreach ($langcodes as $method => $method_langcodes) {
              foreach ($this->getItemIdsByIndex($revision, $method_langcodes) as $index_id => [$index, $item_ids]) {
                $indexes[$index_id] = $index;
                foreach ($item_ids as $item_id) {
                  $items[$index_id][$method]['entity:' . $entity_type_id][] = $item_id;
                }
              }
            }
          }
        }
      });
    });

    // Each tracking call costs a tracker query and, for deletions, a request
    // to the search server, so they're made once per index for all entities.
    foreach ($items as $index_id => $methods) {
      foreach ($methods as $method => $item_ids_by_datasource) {
        foreach ($item_ids_by_datasource as $datasource_id => $item_ids) {
          $indexes[$index_id]->$method($datasource_id, $item_ids);
        }
      }
    }
  }

  /**
   * Tracks the translations once the soft-delete or restore has ended.
   *
   * The search server isn't part of the database transaction.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The trashed or restored entity.
   * @param array<int|string> $langcodes
   *   The affected langcodes.
   * @param bool $deleted
   *   TRUE if the translations were trashed, FALSE if they were restored.
   */
  protected function trackAfterOperation(EntityInterface $entity, array $langcodes, bool $deleted): void {
    // Don't load the entity again for sites without a matching index.
    if ($this->getItemIdsByIndex($entity, $langcodes) === []) {
      return;
    }
    $this->trashManager->addOperationCallback(function () use ($entity, $langcodes, $deleted): void {
      // The stored state decides, not the outcome of the operation. The change
      // can be gone after a commit, if the caller rolled back to a savepoint of
      // its own or changed the entity again. It can be stored after a failure,
      // if a DDL statement committed it before.
      $stored = $this->loadStored($entity);
      $langcodes = array_filter($langcodes, static function (int|string $langcode) use ($stored, $deleted): bool {
        $is_live = $stored
          && $stored->hasTranslation((string) $langcode)
          && !Trash::entityIsDeleted($stored->getTranslation((string) $langcode));
        return $is_live !== $deleted;
      });
      $this->trackTranslations($entity, $langcodes, $deleted ? 'trackItemsDeleted' : 'trackItemsInserted');
    });
  }

  /**
   * Loads the Live version of an entity from the database.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity.
   *
   * @return \Drupal\Core\Entity\ContentEntityInterface|null
   *   The stored entity, trashed or not, or NULL if it doesn't exist.
   */
  protected function loadStored(EntityInterface $entity): ?ContentEntityInterface {
    $load = function () use ($entity): ?ContentEntityInterface {
      $storage = $this->entityTypeManager->getStorage($entity->getEntityTypeId());
      $storage->resetCache([$entity->id()]);
      $stored = $storage->load($entity->id());
      return $stored instanceof ContentEntityInterface ? $stored : NULL;
    };
    return $this->trashManager->executeInTrashContext('ignore', fn () => $this->workspaceManager
      ? $this->workspaceManager->executeOutsideWorkspace($load)
      : $load());
  }

  /**
   * Passes the given translations to a Search API index tracking method.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The trashed or restored entity.
   * @param array<int|string> $langcodes
   *   The affected langcodes.
   * @param string $method
   *   Either 'trackItemsDeleted' or 'trackItemsInserted'.
   */
  protected function trackTranslations(EntityInterface $entity, array $langcodes, string $method): void {
    foreach ($this->getItemIdsByIndex($entity, $langcodes) as [$index, $item_ids]) {
      $index->$method('entity:' . $entity->getEntityTypeId(), $item_ids);
    }
  }

  /**
   * Gets the Search API item IDs of an entity's translations, per index.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity.
   * @param array<int|string> $langcodes
   *   The langcodes of the translations.
   *
   * @return array<string, array{\Drupal\search_api\IndexInterface, list<string>}>
   *   The index and the item IDs it can track, keyed by index ID. Indexes that
   *   don't track any of the translations are left out.
   */
  protected function getItemIdsByIndex(EntityInterface $entity, array $langcodes): array {
    if (!$this->trackingManager
      || !$entity instanceof ContentEntityInterface
      || $langcodes === []
      || !empty($entity->search_api_skip_tracking)) {
      return [];
    }

    $entity_type_id = $entity->getEntityTypeId();
    $datasource_id = 'entity:' . $entity_type_id;
    $item_ids = array_map(
      static fn ($langcode) => ContentEntityTrackingManager::formatItemId($entity_type_id, $entity->id(), (string) $langcode),
      $langcodes,
    );

    $result = [];
    foreach ($this->trackingManager->getIndexesForEntity($entity) as $index_id => $index) {
      $valid_ids = ContentEntityTrackingManager::filterValidItemIds($index, $datasource_id, $item_ids);
      if ($valid_ids) {
        $result[$index_id] = [$index, array_values($valid_ids)];
      }
    }
    return $result;
  }

}
