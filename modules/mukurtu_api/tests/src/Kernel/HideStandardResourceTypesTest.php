<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_api\Kernel;

use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests that core JSON:API exposes no standard resource (#2899).
 */
#[Group('mukurtu_api')]
final class HideStandardResourceTypesTest extends ProtocolFixturesKernelTestBase {

  /**
   * Every standard resource type is internal, so it has no route.
   */
  public function testStandardResourceTypesAreHidden(): void {
    $resource_types = $this->container->get('jsonapi.resource_type.repository')->all();
    $this->assertNotEmpty($resource_types);
    $public = array_filter($resource_types, fn ($type) => !$type->isInternal());
    $this->assertSame([], array_map(fn ($type) => $type->getTypeName(), $public));

    $this->container->get('current_user')->setAccount($this->member);
    $request = Request::create('/jsonapi/node/thing/' . $this->fixtures['open_node']->uuid());
    $request->headers->set('Accept', 'application/vnd.api+json');
    $response = $this->container->get('http_kernel')->handle($request);
    $this->assertSame(404, $response->getStatusCode());
    $this->assertStringNotContainsString('Public node', (string) $response->getContent());
  }

}
