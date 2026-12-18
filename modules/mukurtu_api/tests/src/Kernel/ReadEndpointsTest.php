<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_api\Kernel;

use Drupal\Core\Session\AnonymousUserSession;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\media\Entity\Media;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Term;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the app's item and collection endpoints (#2902).
 *
 * Requests go through the HTTP kernel, so routing, JSON:API Resources and
 * the access checks all run as they do on a site.
 */
#[Group('mukurtu_api')]
final class ReadEndpointsTest extends ProtocolFixturesKernelTestBase {

  /**
   * An open collection holding open and restricted items.
   */
  private NodeInterface $collection;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // The field the website takes an item's representative media from.
    FieldStorageConfig::create([
      'entity_type' => 'node',
      'field_name' => 'field_media_assets',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'media'],
      'cardinality' => -1,
    ])->save();
    FieldConfig::create(['entity_type' => 'node', 'bundle' => 'thing', 'field_name' => 'field_media_assets'])->save();
    $mixed = Node::load($this->fixtures['mixed_node']->id());
    $mixed->set('field_media_assets', [$this->fixtures['secret_media'], $this->fixtures['open_media']])->save();

    $child = Node::create([
      'type' => 'collection',
      'title' => 'Child collection',
      'field_summary' => 'Baskets from the coast.',
      'status' => 1,
    ]);
    $child->setSharingSetting('any');
    $child->setProtocols([$this->fixtures['open_protocol']]);
    $child->save();

    $this->collection = Node::create([
      'type' => 'collection',
      'title' => 'Open collection',
      'status' => 1,
      'field_items_in_collection' => [
        $this->fixtures['secret_node'],
        $this->fixtures['open_node'],
        $mixed,
        $child,
      ],
    ]);
    $this->collection->setSharingSetting('any');
    $this->collection->setProtocols([$this->fixtures['open_protocol']]);
    $this->collection->save();
  }

  /**
   * A member gets an item they can view, as an item document.
   */
  public function testItem(): void {
    [$status, $body, $response] = $this->get($this->path('items', 'secret_node'), $this->member);
    $this->assertSame(200, $status, json_encode($body));
    $this->assertStringContainsString('application/vnd.api+json', (string) $response->headers->get('Content-Type'));
    $this->assertSame('mukurtu--item', $body['data']['type']);
    $this->assertSame($this->fixtures['secret_node']->uuid(), $body['data']['id']);
    $this->assertSame('SECRET node', $body['data']['attributes']['title']);
    $this->assertSame('thing', $body['data']['attributes']['bundle']);
    $this->assertSame('en', $body['data']['attributes']['langcode']);
    $this->assertContains('field_test_keywords', array_column($body['data']['attributes']['fields'], 'name'));
  }

  /**
   * An item someone can't view looks the same as one that doesn't exist.
   */
  public function testHiddenItemLooksMissing(): void {
    [, $missing] = $this->get('/jsonapi/mukurtu/v1/items/00000000-0000-4000-8000-000000000000', $this->outsider);
    foreach ($this->nonMembers() as $who => $account) {
      [$status, $body] = $this->get($this->path('items', 'secret_node'), $account);
      $this->assertSame(404, $status, $who);
      $this->assertStringNotContainsString('SECRET', json_encode($body), $who);
      $this->assertSame($this->errorOf($missing), $this->errorOf($body), $who);
    }
    // Other entity types' UUIDs aren't items.
    [$status] = $this->get($this->path('items', 'open_media'), $this->member);
    $this->assertSame(404, $status);
    [$status] = $this->get('/jsonapi/mukurtu/v1/items/not-a-uuid', $this->member);
    $this->assertSame(404, $status);
  }

  /**
   * The collections route serves only collections.
   */
  public function testCollection(): void {
    [$status, $body] = $this->get('/jsonapi/mukurtu/v1/collections/' . $this->collection->uuid(), $this->outsider);
    $this->assertSame(200, $status, json_encode($body));
    $this->assertSame('Open collection', $body['data']['attributes']['title']);
    $this->assertSame('collection', $body['data']['attributes']['bundle']);

    [$status] = $this->get($this->path('collections', 'open_node'), $this->member);
    $this->assertSame(404, $status);
    [$status, $body] = $this->get($this->path('collections', 'secret_collection'), $this->outsider);
    $this->assertSame(404, $status);
    $this->assertStringNotContainsString('SECRET', json_encode($body));
    [$status] = $this->get($this->path('collections', 'secret_collection') . '/items', $this->outsider);
    $this->assertSame(404, $status);
  }

  /**
   * A collection lists only the items the person can view, in order.
   */
  public function testCollectionItems(): void {
    $path = '/jsonapi/mukurtu/v1/collections/' . $this->collection->uuid() . '/items';
    $titles = ['Public node', 'Public node with restricted media', 'Child collection'];

    foreach ($this->nonMembers() as $who => $account) {
      [$status, $body] = $this->get($path, $account);
      $this->assertSame(200, $status, $who);
      $this->assertSame($titles, array_column(array_column($body['data'], 'attributes'), 'title'), $who);
      $this->assertSame(3, $body['meta']['count'], $who);
      $this->assertStringNotContainsString('SECRET', json_encode($body), $who);
    }

    [, $body] = $this->get($path, $this->member);
    $this->assertSame(
      ['SECRET node', ...$titles],
      array_column(array_column($body['data'], 'attributes'), 'title'),
    );
    $this->assertSame(4, $body['meta']['count']);
  }

  /**
   * Summaries carry the item's summary text and representative media.
   */
  public function testSummaries(): void {
    $path = '/jsonapi/mukurtu/v1/collections/' . $this->collection->uuid() . '/items';
    [, $body] = $this->get($path, $this->outsider);
    $summaries = array_column($body['data'], 'attributes', 'id');
    $this->assertSame('mukurtu--item_summary', $body['data'][0]['type']);

    // The first media item the person can view, skipping the restricted one.
    $mixed = $summaries[$this->fixtures['mixed_node']->uuid()];
    $this->assertSame($this->fixtures['open_media']->uuid(), $mixed['media']['id']);
    $this->assertSame(
      ['bundle', 'title', 'langcode', 'summary', 'media'],
      array_keys($mixed),
    );
    $this->assertNull($mixed['summary']);
    $this->assertNull($summaries[$this->fixtures['open_node']->uuid()]['media']);
    $this->assertSame('Baskets from the coast.', end($summaries)['summary']);

    [, $body] = $this->get($path, $this->member);
    $summaries = array_column($body['data'], 'attributes', 'id');
    $this->assertSame(
      $this->fixtures['secret_media']->uuid(),
      $summaries[$this->fixtures['mixed_node']->uuid()]['media']['id'],
    );
  }

  /**
   * A summary's media carries the warnings the website's teasers show.
   */
  public function testSummaryContentWarnings(): void {
    $tag = Term::create(['vid' => 'keywords', 'name' => 'Ceremony']);
    $tag->save();
    $media = Media::load($this->fixtures['open_media']->id());
    $media->set('field_media_tags', [$tag])->save();
    $settings = $this->config('mukurtu_content_warnings.settings')
      ->set('taxonomy_warnings', [['term' => $tag->id(), 'warning' => 'Shows a ceremony.']]);
    $path = '/jsonapi/mukurtu/v1/collections/' . $this->collection->uuid() . '/items';
    $mixed = $this->fixtures['mixed_node']->uuid();

    $settings->set('warning_view_modes', ['teaser_featured'])->save();
    [, $body, $response] = $this->get($path, $this->outsider);
    $summaries = array_column($body['data'], 'attributes', 'id');
    $this->assertSame(['Shows a ceremony.'], $summaries[$mixed]['media']['content_warnings']);
    // Warning text is configuration, in the interface language.
    $this->assertContains('languages:language_interface', $response->getCacheableMetadata()->getCacheContexts());

    // Not where the site shows no warnings for teasers.
    $settings->set('warning_view_modes', ['full'])->save();
    [, $body] = $this->get($path, $this->outsider);
    $summaries = array_column($body['data'], 'attributes', 'id');
    $this->assertSame([], $summaries[$mixed]['media']['content_warnings']);
  }

  /**
   * Item documents vary by interface language, for their labels.
   */
  public function testDocumentVariesByInterfaceLanguage(): void {
    [, , $response] = $this->get($this->path('items', 'open_node'), $this->outsider);
    $contexts = $response->getCacheableMetadata()->getCacheContexts();
    $this->assertContains('languages:language_interface', $contexts);
    $this->assertContains('languages:language_content', $contexts);
  }

  /**
   * Pages and their links count only what the person can view.
   */
  public function testPaging(): void {
    $path = '/jsonapi/mukurtu/v1/collections/' . $this->collection->uuid() . '/items';
    [$status, $body] = $this->get("$path?page[offset]=1&page[limit]=1", new AnonymousUserSession());
    $this->assertSame(200, $status, json_encode($body));
    $this->assertSame(['Public node with restricted media'], array_column(array_column($body['data'], 'attributes'), 'title'));
    $this->assertSame(3, $body['meta']['count']);
    $this->assertStringContainsString('page%5Boffset%5D=2', $body['links']['next']['href']);
    $this->assertStringContainsString('page%5Boffset%5D=0', $body['links']['prev']['href']);

    [, $body] = $this->get("$path?page[offset]=2&page[limit]=1", new AnonymousUserSession());
    $this->assertArrayNotHasKey('next', $body['links']);

    [$status] = $this->get("$path?page[limit]=0", $this->member);
    $this->assertSame(400, $status);
  }

  /**
   * Builds an endpoint path for a fixture.
   */
  private function path(string $endpoint, string $key): string {
    return "/jsonapi/mukurtu/v1/$endpoint/" . $this->fixtures[$key]->uuid();
  }

  /**
   * Gets the parts of an error that say what went wrong, without links.
   */
  private function errorOf(array $body): array {
    $error = $body['errors'][0] ?? [];
    return array_intersect_key($error, ['status' => TRUE, 'title' => TRUE, 'detail' => TRUE]);
  }

}
