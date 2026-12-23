<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_api\Kernel;

use Drupal\node\Entity\Node;
use Drupal\og\Og;
use Drupal\taxonomy\Entity\Term;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the four access rules of the item serializer (#2899).
 *
 * A document never shows more than the website would show the same person.
 */
#[Group('mukurtu_api')]
final class ItemSerializerAccessTest extends ProtocolFixturesKernelTestBase {

  /**
   * Rule 1: items load with access('view', $account, TRUE).
   */
  public function testItemNeedsViewAccess(): void {
    [$document] = $this->document('secret_node', $this->member);
    $this->assertSame('SECRET node', $document['title']);
    $this->assertSame($this->fixtures['secret_node']->uuid(), $document['id']);

    foreach ($this->nonMembers() as $who => $account) {
      [$document] = $this->document('secret_node', $account);
      $this->assertNull($document, "$who gets no document for a strict item.");
      [$document] = $this->document('open_node', $account);
      $this->assertSame('Public node', $document['title'], "$who gets the open item.");
    }
  }

  /**
   * Rule 1: someone removed from a protocol loses access at once.
   */
  public function testRemovedMemberLosesAccess(): void {
    [$document] = $this->document('secret_node', $this->member);
    $this->assertNotNull($document);
    [$document] = $this->document('mixed_node', $this->member);
    $this->assertNotNull($this->field($document, 'field_test_media'));

    Og::getMembership($this->fixtures['secret_protocol'], $this->member)->delete();

    [$document] = $this->document('secret_node', $this->member);
    $this->assertNull($document);
    [$document] = $this->document('mixed_node', $this->member);
    $this->assertNull($this->field($document, 'field_test_media'));
  }

  /**
   * Rule 2: references list only viewable targets, leaving no trace of others.
   */
  public function testHiddenTargetsLeaveNoTrace(): void {
    [$document] = $this->document('mixed_node', $this->member);
    $this->assertSame('SECRET media', $this->field($document, 'field_test_media')['value'][0]['name']);
    $this->assertSame('SECRET node', $this->field($document, 'field_test_related')['value'][0]['name']);

    $secrets = [
      $this->fixtures['secret_media']->uuid(),
      $this->fixtures['secret_node']->uuid(),
      $this->fixtures['secret_file']->uuid(),
      'SECRET',
    ];
    foreach ($this->nonMembers() as $who => $account) {
      [$document] = $this->document('mixed_node', $account);
      $this->assertSame('Public node with restricted media', $document['title']);
      // A field whose every target is hidden is left out, so not even an
      // empty list shows that something was there.
      $this->assertNull($this->field($document, 'field_test_media'), "$who sees no media field.");
      $this->assertNull($this->field($document, 'field_test_related'), "$who sees no related field.");
      $encoded = json_encode($document);
      foreach ($secrets as $secret) {
        $this->assertStringNotContainsString($secret, $encoded, "$who sees no trace of $secret.");
      }
    }
  }

  /**
   * Rule 2: a hidden target among visible ones leaves no gap or count.
   */
  public function testHiddenTargetAmongVisibleOnes(): void {
    $node = $this->fixtures['mixed_node'];
    $node->set('field_test_media', [$this->fixtures['open_media'], $this->fixtures['secret_media']]);
    $node->save();

    [$document] = $this->document('mixed_node', $this->outsider);
    $media = $this->field($document, 'field_test_media')['value'];
    $this->assertCount(1, $media);
    $this->assertSame($this->fixtures['open_media']->uuid(), $media[0]['id']);
  }

  /**
   * Rule 3: term references go through term access.
   */
  public function testTermsNeedViewAccess(): void {
    $hidden = Term::create(['vid' => 'keywords', 'name' => 'SECRET unpublished term', 'status' => 0]);
    $hidden->save();
    $node = $this->fixtures['open_node'];
    $node->set('field_test_keywords', [$this->fixtures['open_term'], $hidden]);
    $node->save();

    foreach ($this->nonMembers() + ['member' => $this->member] as $who => $account) {
      [$document] = $this->document('open_node', $account);
      $names = array_column($this->field($document, 'field_test_keywords')['value'], 'name');
      $this->assertSame(['Public term'], $names, "$who sees only the published term.");
    }

    // Someone who may see unpublished terms on the site sees it here too.
    $role = Role::create(['id' => 'term_admin', 'label' => 'Term admin']);
    $role->grantPermission('administer taxonomy');
    $role->save();
    $admin = User::create(['name' => 'term-admin', 'status' => 1, 'roles' => ['term_admin']]);
    $admin->save();
    [$document] = $this->document('open_node', $admin);
    $names = array_column($this->field($document, 'field_test_keywords')['value'], 'name');
    $this->assertSame(['Public term', 'SECRET unpublished term'], $names);
  }

  /**
   * Rule 4: the cacheability of every access result is kept.
   *
   * That includes the results that hid something, so a cached document
   * changes when access does.
   */
  public function testAccessCacheabilityIsKept(): void {
    // Node access, and term access, which varies by protocol memberships.
    [, $cacheability] = $this->document('open_node', $this->outsider);
    $this->assertContains('user.node_grants:view', $cacheability->getCacheContexts());
    $this->assertContains('mukurtu_memberships', $cacheability->getCacheContexts());
    $this->assertContains('taxonomy_term:' . $this->fixtures['open_term']->id(), $cacheability->getCacheTags());

    // Refused media and a refused related item still leave their cache tags,
    // so a membership or protocol change clears the cached document.
    [, $cacheability] = $this->document('mixed_node', $this->outsider);
    $tags = $cacheability->getCacheTags();
    $this->assertContains('media:' . $this->fixtures['secret_media']->id(), $tags);
    $this->assertContains('user:' . $this->outsider->id(), $tags);
    $this->assertContains('user.node_grants:view', $cacheability->getCacheContexts());

    // A refused item: editing it clears a cached refusal.
    [, $cacheability] = $this->document('secret_node', $this->outsider);
    $this->assertContains('node:' . $this->fixtures['secret_node']->id(), $cacheability->getCacheTags());
    // Mukurtu's refusals carry no user or grants context, so a refusal
    // varies by person.
    $this->assertContains('user', $cacheability->getCacheContexts());

    foreach (['open_node', 'mixed_node', 'secret_node'] as $key) {
      [, $cacheability] = $this->document($key, $this->outsider);
      $this->assertNotSame(0, $cacheability->getCacheMaxAge(), "$key stays cacheable.");
    }
  }

  /**
   * Rule 4: an item without restricted media isn't cached per person.
   */
  public function testItemIsNotCachedPerPerson(): void {
    $node = Node::create(['type' => 'thing', 'title' => 'Plain item', 'status' => 1]);
    $node->setSharingSetting('any');
    $node->setProtocols([$this->fixtures['open_protocol']]);
    $node->save();
    $this->fixtures['plain_node'] = $node;

    [$document, $cacheability] = $this->document('plain_node', $this->outsider);
    $this->assertSame('Plain item', $document['title']);
    $this->assertNotContains('user', $cacheability->getCacheContexts());
  }

}
