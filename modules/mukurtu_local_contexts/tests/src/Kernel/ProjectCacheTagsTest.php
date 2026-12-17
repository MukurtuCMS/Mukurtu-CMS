<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_local_contexts\Kernel;

use Drupal\mukurtu_local_contexts\Controller\ProjectDirectoryController;
use Drupal\mukurtu_local_contexts\LocalContextsProject;
use Drupal\mukurtu_protocol\Entity\Community;
use Drupal\node\Entity\Node;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that cached pages update when Local Contexts project data changes.
 *
 * Projects, labels and notices live in the module's own tables, not in
 * entities, so no entity cache tag covers them. Pages that showed them
 * stayed stale until a full cache clear (#2938).
 */
#[Group('mukurtu_local_contexts')]
class ProjectCacheTagsTest extends LocalContextsTestBase {

  /**
   * Caches a stand-in page tagged with the given tags.
   */
  protected function cachePage(array $tags, string $cid = 'page'): void {
    $this->container->get('cache.render')->set($cid, 'page', -1, $tags);
  }

  /**
   * Returns TRUE if the stand-in page is still cached.
   */
  protected function pageIsCached(string $cid = 'page'): bool {
    return $this->container->get('cache.render')->get($cid) !== FALSE;
  }

  /**
   * Sends every Hub request to the given responses.
   */
  protected function mockHub(array $responses): void {
    $client = new Client(['handler' => HandlerStack::create(new MockHandler($responses))]);
    $this->container->set('http_client', $client);
  }

  /**
   * Both formatters tag their output with each project shown.
   */
  public function testFormattersCarryProjectTags(): void {
    $this->seedSiteProject('project-a', 'Project A');
    $this->seedLabel('tk-1', 'project-a', 'TK Label', 'TK');

    $node = Node::create(['type' => static::TEST_BUNDLE, 'title' => 'Item']);
    $node->set('field_local_contexts_projects', ['project-a', 'project-not-fetched']);
    $node->set('field_local_contexts_labels_and_notices', ['project-a:tk-1:label']);
    $node->save();

    $build = $node->get('field_local_contexts_projects')->view(['type' => 'local_contexts_project']);
    $this->assertEqualsCanonicalizing(
      ['mukurtu_local_contexts_project:project-a', 'mukurtu_local_contexts_project:project-not-fetched'],
      array_values(array_intersect($build['#cache']['tags'], [
        'mukurtu_local_contexts_project:project-a',
        'mukurtu_local_contexts_project:project-not-fetched',
      ])),
      'The project formatter is tagged with every project, including one not fetched yet.'
    );

    $build = $node->get('field_local_contexts_labels_and_notices')->view(['type' => 'local_contexts_label_and_notice']);
    $this->assertContains('mukurtu_local_contexts_project:project-a', $build['#cache']['tags']);
  }

  /**
   * Refreshing a project from the Hub invalidates its tag.
   */
  public function testHubRefreshInvalidatesProject(): void {
    $this->seedSiteProject('project-a', 'Project A');
    $this->mockHub([
      new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'unique_id' => 'project-a',
        'title' => 'Project A, renamed',
        'project_privacy' => 'Public',
        'external_ids' => ['providers_id' => 'project-a'],
      ])),
      new Response(404, ['Content-Type' => 'application/json'], json_encode(['detail' => 'Not found.'])),
    ]);

    $this->cachePage(['mukurtu_local_contexts_project:project-a']);
    $this->assertTrue((new LocalContextsProject('project-a'))->fetchFromHub('key'));
    $this->assertFalse($this->pageIsCached(), 'A successful refresh invalidates the project.');

    // A failed refresh changes the project's status, which pages show too.
    $this->cachePage(['mukurtu_local_contexts_project:project-a']);
    $this->assertFalse((new LocalContextsProject('project-a'))->fetchFromHub('key'));
    $this->assertFalse($this->pageIsCached(), 'A failed refresh invalidates the project.');
  }

  /**
   * Adding or removing a supported project invalidates the lists.
   */
  public function testSupportedProjectChangesInvalidateLists(): void {
    $this->insertProjectRecord('project-a');
    $group = Node::create(['type' => static::TEST_BUNDLE, 'title' => 'Group']);
    $group->save();

    $changes = [
      'addSiteProject' => fn() => $this->manager->addSiteProject('project-a'),
      'addGroupProject' => fn() => $this->manager->addGroupProject($group, 'project-a'),
      'removeGroupProject' => fn() => $this->manager->removeGroupProject($group, 'project-a'),
      'removeSiteProject' => fn() => $this->manager->removeSiteProject('project-a'),
    ];
    $tags = [LocalContextsProject::LIST_CACHE_TAG, 'mukurtu_local_contexts_project:project-a'];
    foreach ($changes as $method => $change) {
      foreach ($tags as $tag) {
        $this->cachePage([$tag], $tag);
      }
      $change();
      foreach ($tags as $tag) {
        $this->assertFalse($this->pageIsCached($tag), "$method invalidates $tag.");
      }
    }
  }

  /**
   * Purging a project deleted from the Hub invalidates it and the lists.
   */
  public function testRemoveProjectInvalidates(): void {
    $this->seedSiteProject('project-a', 'Project A');
    $this->cachePage([LocalContextsProject::LIST_CACHE_TAG]);
    $this->manager->removeProject('project-a', TRUE);
    $this->assertFalse($this->pageIsCached());
  }

  /**
   * The directory pages are cacheable and tagged with what they show.
   */
  public function testDirectoriesAreCacheable(): void {
    $this->seedSiteProject('project-a', 'Project A');
    $community = Community::create(['name' => 'Community', 'status' => TRUE, 'user_id' => $this->currentUser->id()]);
    $community->save();
    $this->manager->addGroupProject($community, 'project-a');

    $controller = ProjectDirectoryController::create($this->container);
    $builds = [
      'site' => $controller->siteDirectory(),
      'community' => $controller->communityDirectory($community),
    ];
    foreach ($builds as $name => $build) {
      $this->assertNotSame(0, $build['#cache']['max-age'] ?? -1, "The $name directory is cacheable.");
      foreach ([
        LocalContextsProject::LIST_CACHE_TAG,
        'mukurtu_local_contexts_project:project-a',
        'config:mukurtu_local_contexts.settings',
      ] as $tag) {
        $this->assertContains($tag, $build['#cache']['tags'], "The $name directory has $tag.");
      }
    }
    $this->assertContains('community:' . $community->id(), $builds['community']['#cache']['tags']);
  }

}
