<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_protocol\Kernel\Access;

use Drupal\Core\Database\Database;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mukurtu_protocol\CulturalProtocols;
use Drupal\mukurtu_protocol\Entity\Community;
use Drupal\mukurtu_protocol\Entity\Protocol;
use Drupal\og\Og;
use Drupal\og\OgMembershipInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that node grants are kept for the request and cleared on change.
 *
 * Core asks for an account's grants on every access-checked query, so
 * CulturalProtocols::getAccountGrantIds() keeps them for the request. Every
 * change that affects grants must clear them, or a user keeps access they
 * just lost, or misses access they just gained, until the next request.
 *
 * @see \Drupal\mukurtu_protocol\CulturalProtocols::getAccountGrantIds()
 * @see \Drupal\mukurtu_protocol\Hook\GrantCacheResetHooks
 */
#[Group('mukurtu_protocol')]
class ProtocolGrantCacheTest extends KernelTestBase {

  use UserCreationTrait;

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
    'mukurtu_local_contexts',
    'mukurtu_protocol',
    'node',
    'og',
    'options',
    'path_alias',
    'system',
    'taxonomy',
    'text',
    'user',
    'workflows',
  ];

  /**
   * The community the test protocols belong to.
   */
  protected Community $community;

  /**
   * A strict protocol.
   */
  protected Protocol $protocol;

  /**
   * The account whose grants are checked.
   */
  protected UserInterface $member;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installConfig(['field', 'system', 'og']);
    $this->installEntitySchema('community');
    $this->installEntitySchema('og_membership');
    $this->installEntitySchema('protocol');
    $this->installEntitySchema('user');
    $this->installEntitySchema('workflow');
    $this->installSchema('system', 'sequences');
    $this->installSchema('mukurtu_protocol', 'mukurtu_protocol_map');
    $this->installSchema('mukurtu_protocol', 'mukurtu_protocol_access');

    // Use up uid 1, which bypasses access checks, and act as it while
    // building fixtures.
    $admin = User::create(['name' => 'admin', 'status' => 1]);
    $admin->save();
    $this->container->get('current_user')->setAccount($admin);

    Og::addGroup('community', 'community');
    Og::addGroup('protocol', 'protocol');

    $this->community = Community::create(['name' => 'Community']);
    $this->community->save();
    $this->protocol = $this->createProtocol('strict');
    $this->member = $this->createUser();
  }

  /**
   * Creates a saved protocol in the test community.
   */
  protected function createProtocol(string $access_mode): Protocol {
    $protocol = Protocol::create([
      'name' => $this->randomMachineName(),
      'field_communities' => [$this->community->id()],
      'field_access_mode' => $access_mode,
    ]);
    $protocol->save();
    return $protocol;
  }

  /**
   * Returns the grant ID of a set of protocols.
   */
  protected function setId(Protocol ...$protocols): int {
    return (int) CulturalProtocols::getProtocolSetId(array_map(fn($p) => $p->id(), $protocols));
  }

  /**
   * Returns an account's grant IDs as integers.
   */
  protected function grants(UserInterface $account): array {
    return array_map('intval', array_values(CulturalProtocols::getAccountGrantIds($account)));
  }

  /**
   * A second request for the same account runs no queries.
   */
  public function testGrantsAreKeptForTheRequest(): void {
    $this->protocol->addMember($this->member);
    $first = CulturalProtocols::getAccountGrantIds($this->member);

    Database::startLog('grants');
    $second = CulturalProtocols::getAccountGrantIds($this->member);
    $queries = Database::getLog('grants');

    $this->assertSame($first, $second);
    $this->assertSame([], $queries);
  }

  /**
   * Grants are kept per account.
   */
  public function testGrantsArePerAccount(): void {
    $set = $this->setId($this->protocol);
    $this->protocol->addMember($this->member);
    $other = $this->createUser();

    $this->assertContains($set, $this->grants($this->member));
    $this->assertNotContains($set, $this->grants($other));
  }

  /**
   * Joining a protocol adds its grant in the same request.
   */
  public function testJoiningUpdatesGrants(): void {
    $set = $this->setId($this->protocol);
    $this->assertNotContains($set, $this->grants($this->member));

    $this->protocol->addMember($this->member);

    $this->assertContains($set, $this->grants($this->member));
  }

  /**
   * Leaving a protocol removes its grant in the same request.
   */
  public function testLeavingUpdatesGrants(): void {
    $set = $this->setId($this->protocol);
    $this->protocol->addMember($this->member);
    $this->assertContains($set, $this->grants($this->member));

    $this->protocol->removeMember($this->member);

    $this->assertNotContains($set, $this->grants($this->member));
  }

  /**
   * Opening a protocol adds its grant for everyone in the same request.
   */
  public function testOpeningProtocolUpdatesGrants(): void {
    $set = $this->setId($this->protocol);
    $this->assertNotContains($set, $this->grants($this->member));

    $this->protocol->set('field_access_mode', 'open')->save();

    $this->assertContains($set, $this->grants($this->member));
  }

  /**
   * Being blocked in the protocol's community removes its grant.
   */
  public function testCommunityBlockUpdatesGrants(): void {
    $set = $this->setId($this->protocol);
    $this->community->addMember($this->member);
    $this->protocol->addMember($this->member);
    $this->assertContains($set, $this->grants($this->member));

    Og::getMembership($this->community, $this->member)
      ->setState(OgMembershipInterface::STATE_BLOCKED)
      ->save();

    $this->assertNotContains($set, $this->grants($this->member));
  }

  /**
   * A new protocol set the account belongs to adds its grant.
   */
  public function testNewProtocolSetUpdatesGrants(): void {
    $second = $this->createProtocol('strict');
    $this->protocol->addMember($this->member);
    $second->addMember($this->member);
    $before = CulturalProtocols::getAccountGrantIds($this->member);

    $set = $this->setId($this->protocol, $second);

    $this->assertNotContains((string) $set, $before);
    $this->assertContains($set, $this->grants($this->member));
  }

  /**
   * Deleting a protocol removes its grant from the open protocols.
   */
  public function testDeletingProtocolUpdatesGrants(): void {
    $open = $this->createProtocol('open');
    $set = $this->setId($open);
    $this->assertContains($set, $this->grants($this->member));

    $open->delete();

    $this->assertNotContains($set, $this->grants($this->member));
  }

}
