<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_workflows\Kernel;

use Drupal\Core\Config\FileStorage;
use Drupal\Core\Url;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\workflows\Entity\Workflow;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests who can manage publishing workflows (#2891).
 *
 * Mukurtu managers can open the Publishing workflow page, duplicate
 * workflows, and manage custom workflows. Only Administrators can change the
 * two workflows Mukurtu ships.
 */
#[Group('mukurtu_workflows')]
class WorkflowSettingsAccessTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_moderation',
    'field',
    'file',
    'image',
    'media',
    'mukurtu_protocol',
    'mukurtu_workflows',
    'node',
    'og',
    'options',
    'system',
    'taxonomy',
    'text',
    'user',
    'views',
    'workflows',
  ];

  /**
   * A user with the permissions the Mukurtu manager role ships with.
   */
  protected User $manager;

  /**
   * A user with the Administrator role.
   */
  protected User $administrator;

  /**
   * A logged-in user with no workflow permissions.
   */
  protected User $member;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installSchema('system', ['sequences']);
    $this->installEntitySchema('user');

    $module_path = \Drupal::service('extension.list.module')->getPath('mukurtu_workflows');
    $storage = new FileStorage($module_path . '/config/install');
    foreach ([
      'workflows.workflow.mukurtu_default_content_workflow',
      'workflows.workflow.mukurtu_editorial_workflow',
      'mukurtu_workflows.settings',
    ] as $name) {
      \Drupal::configFactory()->getEditable($name)->setData($storage->read($name))->save();
    }

    Workflow::create([
      'id' => 'custom_review',
      'label' => 'Custom review',
      'type' => 'content_moderation',
    ])->save();

    // The first user is uid 1, which bypasses every access check.
    User::create(['name' => 'uid_one'])->save();

    Role::create(['id' => 'authenticated', 'label' => 'Authenticated'])->save();
    // Real manager roles also get "administer site configuration" from
    // mukurtu_install(), so the shipped-workflow lock can't rely on it.
    $manager_role = Role::create(['id' => 'mukurtu_manager', 'label' => 'Mukurtu Manager']);
    $manager_role->grantPermission('administer site configuration');
    $manager_role->grantPermission('administer workflows');
    $manager_role->save();
    Role::create(['id' => 'administrator', 'label' => 'Administrator', 'is_admin' => TRUE])->save();

    $this->manager = User::create(['name' => 'manager', 'status' => 1, 'roles' => ['mukurtu_manager']]);
    $this->manager->save();
    $this->administrator = User::create(['name' => 'administrator', 'status' => 1, 'roles' => ['administrator']]);
    $this->administrator->save();
    $this->member = User::create(['name' => 'member', 'status' => 1]);
    $this->member->save();
  }

  /**
   * The shipped manager role grants "administer workflows".
   */
  public function testShippedManagerRoleHasWorkflowPermissions(): void {
    // The profile isn't installed in kernel tests; its root is two levels up
    // from the module.
    $module_path = \Drupal::service('extension.list.module')->getPath('mukurtu_workflows');
    $role = (new FileStorage(dirname($module_path, 2) . '/config/install'))->read('user.role.mukurtu_manager');
    $this->assertContains('administer workflows', $role['permissions']);
    $this->assertContains('workflows', $role['dependencies']['module']);
  }

  /**
   * Managers can open the settings page and duplicate any workflow.
   */
  public function testSettingsAndDuplicateRoutes(): void {
    $settings = Url::fromRoute('mukurtu_workflows.settings');
    $duplicate = Url::fromRoute('mukurtu_workflows.duplicate', ['workflow' => 'mukurtu_editorial_workflow']);

    $this->assertTrue($settings->access($this->manager));
    $this->assertTrue($duplicate->access($this->manager));
    $this->assertTrue($settings->access($this->administrator));
    $this->assertFalse($settings->access($this->member));
    $this->assertFalse($duplicate->access($this->member));
  }

  /**
   * Only Administrators can change the shipped workflows.
   */
  public function testShippedWorkflowsLockedForManagers(): void {
    $operations = [
      'update',
      'delete',
      'add-state',
      'update-state:draft',
      'add-transition',
      'update-transition:publish',
    ];
    foreach (['mukurtu_default_content_workflow', 'mukurtu_editorial_workflow'] as $id) {
      $workflow = Workflow::load($id);
      foreach ($operations as $operation) {
        $this->assertFalse($workflow->access($operation, $this->manager), "Manager can't $operation $id.");
        // Nobody can delete the active workflow, which here is the default.
        $expected = !($operation === 'delete' && $id === 'mukurtu_default_content_workflow');
        $this->assertSame($expected, $workflow->access($operation, $this->administrator), "Administrator access to $operation $id.");
      }
    }

    $this->assertFalse(Url::fromRoute('entity.workflow.edit_form', ['workflow' => 'mukurtu_editorial_workflow'])->access($this->manager));
    $this->assertTrue(Url::fromRoute('entity.workflow.edit_form', ['workflow' => 'mukurtu_editorial_workflow'])->access($this->administrator));
  }

  /**
   * Managers can create, edit, and delete custom workflows.
   */
  public function testCustomWorkflowsOpenToManagers(): void {
    $workflow = Workflow::load('custom_review');
    foreach (['update', 'delete', 'add-state', 'add-transition'] as $operation) {
      $this->assertTrue($workflow->access($operation, $this->manager), "Manager can $operation a custom workflow.");
      $this->assertFalse($workflow->access($operation, $this->member), "Member can't $operation a custom workflow.");
    }
    $this->assertTrue(Url::fromRoute('entity.workflow.add_form')->access($this->manager));
    $this->assertFalse(Url::fromRoute('entity.workflow.add_form')->access($this->member));
  }

  /**
   * Content types can't be assigned on a workflow's edit page (#2906).
   */
  public function testContentTypesNotAssignedOnEditPage(): void {
    $this->container->get('current_user')->setAccount($this->manager);
    $form = \Drupal::service('entity.form_builder')->getForm(Workflow::load('custom_review'), 'edit');
    $container = $form['type_settings']['entity_types_container'];
    $this->assertFalse($container['entity_types']['#access']);
    $html = (string) \Drupal::service('renderer')->renderInIsolation($container['publishing_workflow']);
    $this->assertStringContainsString('<a href="' . Url::fromRoute('mukurtu_workflows.settings')->toString() . '">Publishing workflow</a>', $html);

    // Not even uid 1 can open the page for assigning content types.
    $select = Url::fromRoute('content_moderation.workflow_type_edit_form', [
      'workflow' => 'custom_review',
      'entity_type_id' => 'node',
    ]);
    $this->assertFalse($select->access(User::load(1)));
    $this->assertFalse($select->access($this->administrator));
  }

  /**
   * The update hook grants "administer workflows" to an existing manager role.
   */
  public function testUpdateHookGrantsManagerPermissions(): void {
    $role = Role::load('mukurtu_manager');
    $role->revokePermission('administer workflows');
    $role->save();

    \Drupal::moduleHandler()->loadInclude('mukurtu_workflows', 'install');
    mukurtu_workflows_update_40009();

    $role = Role::load('mukurtu_manager');
    $this->assertTrue($role->hasPermission('administer workflows'));
  }

}
