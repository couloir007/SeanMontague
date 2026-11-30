<?php

declare(strict_types=1);

namespace Drupal\Tests\trash\Kernel;

use Drupal\Core\Utility\CallableResolver;
use Drupal\node\NodeAccessRebuild;
use Drupal\node\NodeInterface;
use Drupal\trash\TrashNodeAccessRebuild;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that rebuilding node access keeps the grants of trashed nodes.
 */
#[CoversClass(TrashNodeAccessRebuild::class)]
#[Group('trash')]
#[RunTestsInSeparateProcesses]
class TrashNodeAccessRebuildTest extends TrashKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'node_access_test',
  ];

  /**
   * The live node.
   */
  protected NodeInterface $liveNode;

  /**
   * The trashed node.
   */
  protected NodeInterface $trashedNode;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    if (!class_exists(NodeAccessRebuild::class)) {
      $this->markTestSkipped('The node access rebuild service requires Drupal 11.4 or later.');
    }
    parent::setUp();

    $this->liveNode = $this->createNode(['type' => 'article']);
    $this->trashedNode = $this->createNode(['type' => 'article']);
    $this->trashedNode->delete();
  }

  /**
   * Tests a rebuild that runs in a single request.
   */
  public function testRebuild(): void {
    $this->assertGrantCount(3, $this->trashedNode, 'Trashing a node keeps its grants.');

    $this->container->get(NodeAccessRebuild::class)->rebuild();

    $this->assertGrantCount(3, $this->liveNode);
    $this->assertGrantCount(3, $this->trashedNode, 'A rebuild keeps the grants of trashed nodes.');
    $this->assertSame('active', $this->getTrashManager()->getTrashContext());
  }

  /**
   * Tests a rebuild that runs as a batch.
   */
  public function testBatchRebuild(): void {
    $rebuild = $this->container->get(NodeAccessRebuild::class);
    $this->assertInstanceOf(TrashNodeAccessRebuild::class, $rebuild);

    // The batch refers to its operation by static::class, which has to resolve
    // to the service so its dependencies are set.
    $callable = $this->container->get(CallableResolver::class)
      ->getCallableFromDefinition(TrashNodeAccessRebuild::class . ':batchOperation');
    $this->assertSame([$rebuild, 'batchOperation'], $callable);

    // Run the operation the way the batch API does, after the grants have been
    // deleted by the rebuild.
    $this->container->get('node.grant_storage')->delete();
    $context = ['sandbox' => [], 'finished' => 1];
    do {
      $context['finished'] = 1;
      $rebuild->batchOperation($context);
    } while ($context['finished'] < 1);

    $this->assertSame(2, $context['sandbox']['max'], 'The batch counts trashed nodes.');
    $this->assertGrantCount(3, $this->liveNode);
    $this->assertGrantCount(3, $this->trashedNode, 'A batch rebuild keeps the grants of trashed nodes.');
    $this->assertSame('active', $this->getTrashManager()->getTrashContext());
  }

  /**
   * Asserts the number of node_access records of a node.
   */
  protected function assertGrantCount(int $expected, NodeInterface $node, string $message = ''): void {
    $count = (int) $this->container->get('database')
      ->select('node_access')
      ->condition('nid', $node->id())
      ->countQuery()
      ->execute()
      ->fetchField();
    $this->assertSame($expected, $count, $message);
  }

}
