<?php

declare(strict_types=1);

namespace Drupal\Tests\trash\Kernel;

use ColinODell\PsrTestLogger\TestLogger;
use Drupal\Core\Form\FormState;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\trash\Controller\TrashController;
use Drupal\trash\Plugin\QueueWorker\TrashEntityPurgeWorker;
use Drupal\trash\TrashEntityPurger;
use Drupal\trash_test\Entity\TrashTestEntity;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the auto-purge period and the purge cutoff on a monolingual site.
 *
 * @see \Drupal\trash\AutoPurgePeriod
 * @see \Drupal\trash\TrashEntityPurger
 * @see \Drupal\trash\Plugin\QueueWorker\TrashEntityPurgeWorker
 */
#[Group('trash')]
#[RunTestsInSeparateProcesses]
class TrashPurgeCutoffTest extends TrashKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected bool $installNode = FALSE;

  /**
   * Only entities deleted before the cutoff are purged.
   *
   * Without multiple configured languages the worker takes its whole-entity
   * path, which must honor the auto-purge cutoff just like the per-translation
   * path.
   */
  public function testCutoffIsHonored(): void {
    $now = \Drupal::time()->getRequestTime();
    $cutoff = $now - (30 * 86400);
    $recent = $now - 86400;
    $old_id = $this->createDeletedEntity($now - (40 * 86400));
    $recent_id = $this->createDeletedEntity($recent);

    // A legacy queue item without a cutoff purges nothing; the next cron run
    // re-enqueues the entities with a real cutoff.
    $this->runWorker([$old_id, $recent_id], NULL);
    $this->assertNotNull($this->loadTrashedEntity('trash_test_entity', $old_id), 'Legacy queue item without a cutoff purges nothing.');

    $this->runWorker([$old_id, $recent_id], $cutoff);
    $this->assertNull($this->loadTrashedEntity('trash_test_entity', $old_id), 'Entity past the purge window was purged.');
    $entity = $this->loadTrashedEntity('trash_test_entity', $recent_id);
    $this->assertNotNull($entity, 'Recently trashed entity survives a stale queue item.');
    $this->assertSame($recent, (int) $entity->get('deleted')->value);
  }

  /**
   * Every unit of a compound period counts towards the purge cutoff.
   */
  public function testCompoundPeriodCutoff(): void {
    $this->config('trash.settings')
      ->set('auto_purge', ['enabled' => TRUE, 'after' => '15 days, 12 hours'])
      ->save();
    $now = \Drupal::time()->getCurrentTime();
    $this->createDeletedEntity($now - (15 * 86400));
    $old_id = $this->createDeletedEntity($now - (16 * 86400));

    $this->container->get(TrashEntityPurger::class)->populatePurgeQueue('trash_test_entity');

    $queue = $this->container->get('queue')->get(TrashEntityPurger::PURGE_QUEUE_NAME);
    $this->assertSame(1, $queue->numberOfItems());
    $item = $queue->claimItem();
    $this->assertIsObject($item);
    $this->assertEquals([$old_id], array_values($item->data['batch']));
    // A daylight saving change inside the period moves the cutoff by an hour.
    $this->assertEqualsWithDelta($now - (15 * 86400) - (12 * 3600), $item->data['cutoff'], 3600 + 60);
  }

  /**
   * An unparsable period doesn't purge anything and isn't shown to users.
   */
  public function testUnparsablePeriod(): void {
    $logger = new TestLogger();
    $this->container->get(LoggerChannelFactoryInterface::class)
      ->get('trash')
      ->addLogger($logger);
    $this->storeAutoPurgePeriod('not a period');

    $this->setUpCurrentUser([], ['restore trash_test_entity entities']);
    $entity = TrashTestEntity::create(['label' => $this->randomString()]);
    $entity->save();
    $form_object = $this->getEntityTypeManager()->getFormObject('trash_test_entity', 'delete')->setEntity($entity);
    $form_state = new FormState();
    $form = $this->container->get('form_builder')->buildForm($form_object, $form_state);
    $this->assertStringContainsString('You can restore it from the trash at a later date if necessary.', (string) $form['description']['#markup']);

    $build = $this->container->get('class_resolver')->getInstanceFromDefinition(TrashController::class)->listing();
    $this->assertIsArray($build);
    $this->assertArrayNotHasKey('auto_purge_message', $build);

    $this->createDeletedEntity(\Drupal::time()->getCurrentTime() - (400 * 86400));
    $this->container->get(TrashEntityPurger::class)->populatePurgeQueue('trash_test_entity');
    $this->assertSame(0, $this->container->get('queue')->get(TrashEntityPurger::PURGE_QUEUE_NAME)->numberOfItems());
    $this->assertTrue($logger->hasRecordThatPasses(
      static fn (array $record): bool => ($record['context']['@value'] ?? '') === 'not a period',
      RfcLogLevel::ERROR,
    ));
  }

  /**
   * The settings accept compound periods and reject the others.
   */
  public function testPeriodValidation(): void {
    $typed_config = $this->container->get('config.typed');
    $data = $this->config('trash.settings')->getRawData();
    $periods = [
      '15 days, 12 hours' => TRUE,
      '1 month' => TRUE,
      'abc' => FALSE,
      '1 month ago' => FALSE,
      '0 days' => FALSE,
      'next saturday' => FALSE,
    ];
    foreach ($periods as $period => $valid) {
      $data['auto_purge'] = ['enabled' => TRUE, 'after' => $period];
      $violations = $typed_config->createFromNameAndData('trash.settings', $data)->validate();
      // The base class writes only some keys of trash.settings, so the other
      // keys have violations of their own.
      $messages = [];
      foreach ($violations as $violation) {
        if ($violation->getPropertyPath() === 'auto_purge.after') {
          $messages[] = (string) $violation->getMessage();
        }
      }
      $this->assertSame($valid, $messages === [], sprintf("The period '%s' is %s. Violations: %s", $period, $valid ? 'valid' : 'invalid', implode('; ', $messages)));
    }
  }

  /**
   * Stores an auto-purge period without validating it.
   *
   * The config schema checker of kernel tests rejects an invalid period on
   * save, so this writes to the config storage directly.
   */
  private function storeAutoPurgePeriod(string $period): void {
    $data = $this->config('trash.settings')->getRawData();
    $data['auto_purge'] = ['enabled' => TRUE, 'after' => $period];
    $this->container->get('config.storage')->write('trash.settings', $data);
    $this->container->get('config.factory')->reset('trash.settings');
  }

  /**
   * Creates an entity with the given deleted timestamp.
   */
  private function createDeletedEntity(int $timestamp): int|string {
    $entity = TrashTestEntity::create(['label' => $this->randomString()]);
    $entity->set('deleted', $timestamp);
    $entity->save();
    return $entity->id();
  }

  /**
   * Runs the purge worker for the given entities with the given cutoff.
   *
   * @param array<int|string> $ids
   *   The entity IDs for the queue item batch.
   * @param int|null $cutoff
   *   The cutoff timestamp, or NULL to build a legacy item without one.
   */
  private function runWorker(array $ids, ?int $cutoff): void {
    $worker = TrashEntityPurgeWorker::create(
      $this->container,
      [],
      'trash_entity_purge',
      ['id' => 'trash_entity_purge'],
    );
    $worker->setStringTranslation($this->container->get('string_translation'));
    $item = [
      'batch' => $ids,
      'entity_type_id' => 'trash_test_entity',
    ];
    if ($cutoff !== NULL) {
      $item['cutoff'] = $cutoff;
    }
    $worker->processItem($item);
  }

}
