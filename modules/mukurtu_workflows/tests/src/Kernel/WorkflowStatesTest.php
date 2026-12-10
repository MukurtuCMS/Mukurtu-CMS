<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_workflows\Kernel;

use Drupal\Core\Config\FileStorage;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mukurtu_workflows\WorkflowStates;
use Drupal\workflows\Entity\Workflow;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests how Mukurtu groups workflow states (#2893).
 */
#[Group('mukurtu_workflows')]
class WorkflowStatesTest extends KernelTestBase {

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
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $storage = new FileStorage(\Drupal::service('extension.list.module')->getPath('mukurtu_workflows') . '/config/install');
    foreach (['mukurtu_default_content_workflow', 'mukurtu_editorial_workflow'] as $id) {
      $data = $storage->read('workflows.workflow.' . $id);
      $data['type_settings']['entity_types'] = [];
      $data['dependencies'] = ['module' => ['content_moderation']];
      \Drupal::configFactory()->getEditable('workflows.workflow.' . $id)->setData($data)->save();
    }
    \Drupal::configFactory()->getEditable('mukurtu_workflows.settings')->setData($storage->read('mukurtu_workflows.settings'))->save();

    // A custom workflow with an extra review state and an extra published
    // state.
    $custom = Workflow::load('mukurtu_default_content_workflow')->createDuplicate();
    $custom->set('id', 'elder_review');
    $custom->set('label', 'Elder review');
    $type_settings = $custom->get('type_settings');
    $type_settings['states']['elder_review'] = [
      'label' => 'Elder review',
      'weight' => 3,
      'published' => FALSE,
      'default_revision' => TRUE,
    ];
    $type_settings['states']['featured'] = [
      'label' => 'Featured',
      'weight' => 4,
      'published' => TRUE,
      'default_revision' => TRUE,
    ];
    $custom->set('type_settings', $type_settings);
    $custom->save();
  }

  /**
   * Review states are unpublished states other than draft and archived.
   */
  public function testReviewStates(): void {
    $this->assertSame([], WorkflowStates::reviewStates(Workflow::load('mukurtu_default_content_workflow')));
    $this->assertSame(['needs_review', 'revision_requested'], WorkflowStates::reviewStates(Workflow::load('mukurtu_editorial_workflow')));
    $this->assertSame(['elder_review'], WorkflowStates::reviewStates(Workflow::load('elder_review')));
  }

  /**
   * The active workflow's review states follow the setting.
   */
  public function testActiveReviewStates(): void {
    $settings = \Drupal::configFactory()->getEditable('mukurtu_workflows.settings');
    $this->assertSame([], WorkflowStates::activeReviewStates());

    $settings->set('active_workflow', 'elder_review')->save();
    $this->assertSame('elder_review', WorkflowStates::activeWorkflow()->id());
    $this->assertSame(['elder_review'], WorkflowStates::activeReviewStates());

    $settings->set('active_workflow', 'missing')->save();
    $this->assertNull(WorkflowStates::activeWorkflow());
    $this->assertSame([], WorkflowStates::activeReviewStates());
  }

  /**
   * In progress means any unpublished state but archived, in any workflow.
   */
  public function testInProgressStates(): void {
    $this->assertEqualsCanonicalizing(['draft', 'needs_review', 'revision_requested', 'elder_review'], WorkflowStates::inProgressStates());
  }

}
