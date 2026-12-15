<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_api\Kernel\JsonApi;

use Drupal\Tests\mukurtu_api\Kernel\ProtocolFixturesKernelTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Audits what core JSON:API exposes across cultural protocols (#400).
 *
 * Research spike. Each test asserts the secure behavior: someone outside a
 * strict protocol learns nothing about content under it. Every restricted
 * fixture has "SECRET" in its label or text, so a probe checks the raw
 * response for that marker.
 *
 * A confirmed gap is recorded with markTestIncomplete('Finding N: ...') so
 * the suite still passes while each gap stays visible and numbered. The
 * numbers match the "Spike results" section of the #400 options report.
 */
#[Group('mukurtu_api')]
class JsonApiProtocolAccessTest extends ProtocolFixturesKernelTestBase {

  /**
   * The fixtures work: a member of A sees A's node, others are refused.
   */
  public function testFixturesBehaveLikeTheSite(): void {
    [$status, $body] = $this->get($this->resourcePath('secret_node'), $this->member);
    $this->assertSame(200, $status, $body);
    $this->assertStringContainsString('SECRET node', $body);

    foreach ($this->nonMembers() as $who => $account) {
      $this->assertFalse($this->fixtures['secret_node']->access('view', $account), "$who can't view the node on the site.");
      $this->assertTrue($this->fixtures['open_node']->access('view', $account), "$who can view the open node on the site.");
    }
  }

  /**
   * Individual restricted items return 403 with nothing in the body.
   */
  public function testIndividualResources(): void {
    $keys = [
      'secret_node', 'secret_media', 'secret_paragraph', 'secret_file',
      'secret_protocol', 'secret_community', 'secret_collection', 'secret_multipage',
    ];
    foreach ($keys as $key) {
      foreach ($this->nonMembers() as $who => $account) {
        [$status, $body] = $this->get($this->resourcePath($key), $account);
        $this->assertSame(403, $status, "$who: $key");
        $this->assertStringNotContainsString('SECRET', $body, "$who: $key");
      }
    }
  }

  /**
   * Node and media lists leave out restricted items.
   */
  public function testNodeAndMediaCollections(): void {
    $this->assertSame([], $this->leaksTo('/jsonapi/node/thing'));
    $this->assertSame([], $this->leaksTo('/jsonapi/media/document'));
  }

  /**
   * Collection and multipage item lists leave out restricted ones.
   */
  public function testCollectionAndMultipageCollections(): void {
    $this->assertSame([], $this->leaksTo('/jsonapi/node/collection'));
    $this->assertSame([], $this->leaksTo('/jsonapi/multipage_item/multipage_item'));
  }

  /**
   * The protocol list leaves out strict protocols.
   */
  public function testProtocolCollection(): void {
    $this->assertSame([], $this->leaksTo('/jsonapi/protocol/protocol'));
  }

  /**
   * The community list leaves out community-only communities.
   */
  public function testCommunityCollection(): void {
    $this->assertSame([], $this->leaksTo('/jsonapi/community/community'));
  }

  /**
   * Paragraph lists leave out paragraphs on restricted items.
   */
  public function testParagraphCollection(): void {
    $this->assertSame([], $this->leaksTo('/jsonapi/paragraph/text_block'));
  }

  /**
   * File lists leave out files attached to restricted media.
   */
  public function testFileCollection(): void {
    $this->assertSame([], $this->leaksTo('/jsonapi/file/file'));
  }

  /**
   * Term names used only on restricted items stay hidden (#2643).
   *
   * On the site, TermVisibility hides these names from term pages and
   * browse facets.
   */
  public function testTermCollection(): void {
    $leaks = $this->leaksTo('/jsonapi/taxonomy_term/keywords');
    if ($leaks === ['anonymous', 'outsider']) {
      $this->markTestIncomplete('Finding 1: /jsonapi/taxonomy_term lists term names used only on restricted items to anonymous visitors and non-members. TermVisibility (#2643) is applied in a controller and a Views filter, not in term access, so JSON:API bypasses it.');
    }
    $this->assertSame([], $leaks);
  }

  /**
   * Protocol memberships aren't listed to people outside the protocol.
   */
  public function testMembershipCollection(): void {
    // A membership names its group by UUID, not by label.
    // Members can't list memberships either, so there's no positive control.
    $this->assertSame([], $this->leaksTo('/jsonapi/og_membership/default', $this->fixtures['secret_protocol']->uuid(), FALSE));
  }

  /**
   * Including a restricted relationship doesn't reveal it.
   */
  public function testIncludeRestrictedMedia(): void {
    $this->assertSame([], $this->leaksTo($this->resourcePath('mixed_node') . '?include=field_test_media,field_test_media.field_media_file'));
  }

  /**
   * An open item's relationship data doesn't identify restricted media.
   *
   * JSON:API lists a relationship's type and UUID even when the target
   * can't be viewed. A UUID reveals that a hidden item exists and lets
   * someone track it across items, but not what it is.
   */
  public function testRelationshipIdentifiers(): void {
    $leaks = $this->leaksTo($this->resourcePath('mixed_node'), $this->fixtures['secret_media']->uuid());
    if ($leaks === ['anonymous', 'outsider']) {
      $this->markTestIncomplete('Finding 2: an open item\'s relationships list the type and UUID of restricted media it references. This reveals that a hidden item exists, but not its name or file.');
    }
    $this->assertSame([], $leaks);
  }

  /**
   * The user list doesn't name people to anonymous visitors.
   */
  public function testUserCollection(): void {
    $leaks = $this->leaksTo('/jsonapi/user/user', 'member-a');
    if ($leaks === ['anonymous', 'outsider']) {
      $this->markTestIncomplete('Finding 3: /jsonapi/user/user lists the display name and UUID of every active account, including administrators, to anonymous visitors. Core allows "view label" on users, and the site has no page that lists accounts like this.');
    }
    $this->assertSame([], $leaks);
  }

  /**
   * Filtering on a restricted item's field doesn't confirm it exists.
   *
   * If filtering open items by the name of restricted media they reference
   * changes the result, someone can guess names one at a time.
   */
  public function testFilterOnRestrictedRelationship(): void {
    $hit = '/jsonapi/node/thing?filter[field_test_media.name]=' . rawurlencode('SECRET media');
    $miss = '/jsonapi/node/thing?filter[field_test_media.name]=' . rawurlencode('No such media');
    // Control: the filter works for a member, who gets both items that use it.
    [$status, $body] = $this->get($hit, $this->member);
    $this->assertSame(200, $status, $body);
    $this->assertCount(2, json_decode($body, TRUE)['data']);
    foreach ($this->nonMembers() as $who => $account) {
      [$hitStatus, $hitBody] = $this->get($hit, $account);
      [$missStatus, $missBody] = $this->get($miss, $account);
      $hitCount = count(json_decode($hitBody, TRUE)['data'] ?? []);
      $missCount = count(json_decode($missBody, TRUE)['data'] ?? []);
      $this->assertSame([$missStatus, $missCount], [$hitStatus, $hitCount], "$who can tell restricted media's name from a filter.");
    }
  }

  /**
   * Nobody can filter paragraphs, so their text can't be guessed.
   *
   * JSON:API only filters an entity type that has a
   * hook_jsonapi_ENTITY_TYPE_filter_access() implementation. Core has none
   * for paragraphs, so TemporaryQueryGuard makes every paragraph filter match
   * nothing, even for members. The same applies to communities, protocols and
   * multipage items. A real Mukurtu API that needs these filters must add
   * those hooks and make them protocol-aware.
   */
  public function testParagraphFilterIsClosed(): void {
    $path = '/jsonapi/paragraph/text_block?filter[field_text]=' . rawurlencode('SECRET paragraph');
    foreach (['member' => $this->member] + $this->nonMembers() as $who => $account) {
      [$status, $body] = $this->get($path, $account);
      $this->assertSame(200, $status, "$who: $body");
      $this->assertSame([], json_decode($body, TRUE)['data'], "$who: $body");
      $this->assertSame(0, $this->omittedCount($body), "$who: $body");
    }
  }

  /**
   * Counts the items JSON:API reports as omitted for lack of access.
   */
  protected function omittedCount(string $body): int {
    $links = json_decode($body, TRUE)['meta']['omitted']['links'] ?? [];
    unset($links['help']);
    return count($links);
  }

}
