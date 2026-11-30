<?php

declare(strict_types=1);

namespace Drupal\trash\Plugin\views\field;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityListBuilder;
use Drupal\views\Attribute\ViewsField;
use Drupal\views\Plugin\views\field\EntityOperations;

/**
 * Renders operations links for trashed entities without a list builder.
 *
 * @ingroup views_field_handlers
 */
#[ViewsField("trash_operations")]
class TrashOperations extends EntityOperations {

  /**
   * {@inheritdoc}
   */
  public function render($values) {
    $entity = $this->getEntity($values);
    if (empty($entity)) {
      return '';
    }

    $entity = $this->getEntityTranslationByRelationship($entity, $values);
    /** @var \Drupal\Core\Entity\EntityListBuilder $list_builder */
    $list_builder = $this->entityTypeManager->createHandlerInstance(EntityListBuilder::class, $entity->getEntityType());
    $cacheability = new CacheableMetadata();
    $operations = $list_builder->getOperations($entity, $cacheability);

    if ($this->options['destination']) {
      foreach ($operations as &$operation) {
        if (!isset($operation['query'])) {
          $operation['query'] = [];
        }
        $operation['query'] += $this->getDestinationArray();
      }
    }

    $build = [
      '#type' => 'operations',
      '#links' => $operations,
      '#attached' => [
        'library' => ['core/drupal.dialog.ajax'],
      ],
    ];
    // The operations can vary per user, for example with the 'restore own'
    // permissions, so their cacheability is kept, as core's EntityOperations
    // field does.
    $cacheability->applyTo($build);
    // @phpstan-ignore return.type
    return $build;
  }

}
