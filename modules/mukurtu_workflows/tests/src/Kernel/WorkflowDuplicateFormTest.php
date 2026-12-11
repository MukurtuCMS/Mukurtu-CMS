<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_workflows\Kernel;

use Drupal\Core\Config\FileStorage;
use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mukurtu_workflows\Form\WorkflowDuplicateForm;
use Drupal\workflows\Entity\Workflow;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the Duplicate workflow form (#2905).
 *
 * Core's machine name JS only follows a source field that is empty when the
 * page loads, so Name must start empty for the machine name to follow it.
 */
#[Group('mukurtu_workflows')]
class WorkflowDuplicateFormTest extends KernelTestBase {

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

    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installConfig(['og']);

    $module_path = \Drupal::service('extension.list.module')->getPath('mukurtu_workflows');
    $storage = new FileStorage($module_path . '/config/install');
    $editorial = $storage->read('workflows.workflow.mukurtu_editorial_workflow');
    $editorial['type_settings']['entity_types'] = [];
    \Drupal::configFactory()->getEditable('workflows.workflow.mukurtu_editorial_workflow')->setData($editorial)->save();
  }

  /**
   * Name starts empty, and the machine name is generated from it.
   */
  public function testNameStartsEmpty(): void {
    $form = \Drupal::formBuilder()->getForm(WorkflowDuplicateForm::class, Workflow::load('mukurtu_editorial_workflow'));
    $this->assertArrayNotHasKey('#default_value', $form['label']);
    $this->assertSame('', (string) $form['label']['#value']);
    $this->assertSame(['label'], $form['id']['#machine_name']['source']);
  }

  /**
   * The same workflow can be duplicated twice under different names.
   */
  public function testDuplicateTwice(): void {
    foreach (['community_review' => 'Community review', 'elder_review' => 'Elder review'] as $id => $label) {
      $form_state = (new FormState())
        ->addBuildInfo('args', [Workflow::load('mukurtu_editorial_workflow')])
        ->setValues(['label' => $label, 'id' => $id, 'op' => 'Duplicate']);
      \Drupal::formBuilder()->submitForm(WorkflowDuplicateForm::class, $form_state);
      $this->assertEmpty($form_state->getErrors());
      $this->assertSame($label, Workflow::load($id)?->label());
    }
  }

}
