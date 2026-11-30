<?php

declare(strict_types=1);

namespace Drupal\Tests\trash\Kernel;

use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\NodeInterface;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use Drupal\search_api\IndexInterface;
use Drupal\trash\TrashStorageInterface;
use Drupal\workspaces\Entity\Workspace;
use Drupal\workspaces\WorkspaceInterface;
use Drupal\wse\WorkspaceReverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Search API integration when trashing and restoring entities.
 */
#[Group('trash')]
#[RunTestsInSeparateProcesses]
class TrashSearchApiTest extends TrashKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'language',
    'options',
    'search_api',
    'search_api_test',
    'views',
    'workspaces',
    'workspaces_ui',
    'wse',
  ];

  /**
   * The test index.
   */
  protected IndexInterface $index;

  /**
   * The test workspace.
   */
  protected WorkspaceInterface $workspace;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installSchema('search_api', ['search_api_item']);
    $this->installEntitySchema('search_api_task');
    $this->installConfig(['language', 'search_api', 'system', 'views', 'wse']);
    $this->installSchema('workspaces', ['workspace_association']);
    if (isset(workspaces_schema()['workspace_association_revision'])) {
      $this->installSchema('workspaces', ['workspace_association_revision']);
    }
    $this->installSchema('wse', ['workspace_published_revisions']);
    $this->installEntitySchema('workspace');

    ConfigurableLanguage::createFromLangcode('sv')->save();
    $this->workspace = Workspace::create(['id' => 'stage', 'label' => 'Stage']);
    $this->workspace->save();
    $this->setCurrentUser($this->createUser(['administer workspaces', 'view any workspace']));

    Server::create([
      'id' => 'test_server',
      'name' => 'Test server',
      'backend' => 'search_api_test',
    ])->save();
    $this->index = Index::create([
      'id' => 'test_index',
      'name' => 'Test index',
      'status' => TRUE,
      'server' => 'test_server',
      'datasource_settings' => [
        'entity:node' => [],
      ],
      'tracker_settings' => [
        'default' => [],
      ],
      'processor_settings' => [
        'trash_status' => [],
      ],
      'options' => [
        'index_directly' => TRUE,
      ],
    ]);
    $this->index->save();
  }

  /**
   * Tests that trashed entities leave the index and restored ones come back.
   */
  #[DataProvider('providerDeleteOnFail')]
  public function testTrashAndRestore(bool $delete_on_fail): void {
    $this->index->setOption('delete_on_fail', $delete_on_fail)->save();

    $node = $this->createNode(['type' => 'article']);
    $item_id = 'entity:node/' . $node->id() . ':en';
    $this->triggerPostRequestIndexing();
    $this->assertIndexed($item_id, TRUE);
    $this->assertTracked($item_id, TRUE);

    $node->delete();
    $this->triggerPostRequestIndexing();
    $this->assertIndexed($item_id, FALSE);
    $this->assertTracked($item_id, FALSE);

    $storage = $this->getEntityTypeManager()->getStorage('node');
    assert($storage instanceof TrashStorageInterface);
    $storage->restoreFromTrash([$this->forceLoadEntity($storage, $node->id())]);
    $this->triggerPostRequestIndexing();
    $this->assertIndexed($item_id, TRUE);
    $this->assertTracked($item_id, TRUE);

    // A failed soft-delete doesn't reach the server.
    $key_value = \Drupal::keyValue('trash_test');
    $key_value->set('failing_post_hook', $node->uuid());
    try {
      $storage->load($node->id())->delete();
      $this->fail('The exception of the hook must be rethrown.');
    }
    catch (\RuntimeException) {
      // Expected.
    }
    $key_value->delete('failing_post_hook');
    $this->assertIndexed($item_id, TRUE);
    $this->triggerPostRequestIndexing();
    $this->assertIndexed($item_id, TRUE);
    $this->assertTracked($item_id, TRUE);

    // The server is updated when the transaction of the caller is committed. A
    // soft-delete that the caller rolled back to a savepoint doesn't reach it.
    $database = \Drupal::database();
    $transaction = $database->startTransaction();
    $savepoint = $database->startTransaction();
    $storage->load($node->id())->delete();
    $savepoint->rollBack();
    unset($savepoint);
    $storage->resetCache();
    unset($transaction);
    $this->assertIndexed($item_id, TRUE);
    $this->assertTracked($item_id, TRUE);

    $transaction = $database->startTransaction();
    $storage->load($node->id())->delete();
    $this->assertIndexed($item_id, TRUE);
    unset($transaction);
    $this->assertIndexed($item_id, FALSE);
    $this->assertTracked($item_id, FALSE);

    // A callback that fails after the commit doesn't reverse the restore.
    $failing_callback = static fn () => throw new \RuntimeException('Tracking failed.');
    $trash_manager = $this->getTrashManager();
    $trash_manager->executeOperation($database, function () use ($trash_manager, $storage, $node, $failing_callback): void {
      $trash_manager->addOperationCallback($failing_callback);
      $storage->restoreFromTrash([$this->forceLoadEntity($storage, $node->id())]);
    });
    $this->assertNotNull($storage->load($node->id()));
    $this->assertTracked($item_id, TRUE);

    // On MySQL, the DDL statement commits the soft-delete before the operation
    // fails.
    // The index follows the stored state on every database.
    $this->triggerPostRequestIndexing();
    $this->assertIndexed($item_id, TRUE);
    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
      $warnings[] = $message;
      return TRUE;
    }, E_USER_WARNING);
    try {
      $trash_manager->executeOperation($database, function () use ($database, $storage, $node): void {
        $storage->load($node->id())->delete();
        $database->schema()->createTable('trash_test_ddl', ['fields' => ['id' => ['type' => 'int']]]);
        throw new \RuntimeException('Failed after the DDL statement.');
      });
    }
    catch (\RuntimeException $e) {
      $this->assertSame('Failed after the DDL statement.', $e->getMessage());
    }
    finally {
      restore_error_handler();
    }
    $is_live = $storage->load($node->id()) !== NULL;
    $is_mysql = $database->databaseType() === 'mysql';
    $this->assertSame(!$is_mysql, $is_live);
    $this->assertSame($is_mysql ? ['Transaction::rollBack() failed because of a prior execution of a DDL statement.'] : [], $warnings);
    $this->assertIndexed($item_id, $is_live);
    $this->assertTracked($item_id, $is_live);
  }

  /**
   * Data provider for ::testTrashAndRestore().
   */
  public static function providerDeleteOnFail(): array {
    return [
      'delete_on_fail enabled' => [TRUE],
      'delete_on_fail disabled' => [FALSE],
    ];
  }

  /**
   * Tests that a trash in a workspace only reaches the index when published.
   */
  #[DataProvider('providerDeleteOnFail')]
  public function testTrashInWorkspace(bool $delete_on_fail): void {
    $this->index->setOption('delete_on_fail', $delete_on_fail)->save();

    $trashed_nodes = [$this->createNode(['type' => 'article']), $this->createNode(['type' => 'article'])];
    $edited_node = $this->createNode(['type' => 'article']);
    $trashed_item_ids = array_map(static fn ($node) => 'entity:node/' . $node->id() . ':en', $trashed_nodes);
    $edited_item_id = 'entity:node/' . $edited_node->id() . ':en';
    $this->triggerPostRequestIndexing();

    $this->container->get('workspaces.manager')->executeInWorkspace($this->workspace->id(), function () use ($trashed_nodes, $edited_node): void {
      $storage = $this->getEntityTypeManager()->getStorage('node');
      $storage->delete($storage->loadMultiple(array_map(static fn ($node) => $node->id(), $trashed_nodes)));
      $storage->load($edited_node->id())->setTitle('Edited')->save();
      $this->triggerPostRequestIndexing();
    });
    foreach ($trashed_item_ids as $item_id) {
      $this->assertIndexed($item_id, TRUE);
      $this->assertTracked($item_id, TRUE);
    }

    $this->workspace->publish();
    $this->triggerPostRequestIndexing();
    foreach ($trashed_item_ids as $item_id) {
      $this->assertIndexed($item_id, FALSE);
      $this->assertTracked($item_id, FALSE);
    }
    $this->assertIndexed($edited_item_id, TRUE);
    $this->assertTracked($edited_item_id, TRUE);

    $this->container->get(WorkspaceReverter::class)->revert($this->workspace);
    $this->triggerPostRequestIndexing();
    foreach ($trashed_item_ids as $item_id) {
      $this->assertIndexed($item_id, TRUE);
      $this->assertTracked($item_id, TRUE);
    }
  }

  /**
   * Tests that a restore in a workspace only reaches the index when published.
   */
  public function testRestoreInWorkspace(): void {
    $node = $this->createNode(['type' => 'article']);
    $item_id = 'entity:node/' . $node->id() . ':en';
    $node->delete();
    $this->triggerPostRequestIndexing();

    $storage = $this->getEntityTypeManager()->getStorage('node');
    assert($storage instanceof TrashStorageInterface);
    $this->container->get('workspaces.manager')->executeInWorkspace($this->workspace->id(), function () use ($storage, $node): void {
      $storage->restoreFromTrash([$this->forceLoadEntity($storage, $node->id())]);
      $this->triggerPostRequestIndexing();
    });
    $this->assertIndexed($item_id, FALSE);
    $this->assertTracked($item_id, FALSE);

    $this->workspace->publish();
    $this->triggerPostRequestIndexing();
    $this->assertIndexed($item_id, TRUE);
    $this->assertTracked($item_id, TRUE);
  }

  /**
   * Tests trashing and restoring a single translation.
   */
  public function testTranslation(): void {
    $node = $this->createNode(['type' => 'article']);
    $node->addTranslation('sv', ['title' => 'Swedish'])->save();
    $en_item_id = 'entity:node/' . $node->id() . ':en';
    $sv_item_id = 'entity:node/' . $node->id() . ':sv';
    $this->triggerPostRequestIndexing();
    $this->assertIndexed($sv_item_id, TRUE);

    $node->removeTranslation('sv');
    $node->save();
    $this->triggerPostRequestIndexing();
    $this->assertIndexed($en_item_id, TRUE);
    $this->assertTracked($en_item_id, TRUE);
    $this->assertIndexed($sv_item_id, FALSE);
    $this->assertTracked($sv_item_id, FALSE);

    $storage = $this->getEntityTypeManager()->getStorage('node');
    assert($storage instanceof TrashStorageInterface);
    $storage->restoreFromTrash([$this->forceLoadEntity($storage, $node->id())], ['sv']);
    $this->triggerPostRequestIndexing();
    $this->assertIndexed($sv_item_id, TRUE);
    $this->assertTracked($sv_item_id, TRUE);

    $workspace_node = $this->container->get('workspaces.manager')->executeInWorkspace($this->workspace->id(), function () use ($storage, $node) {
      $workspace_node = $storage->load($node->id());
      $this->assertInstanceOf(NodeInterface::class, $workspace_node);
      $workspace_node->removeTranslation('sv');
      $workspace_node->save();
      $this->triggerPostRequestIndexing();
      return $workspace_node;
    });
    $this->assertFalse(isset($workspace_node->search_api_skip_tracking));
    $this->assertIndexed($en_item_id, TRUE);
    $this->assertIndexed($sv_item_id, TRUE);
    $this->assertTracked($sv_item_id, TRUE);

    $this->workspace->publish();
    $this->triggerPostRequestIndexing();
    $this->assertIndexed($en_item_id, TRUE);
    $this->assertTracked($en_item_id, TRUE);
    $this->assertIndexed($sv_item_id, FALSE);
    $this->assertTracked($sv_item_id, FALSE);
  }

  /**
   * Tests that a restore doesn't track languages excluded from the index.
   */
  public function testRestoreWithExcludedLanguage(): void {
    $datasource = $this->index->getDatasource('entity:node');
    $datasource->setConfiguration([
      'bundles' => ['default' => TRUE, 'selected' => []],
      'languages' => ['default' => FALSE, 'selected' => ['en']],
    ]);
    $this->index->save();

    $node = $this->createNode(['type' => 'article']);
    $node->addTranslation('sv', ['title' => 'Swedish'])->save();
    $en_item_id = 'entity:node/' . $node->id() . ':en';
    $sv_item_id = 'entity:node/' . $node->id() . ':sv';
    $this->triggerPostRequestIndexing();
    $node->delete();

    $storage = $this->getEntityTypeManager()->getStorage('node');
    assert($storage instanceof TrashStorageInterface);
    $storage->restoreFromTrash([$this->forceLoadEntity($storage, $node->id())]);
    $this->assertTracked($en_item_id, TRUE);
    $this->assertTracked($sv_item_id, FALSE);
  }

  /**
   * Runs the indexing operations registered during the "request".
   */
  protected function triggerPostRequestIndexing(): void {
    $this->container->get('search_api.post_request_indexing')->destruct();
  }

  /**
   * Asserts whether an item is present on the test search server.
   */
  protected function assertIndexed(string $item_id, bool $expected): void {
    $indexed = \Drupal::state()->get('search_api_test.backend.indexed.' . $this->index->id(), []);
    $this->assertSame($expected, isset($indexed[$item_id]), "Item $item_id indexed.");
  }

  /**
   * Asserts whether an item is tracked by the index.
   */
  protected function assertTracked(string $item_id, bool $expected): void {
    $tracked = \Drupal::database()->select('search_api_item', 'sai')
      ->fields('sai', ['item_id'])
      ->condition('index_id', $this->index->id())
      ->condition('item_id', $item_id)
      ->execute()
      ->fetchField();
    $this->assertSame($expected, $tracked !== FALSE, "Item $item_id tracked.");
  }

}
