<?php

declare(strict_types=1);

namespace Drupal\Tests\trash\Kernel;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultReasonInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Form\FormState;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\trash\Controller\TrashController;
use Drupal\trash\Hook\TrashEntityAccess;
use Drupal\trash\Hook\TrashEntityHooks;
use Drupal\trash\Hook\TrashHooks;
use Drupal\trash\TrashPermissions;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the 'restore own' permissions.
 */
#[CoversClass(TrashEntityAccess::class)]
#[CoversClass(TrashEntityHooks::class)]
#[CoversClass(TrashController::class)]
#[CoversClass(TrashHooks::class)]
#[CoversClass(TrashPermissions::class)]
#[Group('trash')]
#[RunTestsInSeparateProcesses]
class RestoreOwnAccessTest extends TrashKernelTestBase {

  /**
   * Tests restoring own nodes: access, operations, listing and delete form.
   */
  public function testRestoreOwn(): void {
    // Only entity types with an owner get the permission.
    $permissions = $this->container->get('user.permissions')->getPermissions();
    $this->assertArrayHasKey('restore own node entities', $permissions);
    $this->assertArrayNotHasKey('restore own trash_test_entity entities', $permissions);

    $owner = $this->createUser(['access content', 'restore own node entities']);
    $other = $this->createUser(['access content', 'restore own node entities']);
    $restorer = $this->createUser(['access content', 'restore node entities']);
    $both = $this->createUser(['access content', 'restore node entities', 'restore own node entities']);
    $node = $this->createNode(['type' => 'article', 'uid' => $owner->id()]);

    // The single delete form tells the owner that the node can be restored.
    $this->getTrashManager()->setTrashContext('active');
    foreach ([[$owner, TRUE], [$other, FALSE]] as [$account, $can_restore]) {
      $this->setCurrentUser($account);
      $form_object = $this->getEntityTypeManager()->getFormObject('node', 'delete')->setEntity($node);
      $form_state = new FormState();
      $form = $this->container->get('form_builder')->buildForm($form_object, $form_state);
      $description = (string) $form['description']['#markup'];
      $this->assertStringContainsString('Deleting this content item will move it to the', $description);
      $this->assertSame($can_restore, str_contains($description, 'You can restore it from the trash'));
      $this->assertContains('user', $form['#cache']['contexts']);
    }

    $node->delete();
    $trashed = $this->forceLoadEntity($this->getEntityTypeManager()->getStorage('node'), (string) $node->id());

    $this->assertTrue($trashed->access('restore', $owner));
    $this->assertFalse($trashed->access('purge', $owner));
    $result = $trashed->access('restore', $owner, TRUE);
    assert($result instanceof AccessResult);
    $this->assertContains('user', $result->getCacheContexts());

    $result = $trashed->access('restore', $other, TRUE);
    assert($result instanceof AccessResultReasonInterface);
    $this->assertFalse($result->isAllowed());
    $this->assertSame("Only the owner can restore this entity without the 'restore node entities' permission.", $result->getReason());

    // The unrestricted permission is checked before the owner, so its result
    // varies only by permissions, also for accounts that have both.
    foreach ([$restorer, $both] as $account) {
      $result = $trashed->access('restore', $account, TRUE);
      assert($result instanceof AccessResult);
      $this->assertTrue($result->isAllowed());
      $this->assertNotContains('user', $result->getCacheContexts());
    }

    // Two users with the same permissions get different operations, so the
    // operations vary per user.
    $module_handler = $this->container->get('module_handler');
    foreach ([[$owner, TRUE], [$other, FALSE]] as [$account, $can_restore]) {
      $this->setCurrentUser($account);
      $cacheability = new CacheableMetadata();
      $operations = ['edit' => []];
      $module_handler->alter('entity_operation', $operations, $trashed, $cacheability);
      $this->assertSame($can_restore, isset($operations['restore']));
      $this->assertArrayNotHasKey('purge', $operations);
      $this->assertArrayNotHasKey('edit', $operations);
      $this->assertContains('user', $cacheability->getCacheContexts());
    }

    // Without Views, the trash listing builds its own table, which has to keep
    // the cacheability of the operations. The listing needs the date formats,
    // and deleted entities are only found outside the active trash context.
    $this->installConfig(['system']);
    $this->getTrashManager()->setTrashContext('inactive');
    foreach ([[$owner, TRUE], [$other, FALSE]] as [$account, $can_restore]) {
      $this->setCurrentUser($account);
      $build = $this->container->get('class_resolver')
        ->getInstanceFromDefinition(TrashController::class)
        ->listing();
      $this->assertIsArray($build);
      $this->assertCount(1, $build['table']['#rows']);
      $row = reset($build['table']['#rows']);
      $operations = ($row['data'] ?? $row)['operations']['data'];
      $this->assertSame($can_restore, isset($operations['#links']['restore']));
      $this->assertContains('user', $operations['#cache']['contexts']);
    }

    // An anonymous user with the permission is denied, and the result varies
    // per user, so it is not reused for an authenticated user.
    $anonymous_role = Role::load(RoleInterface::ANONYMOUS_ID) ?? Role::create([
      'id' => RoleInterface::ANONYMOUS_ID,
      'label' => 'Anonymous',
    ]);
    $anonymous_role->grantPermission('access content')->grantPermission('restore own node entities')->save();
    $result = $trashed->access('restore', new AnonymousUserSession(), TRUE);
    assert($result instanceof AccessResult);
    $this->assertFalse($result->isAllowed());
    $this->assertContains('user', $result->getCacheContexts());
  }

}
