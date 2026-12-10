<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_notifications\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\workflows\Entity\Workflow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests which moderation state changes send a notification (#2893).
 */
#[Group('mukurtu_notifications')]
class ModerationNotificationTemplateTest extends KernelTestBase {

  use ContentModerationTestTrait;

  /**
   * See NewAccountCreatedRecipientsTest: message_ui config never validates.
   *
   * {@inheritdoc}
   */
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'comment',
    'content_moderation',
    'field',
    'field_group',
    'file',
    'filter',
    'flag',
    'geofield',
    'image',
    'layout_builder',
    'leaflet',
    'media',
    'message',
    'message_notify',
    'message_subscribe',
    'message_subscribe_email',
    'message_ui',
    'node',
    'og',
    'options',
    'system',
    'taxonomy',
    'text',
    'user',
    'views',
    'workflows',
    'mukurtu_core',
    'mukurtu_notifications',
    'mukurtu_protocol',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('content_moderation_state');

    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();

    // Editorial-style states plus a custom review state and a custom
    // published state.
    $workflow = Workflow::create([
      'type' => 'content_moderation',
      'id' => 'custom_review',
      'label' => 'Custom review',
      'type_settings' => [
        'states' => [
          'draft' => [
            'label' => 'Draft',
            'weight' => 0,
            'published' => FALSE,
            'default_revision' => TRUE,
          ],
          'needs_review' => [
            'label' => 'Awaiting Review',
            'weight' => 1,
            'published' => FALSE,
            'default_revision' => TRUE,
          ],
          'revision_requested' => [
            'label' => 'Edits Needed',
            'weight' => 2,
            'published' => FALSE,
            'default_revision' => TRUE,
          ],
          'elder_review' => [
            'label' => 'Elder review',
            'weight' => 3,
            'published' => FALSE,
            'default_revision' => TRUE,
          ],
          'published' => [
            'label' => 'Published',
            'weight' => 4,
            'published' => TRUE,
            'default_revision' => TRUE,
          ],
          'featured' => [
            'label' => 'Featured',
            'weight' => 5,
            'published' => TRUE,
            'default_revision' => TRUE,
          ],
          'archived' => [
            'label' => 'Archived',
            'weight' => 6,
            'published' => FALSE,
            'default_revision' => TRUE,
          ],
        ],
        'transitions' => [],
      ],
    ]);
    $workflow->save();
    $this->addEntityTypeAndBundleToWorkflow($workflow, 'node', 'page');
  }

  /**
   * Provides state changes and the template each should send.
   */
  public static function stateChangeProvider(): array {
    return [
      'draft to awaiting review' => ['draft', 'needs_review', 'mukurtu_content_for_review'],
      'resubmit from edits needed' => ['revision_requested', 'needs_review', 'mukurtu_content_for_review'],
      'to published' => ['needs_review', 'published', 'mukurtu_content_published'],
      'to archived' => ['published', 'archived', 'mukurtu_content_archived'],
      'awaiting review back to draft' => ['needs_review', 'draft', 'mukurtu_content_to_draft'],
      'edits needed back to draft' => ['revision_requested', 'draft', 'mukurtu_content_to_draft'],
      'custom review back to draft' => ['elder_review', 'draft', 'mukurtu_content_to_draft'],
      'draft stays draft' => ['draft', 'draft', NULL],
      'new draft' => [NULL, 'draft', NULL],
      'to edits needed' => ['needs_review', 'revision_requested', NULL],
      'draft to custom review' => ['draft', 'elder_review', 'mukurtu_content_for_review'],
      'published to custom review' => ['published', 'elder_review', 'mukurtu_content_for_review'],
      'between review states' => ['needs_review', 'elder_review', NULL],
      'to custom published state' => ['published', 'featured', NULL],
    ];
  }

  /**
   * Each state change picks the expected template, or none.
   */
  #[DataProvider('stateChangeProvider')]
  public function testTemplateForStateChange(?string $old_state, string $new_state, ?string $expected): void {
    $node = Node::create(['type' => 'page', 'title' => 'Test']);
    $this->assertSame($expected, _mukurtu_notifications_moderation_template($node, $old_state, $new_state));
  }

}
