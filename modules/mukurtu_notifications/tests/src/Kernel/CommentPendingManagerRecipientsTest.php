<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_notifications\Kernel;

use Drupal\comment\CommentInterface;
use Drupal\comment\Entity\Comment;
use Drupal\comment\Tests\CommentTestTrait;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\message\Entity\Message;
use Drupal\message\Entity\MessageTemplate;
use Drupal\mukurtu_protocol\CulturalProtocolControlledInterface;
use Drupal\mukurtu_protocol\Entity\Community;
use Drupal\mukurtu_protocol\Entity\Protocol;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeAccessRebuild;
use Drupal\og\Entity\OgRole;
use Drupal\og\Og;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests who is notified when a comment on protocol content is submitted.
 *
 * Mukurtu managers and Administrators get the "awaiting approval" notice for
 * content they can view, alongside protocol stewards (#2892). They don't get
 * the notice for comments that publish without approval.
 */
#[Group('mukurtu_notifications')]
class CommentPendingManagerRecipientsTest extends KernelTestBase {

  use CommentTestTrait;

  /**
   * Disabled for the same pre-existing message_ui '#group' schema issue
   * described in NewAccountCreatedRecipientsTest.
   *
   * {@inheritdoc}
   */
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'block_content',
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
    'node_access_test',
    'og',
    'options',
    'system',
    'taxonomy',
    'text',
    'user',
    'views',
    'workflows',
    'mukurtu_collection',
    'mukurtu_core',
    'mukurtu_notifications',
    'mukurtu_protocol',
  ];

  /**
   * The content owner, created first so it's uid 1.
   */
  protected User $owner;

  /**
   * A community for protocols to belong to.
   */
  protected Community $community;

  /**
   * A strict protocol the test content belongs to.
   */
  protected Protocol $protocol;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $module_path = \Drupal::service('extension.list.module')->getPath('mukurtu_notifications');
    require_once $module_path . '/mukurtu_notifications.install';

    $this->installConfig(['og', 'filter', 'comment', 'system', 'message']);
    $this->installEntitySchema('block_content');
    $this->installEntitySchema('node');
    $this->installEntitySchema('comment');
    $this->installEntitySchema('workflow');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('og_membership');
    $this->installEntitySchema('user');
    $this->installEntitySchema('message');
    $this->installEntitySchema('community');
    $this->installEntitySchema('protocol');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('system', ['sequences']);
    $this->installSchema('mukurtu_protocol', 'mukurtu_protocol_map');
    $this->installSchema('mukurtu_protocol', 'mukurtu_protocol_access');
    $this->installSchema('comment', ['comment_entity_statistics']);
    mukurtu_notifications_create_field_notify_email_categories();

    \Drupal::service(NodeAccessRebuild::class)->rebuild();

    // Only the two templates and fields mukurtu_notifications_comment_insert()
    // uses; see NewAccountCreatedRecipientsTest for why the module's own
    // config isn't installed.
    foreach (['mukurtu_protocol_comment', 'mukurtu_protocol_comment_pending'] as $template) {
      MessageTemplate::create(['template' => $template, 'label' => $template])->save();
    }
    $fields = [
      'field_item' => ['type' => 'entity_reference', 'settings' => ['target_type' => 'node']],
      'field_user' => ['type' => 'entity_reference', 'settings' => ['target_type' => 'user']],
      'field_title' => ['type' => 'string', 'settings' => []],
      'field_content_type' => ['type' => 'string', 'settings' => []],
    ];
    foreach ($fields as $name => $definition) {
      FieldStorageConfig::create([
        'field_name' => $name,
        'entity_type' => 'message',
      ] + $definition)->save();
      foreach (['mukurtu_protocol_comment', 'mukurtu_protocol_comment_pending'] as $template) {
        FieldConfig::create([
          'field_name' => $name,
          'entity_type' => 'message',
          'bundle' => $template,
        ])->save();
      }
    }

    Og::addGroup('community', 'community');
    Og::addGroup('protocol', 'protocol');

    NodeType::create(['type' => 'thing', 'name' => 'Protocol Controlled Thing'])->save();
    $this->addDefaultCommentField('node', 'thing');

    $authenticated = Role::create(['id' => 'authenticated', 'label' => 'Authenticated']);
    $authenticated->grantPermission('access content');
    $authenticated->grantPermission('access comments');
    $authenticated->grantPermission('post comments');
    $authenticated->save();
    Role::create(['id' => 'mukurtu_manager', 'label' => 'Mukurtu Manager'])->save();
    Role::create(['id' => 'administrator', 'label' => 'Administrator', 'is_admin' => TRUE])->save();

    $stewardRole = OgRole::create([
      'name' => 'protocol_steward',
      'label' => 'Protocol Steward',
      'permissions' => ['administer comments'],
    ]);
    $stewardRole->setGroupType('protocol');
    $stewardRole->setGroupBundle('protocol');
    $stewardRole->save();

    // uid 1, which CulturalProtocolItem::preSave() exempts from its "can the
    // saving user apply this protocol" check. Also returned by
    // mukurtu_core_get_manager_role_uids(), so it's expected among the
    // recipients of pending notices below.
    $this->owner = $this->createUser('owner');
    \Drupal::currentUser()->setAccount($this->owner);

    $this->community = Community::create(['name' => 'Community 1']);
    $this->community->save();
    $this->community->addMember($this->owner);

    $this->protocol = Protocol::create([
      'name' => 'Strict protocol',
      'field_communities' => [$this->community->id()],
      'field_access_mode' => 'strict',
    ]);
    $this->protocol->save();
  }

  /**
   * Creates an active user without an email address, so nothing is mailed.
   */
  protected function createUser(string $name, array $roles = [], bool $active = TRUE): User {
    $user = User::create(['name' => $name, 'status' => (int) $active]);
    foreach ($roles as $role) {
      $user->addRole($role);
    }
    $user->save();
    return $user;
  }

  /**
   * Creates published content in the strict protocol.
   */
  protected function createContent(): Node {
    $node = Node::create([
      'title' => 'Item',
      'type' => 'thing',
      'status' => TRUE,
      'uid' => $this->owner->id(),
    ]);
    assert($node instanceof CulturalProtocolControlledInterface);
    $node->setSharingSetting('any');
    $node->setProtocols([$this->protocol]);
    $node->save();
    return $node;
  }

  /**
   * Posts a comment on the node as the given user.
   */
  protected function postComment(Node $node, User $author, bool $published): void {
    \Drupal::currentUser()->setAccount($author);
    Comment::create([
      'entity_type' => 'node',
      'entity_id' => $node->id(),
      'field_name' => 'comment',
      'comment_type' => 'comment',
      'subject' => 'A comment',
      'uid' => $author->id(),
      'status' => $published ? CommentInterface::PUBLISHED : CommentInterface::NOT_PUBLISHED,
    ])->save();
  }

  /**
   * Returns the recipient uids of every message using the given template.
   *
   * @return int[]
   *   Recipient user IDs.
   */
  protected function recipientsOf(string $template): array {
    $messages = \Drupal::entityTypeManager()
      ->getStorage('message')
      ->loadByProperties(['template' => $template]);
    return array_map(static fn (Message $message): int => (int) $message->getOwnerId(), array_values($messages));
  }

  /**
   * A pending comment notifies managers and Administrators who can view the
   * content, and no one else beyond the commenter and stewards.
   */
  public function testPendingCommentNotifiesManagersWhoCanView(): void {
    $memberManager = $this->createUser('member_manager', ['mukurtu_manager']);
    $this->protocol->addMember($memberManager);
    $outsideManager = $this->createUser('outside_manager', ['mukurtu_manager']);
    $blockedManager = $this->createUser('blocked_manager', ['mukurtu_manager'], FALSE);
    $this->protocol->addMember($blockedManager);
    $administrator = $this->createUser('administrator', ['administrator']);
    $steward = $this->createUser('steward');
    $this->protocol->addMember($steward, ['protocol_steward']);
    $commenter = $this->createUser('commenter');
    $this->protocol->addMember($commenter);
    $bystander = $this->createUser('bystander');
    $this->protocol->addMember($bystander);

    $this->postComment($this->createContent(), $commenter, FALSE);

    $recipients = $this->recipientsOf('mukurtu_protocol_comment_pending');
    $this->assertEqualsCanonicalizing([
      (int) $this->owner->id(),
      (int) $memberManager->id(),
      (int) $administrator->id(),
      (int) $steward->id(),
      (int) $commenter->id(),
    ], $recipients, 'Only viewing managers, Administrators, stewards, and the commenter are notified.');
    $this->assertNotContains((int) $outsideManager->id(), $recipients, "A manager who can't view strict protocol content isn't notified.");
    $this->assertNotContains((int) $blockedManager->id(), $recipients, "A blocked manager isn't notified.");
    $this->assertSame([], $this->recipientsOf('mukurtu_protocol_comment'));
  }

  /**
   * A comment that publishes without approval doesn't notify managers.
   */
  public function testPublishedCommentDoesNotNotifyManagers(): void {
    $memberManager = $this->createUser('member_manager', ['mukurtu_manager']);
    $this->protocol->addMember($memberManager);
    $steward = $this->createUser('steward');
    $this->protocol->addMember($steward, ['protocol_steward']);
    $commenter = $this->createUser('commenter');
    $this->protocol->addMember($commenter);

    $this->postComment($this->createContent(), $commenter, TRUE);

    $this->assertEqualsCanonicalizing([
      (int) $steward->id(),
      (int) $commenter->id(),
    ], $this->recipientsOf('mukurtu_protocol_comment'));
    $this->assertSame([], $this->recipientsOf('mukurtu_protocol_comment_pending'));
  }

}
