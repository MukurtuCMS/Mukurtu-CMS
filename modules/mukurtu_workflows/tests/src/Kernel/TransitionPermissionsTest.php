<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_workflows\Kernel;

use Drupal\Core\Config\FileStorage;
use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mukurtu_workflows\Form\WorkflowDuplicateForm;
use Drupal\mukurtu_workflows\TransitionPermissions;
use Drupal\node\Entity\NodeType;
use Drupal\og\Entity\OgRole;
use Drupal\og\Og;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\workflows\Entity\Workflow;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests transition permissions for custom workflows (#2893).
 *
 * "Duplicate" copies the source workflow's transition grants, and a
 * workflow's edit form has a grid for setting them, for site and protocol
 * roles.
 */
#[Group('mukurtu_workflows')]
class TransitionPermissionsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_moderation',
    'field',
    'file',
    'geofield',
    'image',
    'leaflet',
    'media',
    'mukurtu_core',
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
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installSchema('system', ['sequences']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('protocol');
    $this->installEntitySchema('community');
    $this->installEntitySchema('og_membership');
    $this->installConfig(['og']);

    $module_path = \Drupal::service('extension.list.module')->getPath('mukurtu_workflows');
    $storage = new FileStorage($module_path . '/config/install');
    $editorial = $storage->read('workflows.workflow.mukurtu_editorial_workflow');
    $editorial['type_settings']['entity_types'] = [];
    \Drupal::configFactory()->getEditable('workflows.workflow.mukurtu_editorial_workflow')->setData($editorial)->save();
    NodeType::create(['type' => 'thing', 'name' => 'Thing'])->save();

    Og::addGroup('protocol', 'protocol');

    // User 1 bypasses every access check, so burn it.
    User::create(['name' => 'uid_one'])->save();

    Role::create(['id' => 'anonymous', 'label' => 'Visitor'])->save();
    $authenticated = Role::create(['id' => 'authenticated', 'label' => 'Authenticated user', 'weight' => 1]);
    $authenticated->grantPermission('use mukurtu_editorial_workflow transition submit_for_review');
    $authenticated->save();
    $manager = Role::create(['id' => 'mukurtu_manager', 'label' => 'Mukurtu Manager', 'weight' => 2]);
    $manager->grantPermission('use mukurtu_editorial_workflow transition archive');
    $manager->grantPermission('administer permissions');
    $manager->grantPermission('administer workflows');
    $manager->save();
    Role::create(['id' => 'administrator', 'label' => 'Administrator', 'is_admin' => TRUE])->save();

    $steward = OgRole::create([
      'name' => 'protocol_steward',
      'label' => 'Protocol Steward',
      'permissions' => ['use mukurtu_editorial_workflow transition publish'],
    ]);
    $steward->setGroupType('protocol');
    $steward->setGroupBundle('protocol');
    $steward->save();
  }

  /**
   * Loads a site or protocol role fresh from storage.
   */
  protected function role(string $id): Role {
    $entity_type = str_starts_with($id, 'protocol-') ? 'og_role' : 'user_role';
    $storage = \Drupal::entityTypeManager()->getStorage($entity_type);
    $storage->resetCache([$id]);
    return $storage->load($id);
  }

  /**
   * The grid lists the right site and protocol roles.
   */
  public function testGridRoles(): void {
    $this->assertSame(['authenticated', 'mukurtu_manager'], array_keys(TransitionPermissions::siteRoles()));
    $this->assertSame(['protocol-protocol-protocol_steward'], array_keys(TransitionPermissions::protocolRoles()));
  }

  /**
   * Duplicate copies transition grants to the new workflow.
   */
  public function testDuplicateCopiesGrants(): void {
    $form_state = (new FormState())
      ->addBuildInfo('args', [Workflow::load('mukurtu_editorial_workflow')])
      ->setValues(['label' => 'Community review', 'id' => 'community_review', 'op' => 'Duplicate']);
    \Drupal::formBuilder()->submitForm(WorkflowDuplicateForm::class, $form_state);
    $this->assertEmpty($form_state->getErrors());
    $this->assertNotNull(Workflow::load('community_review'));

    $this->assertTrue($this->role('authenticated')->hasPermission('use community_review transition submit_for_review'));
    $this->assertFalse($this->role('authenticated')->hasPermission('use community_review transition publish'));
    $this->assertTrue($this->role('mukurtu_manager')->hasPermission('use community_review transition archive'));
    $this->assertTrue($this->role('protocol-protocol-protocol_steward')->hasPermission('use community_review transition publish'));
    // The source keeps its grants.
    $this->assertTrue($this->role('authenticated')->hasPermission('use mukurtu_editorial_workflow transition submit_for_review'));
  }

  /**
   * The edit form shows the grid only to users who can change permissions.
   */
  public function testGridOnEditForm(): void {
    $workflow = Workflow::load('mukurtu_editorial_workflow');
    $manager = User::create(['name' => 'manager', 'roles' => ['mukurtu_manager']]);
    $manager->save();
    $editor = Role::create(['id' => 'editor', 'label' => 'Editor']);
    $editor->grantPermission('administer workflows');
    $editor->save();
    $workflow_editor = User::create(['name' => 'editor', 'roles' => ['editor']]);
    $workflow_editor->save();

    $this->container->get('current_user')->setAccount($manager);
    $form = \Drupal::service('entity.form_builder')->getForm($workflow, 'edit');
    $grid = $form['transition_permissions'];
    $this->assertSame('Transition permissions', (string) $grid['#title']);
    $this->assertSame('Site roles', (string) $grid['site']['#caption']);
    $this->assertSame('Protocol roles', (string) $grid['protocol']['#caption']);
    $this->assertSame('Protocol Steward: Publish', (string) $grid['protocol']['publish']['protocol-protocol-protocol_steward']['#title']);
    $this->assertTrue($grid['protocol']['publish']['protocol-protocol-protocol_steward']['#default_value']);
    $this->assertFalse($grid['site']['publish']['authenticated']['#default_value']);
    $html = (string) \Drupal::service('renderer')->renderInIsolation($grid['protocol']);
    $this->assertStringContainsString('<caption>Protocol roles</caption>', $html);
    $this->assertMatchesRegularExpression('#<th[^>]*scope="row"[^>]*>\s*Publish\s*</th>#', $html);
    $this->assertArrayNotHasKey('anonymous', $grid['site']['publish']);
    $this->assertArrayNotHasKey('administrator', $grid['site']['publish']);

    $this->container->get('current_user')->setAccount($workflow_editor);
    $form = \Drupal::service('entity.form_builder')->getForm($workflow, 'edit');
    $this->assertArrayNotHasKey('transition_permissions', $form);
  }

  /**
   * Submitting the grid grants and revokes transition permissions.
   */
  public function testGridSaves(): void {
    $workflow = Workflow::load('mukurtu_editorial_workflow');
    $form_object = \Drupal::entityTypeManager()->getFormObject('workflow', 'edit')->setEntity($workflow);
    $form_state = (new FormState())->setFormObject($form_object);
    $form_state->setValue('transition_permissions', [
      'site' => [
        'publish' => ['authenticated' => 1, 'mukurtu_manager' => 0],
        'submit_for_review' => ['authenticated' => 0, 'mukurtu_manager' => 0],
        'not_a_transition' => ['authenticated' => 1],
      ],
      'protocol' => [
        'publish' => ['protocol-protocol-protocol_steward' => 0],
        'archive' => ['protocol-protocol-protocol_steward' => 1],
      ],
    ]);
    $form = [];
    mukurtu_workflows_transition_permissions_submit($form, $form_state);

    $authenticated = $this->role('authenticated');
    $this->assertTrue($authenticated->hasPermission('use mukurtu_editorial_workflow transition publish'));
    $this->assertFalse($authenticated->hasPermission('use mukurtu_editorial_workflow transition submit_for_review'));
    $this->assertFalse($authenticated->hasPermission('use mukurtu_editorial_workflow transition not_a_transition'));
    // Transitions left out of the submission keep their grants.
    $this->assertTrue($this->role('mukurtu_manager')->hasPermission('use mukurtu_editorial_workflow transition archive'));
    $steward = $this->role('protocol-protocol-protocol_steward');
    $this->assertFalse($steward->hasPermission('use mukurtu_editorial_workflow transition publish'));
    $this->assertTrue($steward->hasPermission('use mukurtu_editorial_workflow transition archive'));
  }

}
