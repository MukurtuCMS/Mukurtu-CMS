<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_protocol\Kernel;

use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Field\FieldItemList;
use Drupal\Core\Security\TrustedCallbackInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\mukurtu_protocol\Entity\Community;
use Drupal\mukurtu_protocol\Entity\CommunityInterface;
use Drupal\mukurtu_protocol\Entity\Protocol;
use Drupal\mukurtu_protocol\Entity\ProtocolInterface;
use Drupal\og\Entity\OgRole;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the role message shown in the "Community role" and "Protocol role"
 * blocks.
 *
 * @see \Drupal\mukurtu_protocol\Plugin\Field\FieldFormatter\MukurtuOgGroupSubscribeFormatter
 */
#[Group('mukurtu_protocol')]
class OgGroupRoleFormatterTest extends ProtocolAwareEntityTestBase implements TrustedCallbackInterface {

  /**
   * The community under test.
   */
  protected CommunityInterface $community;

  /**
   * A protocol in the community.
   */
  protected ProtocolInterface $protocol;

  /**
   * How many times the lazy builder has run.
   */
  protected static int $buildCount = 0;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    foreach ([
      'community_manager' => 'Community Manager',
      'community_affiliate' => 'Community Affiliate',
      'community_member' => 'Community Member',
      'elder' => 'Knowledge Keepers & Elders',
    ] as $name => $label) {
      if (!OgRole::loadByGroupAndName('community', 'community', $name)) {
        OgRole::create(['name' => $name, 'label' => $label])
          ->setGroupType('community')
          ->setGroupBundle('community')
          ->save();
      }
    }

