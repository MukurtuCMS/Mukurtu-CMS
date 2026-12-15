<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_api\Kernel\JsonApi;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\PageCache\ChainRequestPolicy;
use Drupal\og\Og;
use Drupal\Tests\mukurtu_api\Kernel\ProtocolFixturesKernelTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests option C: Mukurtu's own endpoint in JSON:API format (#400).
 *
 * Research spike. Every standard JSON:API resource type is hidden, and the
 * item route is built with JSON:API Resources. The questions are whether the
 * route still works with nothing else exposed, and whether it closes the
 * Spike 1 gaps for hidden media IDs (Finding 2) and cached responses
 * (Finding 4). The dynamic page cache is on throughout.
 */
#[Group('mukurtu_api')]
class JsonApiResourcesItemTest extends ProtocolFixturesKernelTestBase {

  /**
   * {@inheritdoc}
   *
   * KernelTestBase merges these with the parent class's modules.
   */
  protected static $modules = ['dynamic_page_cache', 'jsonapi_resources', 'mukurtu_api'];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    // The default policy never caches command-line requests, which is how
    // Kernel tests run. A chain with no policies allows every GET.
    $container->getDefinition('dynamic_page_cache_request_policy')
      ->setClass(ChainRequestPolicy::class);
    $container->register('mukurtu_api_test.hide_all_resource_types', HideAllResourceTypes::class)
      ->addTag('event_subscriber');
  }

  /**
   * Builds the item path for a fixture.
   */
  protected function itemPath(string $key): string {
    return '/jsonapi/mukurtu/v1/items/' . $this->fixtures[$key]->id();
  }

  /**
   * Core's standard resources are gone; only the item route answers.
   */
  public function testStandardResourcesHidden(): void {
    [$status] = $this->get('/jsonapi/node/thing', $this->member);
    $this->assertSame(404, $status);
    [$status] = $this->get($this->resourcePath('open_node'), $this->member);
    $this->assertSame(404, $status);

    [$status, $body] = $this->get('/jsonapi', $this->member);
    $this->assertSame(200, $status, $body);
    $this->assertStringNotContainsString('node--thing', $body);
    $this->assertStringNotContainsString('user--user', $body);
  }

  /**
   * A member gets the restricted item as a JSON:API document.
   */
  public function testMemberGetsItem(): void {
    [$status, $body] = $this->get($this->itemPath('secret_node'), $this->member);
    $this->assertSame(200, $status, $body);
    $this->assertStringContainsString('application/vnd.api+json', (string) $this->lastResponse->headers->get('Content-Type'));

    $document = json_decode($body, TRUE);
    $this->assertSame('mukurtu--item', $document['data']['type']);
    $this->assertSame($this->fixtures['secret_node']->uuid(), $document['data']['id']);
    $this->assertSame('SECRET node', $document['data']['attributes']['title']);
    $this->assertSame([[
      'id' => $this->fixtures['secret_media']->uuid(),
      'name' => 'SECRET media',
    ]], $document['data']['attributes']['media']);
  }

  /**
   * People outside the protocol are refused, with nothing in the body.
   */
  public function testNonMembersRefused(): void {
    // The member goes first, so a cached copy would be served if it leaked.
    $this->get($this->itemPath('secret_node'), $this->member);
    foreach ($this->nonMembers() as $who => $account) {
      [$status, $body] = $this->get($this->itemPath('secret_node'), $account);
      $this->assertSame(403, $status, $who);
      $this->assertStringNotContainsString('SECRET', $body, $who);
    }
  }

  /**
   * Restricted media on a public item leaves no ID (Finding 2 closed).
   */
  public function testHiddenMediaLeavesNoId(): void {
    $uuid = $this->fixtures['secret_media']->uuid();
    [$status, $body] = $this->get($this->itemPath('mixed_node'), $this->member);
    $this->assertSame(200, $status, $body);
    $this->assertStringContainsString($uuid, $body, 'A member sees the media.');

    foreach ($this->nonMembers() as $who => $account) {
      [$status, $body] = $this->get($this->itemPath('mixed_node'), $account);
      $this->assertSame(200, $status, "$who\n$body");
      $this->assertStringNotContainsString($uuid, $body, $who);
      $this->assertStringNotContainsString('SECRET', $body, $who);
      $this->assertSame([], json_decode($body, TRUE)['data']['attributes']['media'], $who);
    }
  }

  /**
   * The cache really is in play: a repeated request is a cache hit.
   *
   * Uses the collection, which references no media.
   */
  public function testCacheIsActive(): void {
    $this->get($this->itemPath('secret_collection'), $this->member);
    $this->get($this->itemPath('secret_collection'), $this->member);
    $this->assertSame('HIT', $this->lastResponse->headers->get('X-Drupal-Dynamic-Cache'));
  }

  /**
   * An item that lists media can't be stored in the shared cache.
   *
   * Correct, but slower: MukurtuProtocolMediaAccessControlHandler caches an
   * allowed media "view" result per user on purpose, so any response that
   * checks media access varies by user. This would affect option B too.
   */
  public function testItemWithMediaIsCached(): void {
    $this->get($this->itemPath('mixed_node'), $this->member);
    $this->get($this->itemPath('mixed_node'), $this->member);
    $header = $this->lastResponse->headers->get('X-Drupal-Dynamic-Cache');
    if ($header !== 'HIT') {
      $this->markTestIncomplete("Finding 5: an item that lists media is not cached (X-Drupal-Dynamic-Cache: $header), because allowed media view access varies by user. A membership-based cache context for media access would fix it.");
    }
  }

  /**
   * Removing someone from a protocol takes effect despite the cache.
   */
  public function testRemovedMemberLosesAccess(): void {
    $uuid = $this->fixtures['secret_media']->uuid();
    [, $body] = $this->get($this->itemPath('mixed_node'), $this->member);
    $this->assertStringContainsString($uuid, $body);
    [$status] = $this->get($this->itemPath('secret_node'), $this->member);
    $this->assertSame(200, $status);

    Og::getMembership($this->fixtures['secret_protocol'], $this->member)->delete();

    [, $body] = $this->get($this->itemPath('mixed_node'), $this->member);
    $this->assertStringNotContainsString($uuid, $body);
    [$status] = $this->get($this->itemPath('secret_node'), $this->member);
    $this->assertSame(403, $status);
  }

}
