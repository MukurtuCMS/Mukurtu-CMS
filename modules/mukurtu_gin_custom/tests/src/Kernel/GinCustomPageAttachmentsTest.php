<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_gin_custom\Kernel;

use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Route;

/**
 * Tests where mukurtu_gin_custom_page_attachments() attaches the library.
 *
 * The library (about 145 KB of admin-theme CSS and JavaScript) used to load
 * on every page, including pages anonymous visitors see.
 *
 * @see mukurtu_gin_custom_page_attachments()
 */
#[Group('mukurtu_gin_custom')]
class GinCustomPageAttachmentsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'image',
    'media',
    'mukurtu_gin_custom',
  ];

  /**
   * Runs the hook as the given account on the given route.
   */
  protected function attachments(AccountInterface $account, string $route_name): array {
    $request = Request::create('/test');
    $request->attributes->set(RouteObjectInterface::ROUTE_NAME, $route_name);
    $request->attributes->set(RouteObjectInterface::ROUTE_OBJECT, new Route('/test'));
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
    $this->container->get('current_route_match')->resetRouteMatch();
    $this->container->get('current_user')->setAccount($account);

    $attachments = [];
    mukurtu_gin_custom_page_attachments($attachments);
    return $attachments;
  }

  /**
   * Builds a mock authenticated account.
   */
  protected function authenticatedAccount(): AccountInterface {
    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn(2);
    $account->method('isAnonymous')->willReturn(FALSE);
    $account->method('isAuthenticated')->willReturn(TRUE);
    $account->method('hasPermission')->willReturn(FALSE);
    return $account;
  }

  /**
   * Routes and whether an anonymous visitor gets the library there.
   */
  public static function anonymousRouteProvider(): array {
    return [
      'front page' => ['view.mukurtu_landing_page.page_1', FALSE],
      'node page' => ['entity.node.canonical', FALSE],
      'login form' => ['user.login', FALSE],
      'public submission form' => ['mukurtu_submissions.submit', TRUE],
      'submission entity browser' => ['entity_browser.mukurtu_content_browser', TRUE],
    ];
  }

  /**
   * Anonymous visitors get the library only in the public submission flow.
   */
  #[DataProvider('anonymousRouteProvider')]
  public function testAnonymous(string $route_name, bool $expected): void {
    $attachments = $this->attachments(new AnonymousUserSession(), $route_name);
    $libraries = $attachments['#attached']['library'] ?? [];

    $this->assertSame($expected, in_array('mukurtu_gin_custom/mukurtu-gin-custom', $libraries, TRUE));
    $this->assertSame($expected, isset($attachments['#attached']['drupalSettings']['mukurtu']['mediaEditUrl']));
    $this->assertContains('user.roles:authenticated', $attachments['#cache']['contexts']);
    $this->assertContains('route.name', $attachments['#cache']['contexts']);
  }

  /**
   * Logged-in users get the library on every page.
   */
  public function testAuthenticated(): void {
    $attachments = $this->attachments($this->authenticatedAccount(), 'entity.node.canonical');

    $this->assertContains('mukurtu_gin_custom/mukurtu-gin-custom', $attachments['#attached']['library']);
    $this->assertArrayHasKey('mediaEditUrl', $attachments['#attached']['drupalSettings']['mukurtu']);
  }

}
