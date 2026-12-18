<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_api\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\PageCache\ChainRequestPolicy;
use Drupal\node\Entity\Node;
use Drupal\og\Og;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the read endpoints with the dynamic page cache on (#2902).
 *
 * The cache must never serve one person's answer to another.
 */
#[Group('mukurtu_api')]
final class ReadEndpointsCacheTest extends ProtocolFixturesKernelTestBase {

  /**
   * {@inheritdoc}
   *
   * KernelTestBase merges these with the parent class's modules.
   */
  protected static $modules = ['dynamic_page_cache'];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    // The default policy never caches command-line requests, which is how
    // Kernel tests run. A chain with no policies allows every GET.
    $container->getDefinition('dynamic_page_cache_request_policy')
      ->setClass(ChainRequestPolicy::class);
  }

  /**
   * The paths to check, each holding something only a member may see.
   *
   * @var string[]
   */
  private array $paths;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $collection = Node::create([
      'type' => 'collection',
      'title' => 'Open collection',
      'status' => 1,
      'field_items_in_collection' => [$this->fixtures['open_node'], $this->fixtures['secret_node']],
    ]);
    $collection->setSharingSetting('any');
    $collection->setProtocols([$this->fixtures['open_protocol']]);
    $collection->save();
    $this->paths = [
      '/jsonapi/mukurtu/v1/items/' . $this->fixtures['secret_node']->uuid(),
      '/jsonapi/mukurtu/v1/items/' . $this->fixtures['mixed_node']->uuid(),
      '/jsonapi/mukurtu/v1/collections/' . $collection->uuid() . '/items',
    ];
  }

  /**
   * A member's cached answer never reaches anyone else, in either order.
   */
  public function testNoLeakBetweenPeople(): void {
    foreach ($this->paths as $path) {
      [, $body] = $this->get($path, $this->member);
      $this->assertStringContainsString('SECRET', json_encode($body), "Member: $path");
      foreach ($this->nonMembers() as $who => $account) {
        [, $body] = $this->get($path, $account);
        $this->assertStringNotContainsString('SECRET', json_encode($body), "$who after member: $path");
      }
    }
    // And the other way round: an outsider's 404 or shorter list isn't
    // served to a member.
    $this->container->get('cache.dynamic_page_cache')->deleteAll();
    foreach ($this->paths as $path) {
      $this->get($path, $this->outsider);
      [$status, $body] = $this->get($path, $this->member);
      $this->assertSame(200, $status, "Member after outsider: $path");
      $this->assertStringContainsString('SECRET', json_encode($body), "Member after outsider: $path");
    }
  }

  /**
   * The cache really is in play: a repeated request is a cache hit.
   *
   * Uses an item with no media and nothing hidden: media access, and any
   * refusal, vary by person, which the dynamic page cache doesn't store
   * (Finding 5).
   */
  public function testCacheIsActive(): void {
    $node = Node::create(['type' => 'thing', 'title' => 'Plain item', 'status' => 1]);
    $node->setSharingSetting('any');
    $node->setProtocols([$this->fixtures['open_protocol']]);
    $node->save();
    $path = '/jsonapi/mukurtu/v1/items/' . $node->uuid();
    $this->get($path, $this->outsider);
    [, , $response] = $this->get($path, $this->outsider);
    $this->assertSame('HIT', $response->headers->get('X-Drupal-Dynamic-Cache'));
  }

  /**
   * Removing someone from a protocol takes effect despite the cache.
   */
  public function testRemovedMemberLosesAccess(): void {
    foreach ($this->paths as $path) {
      [, $body] = $this->get($path, $this->member);
      $this->assertStringContainsString('SECRET', json_encode($body), "Before removal: $path");
    }

    Og::getMembership($this->fixtures['secret_protocol'], $this->member)->delete();

    foreach ($this->paths as $path) {
      [, $body] = $this->get($path, $this->member);
      $this->assertStringNotContainsString('SECRET', json_encode($body), "After removal: $path");
    }
  }

}