    $this->community = Community::create([
      'name' => 'Community',
      'field_access_mode' => 'community-only',
    ]);
    $this->community->save();
    $this->protocol = Protocol::create([
      'name' => 'Protocol',
      'field_communities' => [$this->community->id()],
      'field_access_mode' => 'strict',
    ]);
    $this->protocol->save();
  }

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks(): array {
    return ['lazyBuildRoleMessage'];
  }

  /**
   * Lazy builder that renders the formatter for a group.
   *
   * Runs only on a render cache miss, like the real field formatter output
   * inside a cached entity view.
   */
  public static function lazyBuildRoleMessage(string $entity_type_id, string $entity_id): array {
    static::$buildCount++;
    $group = \Drupal::entityTypeManager()->getStorage($entity_type_id)->load($entity_id);
    return static::buildFormatter($group);
  }

  /**
   * Builds the formatter output for a group as the current user.
   */
  protected static function buildFormatter($group): array {
    $definition = BaseFieldDefinition::create('og_group')
      ->setName('og_group')
      ->setTargetEntityTypeId($group->getEntityTypeId())
      ->setTargetBundle($group->bundle());
    /** @var \Drupal\Core\Field\FormatterInterface $formatter */
    $formatter = \Drupal::service('plugin.manager.field.formatter')->createInstance('mukurtu_og_group_subscribe', [
      'field_definition' => $definition,
      'settings' => [],
      'label' => 'hidden',
      'view_mode' => 'default',
      'third_party_settings' => [],
    ]);
    $items = FieldItemList::createInstance($definition, 'og_group', $group->getTypedData());
    return $formatter->viewElements($items, 'en');
  }

  /**
   * Returns the role message the formatter shows to an account.
   */
  protected function messageFor(AccountInterface $account, $group): string {
    $this->setCurrentUser($account);
    $elements = static::buildFormatter($group);
    return isset($elements[0]) ? (string) $elements[0]['#value'] : '';
  }

  /**
   * Adds a member to a group with the given roles.
   */
  protected function addMember($group, AccountInterface $account, array $role_names = []): void {
    $membership = $this->container->get('og.membership_manager')->createMembership($group, $account);
    foreach ($role_names as $name) {
      $membership->addRole(OgRole::loadByGroupAndName($group->getEntityTypeId(), $group->bundle(), $name));
    }
    $membership->save();
  }

  /**
   * Tests the message for each number of roles.
   */
  public function testRoleMessages(): void {
    $member = $this->createUser();
    $manager = $this->createUser();
    $two = $this->createUser();
    $three = $this->createUser();
    $outsider = $this->createUser();
    $this->addMember($this->community, $member);
    $this->addMember($this->community, $manager, ['community_manager']);
    $this->addMember($this->community, $two, ['community_manager', 'community_affiliate']);
    $this->addMember($this->community, $three, ['community_manager', 'community_affiliate', 'community_member']);

    $this->assertSame('You are a Member.', $this->messageFor($member, $this->community));
    $this->assertSame('You are a Community Manager.', $this->messageFor($manager, $this->community));
    $this->assertSame('You are a Community Manager and a Community Affiliate.', $this->messageFor($two, $this->community));
    $this->assertSame('You are a Community Manager, a Community Affiliate, and a Community Member.', $this->messageFor($three, $this->community));
    $this->assertSame('', $this->messageFor($outsider, $this->community));
  }

  /**
   * Tests that role labels are escaped exactly once.
   */
  public function testRoleLabelsEscapedOnce(): void {
    $two = $this->createUser();
    $three = $this->createUser();
    $this->addMember($this->community, $two, ['community_manager', 'elder']);
    $this->addMember($this->community, $three, ['community_manager', 'elder', 'community_affiliate']);

    $this->assertSame('You are a Community Manager and a Knowledge Keepers &amp; Elders.', $this->messageFor($two, $this->community));
    $this->assertSame('You are a Community Manager, a Knowledge Keepers &amp; Elders, and a Community Affiliate.', $this->messageFor($three, $this->community));
  }

  /**
   * Tests that protocols use the same message.
   */
  public function testProtocolRoleMessages(): void {
    $member = $this->createUser();
    $steward = $this->createUser();
    $this->addMember($this->protocol, $member);
    $this->addMember($this->protocol, $steward, ['protocol_steward']);

    $this->assertSame('You are a Member.', $this->messageFor($member, $this->protocol));
    $this->assertSame('You are a Protocol Steward.', $this->messageFor($steward, $this->protocol));
  }

  /**
   * Tests that the cached message is never shown to another member.
   */
  public function testCachedMessageVariesByUser(): void {
    $member = $this->createUser();
    $manager = $this->createUser();
    $this->addMember($this->community, $member);
    $this->addMember($this->community, $manager, ['community_manager']);

    $this->setCurrentUser($member);
    $elements = static::buildFormatter($this->community);
    $this->assertContains('og_role', $elements['#cache']['contexts']);

    /** @var \Drupal\Core\Render\RendererInterface $renderer */
    $renderer = $this->container->get('renderer');
    $build = function (): array {
      return [
        '#cache' => ['keys' => ['og_group_role_formatter_test']],
        '#lazy_builder' => [
          static::class . '::lazyBuildRoleMessage',
          ['community', (string) $this->community->id()],
        ],
      ];
    };

    // The render cache only works for cacheable (GET or HEAD) requests.
    $this->assertTrue($this->container->get('request_stack')->getCurrentRequest()->isMethodCacheable());
    static::$buildCount = 0;

    // The member renders first and fills the render cache.
    $this->setCurrentUser($member);
    $build_member = $build();
    $this->assertStringContainsString('You are a Member.', (string) $renderer->renderInIsolation($build_member));
    $this->assertSame(1, static::$buildCount);

    // Rendering again as the member comes from the render cache, which shows
    // the cache is in play for the rest of this test.
    $build_member = $build();
    $this->assertStringContainsString('You are a Member.', (string) $renderer->renderInIsolation($build_member));
    $this->assertSame(1, static::$buildCount);

    // The manager must get their own message, not the member's cached one.
    $this->setCurrentUser($manager);
    $build_manager = $build();
    $output = (string) $renderer->renderInIsolation($build_manager);
    $this->assertStringContainsString('You are a Community Manager.', $output);
    $this->assertStringNotContainsString('You are a Member.', $output);
    $this->assertSame(2, static::$buildCount);
  }

}
