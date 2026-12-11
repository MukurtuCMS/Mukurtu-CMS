<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_local_contexts\Kernel;

use Drupal\mukurtu_local_contexts\LocalContextsProject;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\RequestInterface;

/**
 * Tests the cron sync of Local Contexts projects.
 *
 * A project that failed to sync used to crash cron: the failure branch
 * called project methods on the plain row from getAllProjects(). The
 * projects after it never synced, and projects deleted from the Hub were
 * never purged.
 */
#[Group('mukurtu_local_contexts')]
class CronSyncTest extends LocalContextsTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->config('mukurtu_local_contexts.settings')
      ->set('deleted_project_grace_period', 100)
      ->set('deleted_project_min_consecutive_failures', 3)
      ->save();
  }

  /**
   * Answers Hub requests: 404 for 'deleted-project', the project otherwise.
   */
  protected function mockHub(): void {
    $handler = function (RequestInterface $request) {
      if (str_contains($request->getUri()->getPath(), 'deleted-project')) {
        return Create::promiseFor(new Response(404, ['Content-Type' => 'application/json'], json_encode(['detail' => 'Not found.'])));
      }
      return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'unique_id' => 'live-project',
        'title' => 'Live project, renamed',
        'project_privacy' => 'Public',
        'external_ids' => ['providers_id' => 'live-project'],
      ])));
    };
    $this->container->set('http_client', new Client(['handler' => HandlerStack::create($handler)]));
  }

  /**
   * A failed sync is handled, and the projects after it still sync.
   */
  public function testFailedSyncDoesNotStopCron(): void {
    $now = \Drupal::time()->getRequestTime();
    // Synced in title order, so the failing project comes first. It has
    // been missing from the Hub long enough to count as deleted.
    $this->seedSiteProject('deleted-project', 'A deleted project', LocalContextsProject::STATUS_NOT_FOUND, FALSE, $now - 200, 3);
    $this->seedSiteProject('live-project', 'B live project');
    $this->container->get('database')->update('mukurtu_local_contexts_supported_projects')
      ->fields(['api_key' => 'key'])
      ->execute();
    $this->mockHub();

    mukurtu_local_contexts_cron();

    $this->assertFalse((new LocalContextsProject('deleted-project'))->isValid(), 'The project deleted from the Hub is purged.');
    $this->assertSame('Live project, renamed', (new LocalContextsProject('live-project'))->getTitle(), 'The project after the failed one still syncs.');
  }

}
