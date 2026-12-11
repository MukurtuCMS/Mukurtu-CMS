<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_workflows\Kernel;

use Drupal\Core\Config\FileStorage;
use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\mukurtu_workflows\ActiveWorkflowSwitcher;
use Drupal\mukurtu_workflows\Form\WorkflowSettingsForm;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\og\Entity\OgRole;
use Drupal\og\Og;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\workflows\Entity\Workflow;
use Drupal\workflows\WorkflowInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests making a custom workflow active (#2893).
 *
 * The active workflow controls protocol-controlled content types, needs an
 * archived state, and moves items in states it doesn't have to Draft.
 */
#[Group('mukurtu_workflows')]
class ActiveWorkflowSwitchTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_moderation',
    'field',
    'file',
    'geofield',
    'image',
    'language',
    'leaflet',
    'media',
    'mukurtu_core',
    'mukurtu_protocol',
    'mukurtu_workflows',
    'mukurtu_workflows_test',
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

    $this->installSchema('node', ['node_access']);
    $this->installSchema('system', ['sequences']);
    $this->installEntitySchema('node');
    $this->installEntitySchema('user');
    $this->installEntitySchema('content_moderation_state');
    $this->installConfig(['language']);

    $module_path = \Drupal::service('extension.list.module')->getPath('mukurtu_workflows');
    $storage = new FileStorage($module_path . '/config/install');
    foreach ([
      'workflows.workflow.mukurtu_default_content_workflow',
      'workflows.workflow.mukurtu_editorial_workflow',
      'mukurtu_workflows.settings',
    ] as $name) {
      \Drupal::configFactory()->getEditable($name)->setData($storage->read($name))->save();
    }

    // Article is structural; "thing" picks up mukurtu_protocol's
    // protocol-controlled bundle class.
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    NodeType::create(['type' => 'thing', 'name' => 'Thing'])->save();

    // Items are saved as uid 1, like a site administrator would.
    Role::create(['id' => 'authenticated', 'label' => 'Authenticated'])->save();
    $admin = User::create(['name' => 'admin']);
    $admin->save();
    $this->container->get('current_user')->setAccount($admin);

    ActiveWorkflowSwitcher::activate('mukurtu_editorial_workflow');
  }

  /**
   * Creates a copy of the editorial workflow.
   *
   * @param string $id
   *   The new workflow ID.
   * @param bool $archived
   *   Whether the copy keeps the archived state.
   * @param bool $default_revision_review
   *   Whether Awaiting Review creates a default revision, as it does in the
   *   shipped workflow. FALSE keeps the published version live while an item
   *   is under review.
   */
  protected function createCustomWorkflow(string $id, bool $archived = TRUE, bool $default_revision_review = TRUE): WorkflowInterface {
    $workflow = Workflow::load('mukurtu_editorial_workflow')->createDuplicate();
    $workflow->set('id', $id);
    $workflow->set('label', 'Custom ' . $id);
    $type_settings = $workflow->get('type_settings');
    $type_settings['entity_types'] = [];
    $type_settings['states']['needs_review']['default_revision'] = $default_revision_review;
    if (!$archived) {
      unset($type_settings['states']['archived']);
      foreach ($type_settings['transitions'] as $transition_id => $transition) {
        if ($transition['to'] === 'archived') {
          unset($type_settings['transitions'][$transition_id]);
          continue;
        }
        $type_settings['transitions'][$transition_id]['from'] = array_values(array_diff($transition['from'], ['archived']));
      }
    }
    $workflow->set('type_settings', $type_settings);
    $workflow->save();
    return $workflow;
  }

  /**
   * Creates a "thing" item, moving it through the given states in order.
   */
  protected function createThing(string ...$states): NodeInterface {
    $node = Node::create(['type' => 'thing', 'title' => $this->randomMachineName()]);
    foreach ($states as $state) {
      $node->set('moderation_state', $state);
      $node->setNewRevision(TRUE);
      $node->save();
    }
    return $node;
  }

  /**
   * Returns the content types assigned to a workflow.
   */
  protected function bundles(string $workflow_id): array {
    return Workflow::load($workflow_id)->get('type_settings')['entity_types']['node'] ?? [];
  }

  /**
   * Returns an item's latest revision.
   */
  protected function latestRevision(NodeInterface $node): NodeInterface {
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $storage->resetCache();
    return $storage->loadRevision($storage->getLatestRevisionId($node->id()));
  }

  /**
   * Submits the settings form's first step and returns the form state.
   */
  protected function submitSettings(string $workflow_id): FormState {
    $form_state = (new FormState())->setValues(['active_workflow' => $workflow_id, 'op' => 'Save configuration']);
    \Drupal::formBuilder()->submitForm(WorkflowSettingsForm::class, $form_state);
    return $form_state;
  }

  /**
   * Confirms a pending switch and runs its batch.
   */
  protected function confirmSwitch(FormState $form_state): void {
    $form = [];
    WorkflowSettingsForm::create($this->container)->submitConfirmation($form, $form_state);
    $batch = &batch_get();
    $batch['progressive'] = FALSE;
    batch_process();
  }

  /**
   * A custom workflow controls protocol-controlled content when active.
   */
  public function testCustomWorkflowGetsProtocolControlledTypes(): void {
    $this->createCustomWorkflow('custom');

    $this->submitSettings('custom');

    $this->assertSame('custom', \Drupal::config('mukurtu_workflows.settings')->get('active_workflow'));
    $this->assertSame(['thing'], $this->bundles('custom'));
    $this->assertSame(['article'], $this->bundles('mukurtu_default_content_workflow'));
    $this->assertSame([], $this->bundles('mukurtu_editorial_workflow'));

    $this->submitSettings('mukurtu_default_content_workflow');

    $this->assertEqualsCanonicalizing(['article', 'thing'], $this->bundles('mukurtu_default_content_workflow'));
    $this->assertSame([], $this->bundles('custom'));
  }

  /**
   * Switching gives the new workflow's unused transitions the old grants.
   *
   * A workflow made with "Create new workflow" has no transition grants, so
   * without this only Administrators could save content once it's active.
   */
  public function testSwitchCopiesGrantsToUngrantedTransitions(): void {
    // What "Create new workflow" makes (draft, published, create_new_draft,
    // publish), plus the Archived state an active workflow needs.
    $workflow = Workflow::create(['id' => 'custom', 'label' => 'Custom', 'type' => 'content_moderation']);
    $type_settings = $workflow->getTypePlugin()->getConfiguration();
    $type_settings['states']['archived'] = [
      'label' => 'Archived',
      'weight' => 5,
      'published' => FALSE,
      'default_revision' => TRUE,
    ];
    $type_settings['transitions']['archive'] = [
      'label' => 'Archive',
      'from' => ['published'],
      'to' => 'archived',
      'weight' => 5,
    ];
    $workflow->set('type_settings', $type_settings);
    $workflow->save();

    Og::addGroup('protocol', 'protocol');
    $steward = OgRole::create([
      'name' => 'protocol_steward',
      'label' => 'Protocol Steward',
      'permissions' => ['use mukurtu_editorial_workflow transition publish'],
    ]);
    $steward->setGroupType('protocol');
    $steward->setGroupBundle('protocol');
    $steward->save();
    $authenticated = Role::load('authenticated');
    $authenticated->grantPermission('use mukurtu_editorial_workflow transition save_draft');
    $authenticated->grantPermission('use mukurtu_editorial_workflow transition restore');
    $authenticated->grantPermission('use mukurtu_editorial_workflow transition archive');
    $authenticated->save();
    // In the new workflow, someone can already archive.
    Role::create(['id' => 'editor', 'label' => 'Editor'])
      ->grantPermission('use custom transition archive')
      ->save();

    $this->submitSettings('custom');

    $role = fn (string $id, string $type = 'user_role') => \Drupal::entityTypeManager()->getStorage($type)->loadUnchanged($id);
    // Matched by states: both go to Draft and can start from Draft.
    $this->assertTrue($role('authenticated')->hasPermission('use custom transition create_new_draft'));
    // Matched by machine name, for a protocol role.
    $this->assertTrue($role('protocol-protocol-protocol_steward', 'og_role')->hasPermission('use custom transition publish'));
    $this->assertFalse($role('authenticated')->hasPermission('use custom transition publish'));
    // Archive already had a grant, so it isn't copied.
    $this->assertFalse($role('authenticated')->hasPermission('use custom transition archive'));
    $this->assertSame(['use custom transition archive'], $role('editor')->getPermissions());
    // The outgoing workflow keeps its grants.
    $this->assertTrue($role('authenticated')->hasPermission('use mukurtu_editorial_workflow transition save_draft'));
  }

  /**
   * A workflow without an archived state can't be made active.
   */
  public function testWorkflowWithoutArchivedCannotBeActive(): void {
    $this->createCustomWorkflow('no_archive', FALSE);

    $form_state = $this->submitSettings('no_archive');

    $errors = array_map('strval', $form_state->getErrors());
    $this->assertContains('Custom no_archive needs an Archived state (machine name: archived) before it can be the active workflow.', $errors);
    $this->assertSame('mukurtu_editorial_workflow', \Drupal::config('mukurtu_workflows.settings')->get('active_workflow'));
    $this->assertSame([], $this->bundles('no_archive'));
  }

  /**
   * Switching asks first, then moves stranded items to Draft quietly.
   */
  public function testSwitchMovesStrandedItemsToDraft(): void {
    $review = $this->createThing('draft', 'needs_review');
    $edits = $this->createThing('draft', 'needs_review', 'revision_requested');
    $published = $this->createThing('published');
    $draft = $this->createThing('draft');
    \Drupal::state()->delete('mukurtu_workflows_test.suppressed');

    $default = Workflow::load('mukurtu_default_content_workflow');
    $this->assertSame(['needs_review' => 1, 'revision_requested' => 1], ActiveWorkflowSwitcher::strandedCounts($default));

    // The first submit asks for confirmation and changes nothing.
    $form_state = $this->submitSettings('mukurtu_default_content_workflow');
    $this->assertTrue($form_state->isRebuilding());
    $this->assertSame('mukurtu_default_content_workflow', $form_state->get('pending_workflow'));
    $this->assertSame('mukurtu_editorial_workflow', \Drupal::config('mukurtu_workflows.settings')->get('active_workflow'));
    $this->assertSame('needs_review', $this->latestRevision($review)->get('moderation_state')->value);

    $this->confirmSwitch($form_state);

    $this->assertSame('mukurtu_default_content_workflow', \Drupal::config('mukurtu_workflows.settings')->get('active_workflow'));
    $this->assertEqualsCanonicalizing(['article', 'thing'], $this->bundles('mukurtu_default_content_workflow'));
    foreach ([$review, $edits] as $node) {
      $latest = $this->latestRevision($node);
      $this->assertSame('draft', $latest->get('moderation_state')->value);
      $this->assertFalse($latest->isPublished());
      $this->assertSame('Moved to Draft when the site switched to the Mukurtu Default Content Workflow publishing workflow.', $latest->getRevisionLogMessage());
    }
    $this->assertSame('published', $this->latestRevision($published)->get('moderation_state')->value);
    $this->assertSame('draft', $this->latestRevision($draft)->get('moderation_state')->value);
    $this->assertSame([], ActiveWorkflowSwitcher::strandedCounts($default));

    // Only the moved items saved, and notices were off for each save.
    $this->assertSame([$review->id() => TRUE, $edits->id() => TRUE], \Drupal::state()->get('mukurtu_workflows_test.suppressed'));
    $this->assertFalse(drupal_static('mukurtu_notifications_suppress_moderation_notices', FALSE));

    $messages = array_map('strval', \Drupal::messenger()->messagesByType('status'));
    $this->assertContains('Moved 2 items to Draft.', $messages);
    $this->assertContains('Publishing workflow settings saved.', $messages);
  }

  /**
   * An item's published version stays live when its pending revision moves.
   */
  public function testPublishedVersionStaysPublished(): void {
    $this->createCustomWorkflow('custom', TRUE, FALSE);
    ActiveWorkflowSwitcher::activate('custom');
    $node = $this->createThing('published', 'needs_review');

    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $storage->resetCache();
    $this->assertTrue($storage->load($node->id())->isPublished());

    ActiveWorkflowSwitcher::moveToDraft([(int) $node->id()], Workflow::load('mukurtu_default_content_workflow'));
    ActiveWorkflowSwitcher::activate('mukurtu_default_content_workflow');

    $storage->resetCache();
    $default_revision = $storage->load($node->id());
    $this->assertTrue($default_revision->isPublished());
    $this->assertSame('published', $default_revision->get('moderation_state')->value);
    $latest = $this->latestRevision($node);
    $this->assertSame('draft', $latest->get('moderation_state')->value);
    $this->assertFalse($latest->isDefaultRevision());
  }

  /**
   * Each translation in a stranded state moves to Draft.
   */
  public function testTranslationsMoveToDraft(): void {
    ConfigurableLanguage::createFromLangcode('es')->save();
    $node = $this->createThing('published');
    $translation = $node->addTranslation('es', ['title' => 'Cosa']);
    $translation->set('moderation_state', 'needs_review');
    $translation->setNewRevision(TRUE);
    $translation->save();

    $default = Workflow::load('mukurtu_default_content_workflow');
    $this->assertSame(['needs_review' => 1], ActiveWorkflowSwitcher::strandedCounts($default));

    $this->assertSame(1, ActiveWorkflowSwitcher::moveToDraft([(int) $node->id()], $default));

    $latest = $this->latestRevision($node);
    $this->assertSame('published', $latest->get('moderation_state')->value);
    $this->assertSame('draft', $latest->getTranslation('es')->get('moderation_state')->value);
    $this->assertSame([], ActiveWorkflowSwitcher::strandedCounts($default));
  }

  /**
   * Nobody can delete the active workflow or its archived state.
   */
  public function testActiveWorkflowDeletionLocked(): void {
    $this->createCustomWorkflow('custom');
    $role = Role::create(['id' => 'administrator', 'label' => 'Administrator', 'is_admin' => TRUE]);
    $role->save();
    $administrator = User::create(['name' => 'administrator', 'roles' => ['administrator']]);
    $administrator->save();

    $this->assertTrue(Workflow::load('custom')->access('delete-state:archived', $administrator));
    $this->assertTrue(Workflow::load('custom')->access('delete', $administrator));

    ActiveWorkflowSwitcher::activate('custom');
    \Drupal::entityTypeManager()->getAccessControlHandler('workflow')->resetCache();

    $custom = Workflow::load('custom');
    $this->assertFalse($custom->access('delete-state:archived', $administrator));
    $this->assertTrue($custom->access('delete-state:needs_review', $administrator));
    $this->assertFalse($custom->access('delete', $administrator));
  }

  /**
   * The update hook points a stale custom setting at the shipped workflow.
   *
   * Before #2893, selecting a custom workflow saved the setting but left
   * content on the shipped workflow that already controlled it.
   */
  public function testUpdateHookResetsStaleCustomSetting(): void {
    \Drupal::moduleHandler()->loadInclude('mukurtu_workflows', 'install');
    $settings = fn () => \Drupal::config('mukurtu_workflows.settings')->get('active_workflow');
    $this->createCustomWorkflow('custom');

    $this->assertSame('No change needed.', mukurtu_workflows_update_40010());
    $this->assertSame('mukurtu_editorial_workflow', $settings());

    // Editorial controls the content.
    \Drupal::configFactory()->getEditable('mukurtu_workflows.settings')->set('active_workflow', 'custom')->save();
    $this->assertSame("The active publishing workflow was Custom custom, which didn't control any content. It's now Mukurtu Editorial Workflow. To use Custom custom, select it on the Publishing workflow page.", mukurtu_workflows_update_40010());
    $this->assertSame('mukurtu_editorial_workflow', $settings());

    // Default controls the content.
    ActiveWorkflowSwitcher::activate('mukurtu_default_content_workflow');
    \Drupal::configFactory()->getEditable('mukurtu_workflows.settings')->set('active_workflow', 'custom')->save();
    mukurtu_workflows_update_40010();
    $this->assertSame('mukurtu_default_content_workflow', $settings());
    $this->assertSame([], $this->bundles('custom'));
  }

}
