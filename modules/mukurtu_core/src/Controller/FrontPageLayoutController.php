<?php

declare(strict_types=1);

namespace Drupal\mukurtu_core\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Path\PathValidatorInterface;
use Drupal\Core\Routing\RouteProviderInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Sends the dashboard "Landing Page" link to the front page's layout.
 *
 * The front page is whatever system.site:page.front is set to, which is
 * rarely node 1 on a migrated site and may be an alias or a non-node path.
 * Resolving it on each click keeps the link correct without a menu rebuild.
 */
class FrontPageLayoutController extends ControllerBase {

  public function __construct(
    protected PathValidatorInterface $pathValidator,
    protected RouteProviderInterface $routeProvider,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('path.validator'),
      $container->get('router.route_provider'),
    );
  }

  /**
   * Allows access when the user can reach the resolved target.
   */
  public function access(AccountInterface $account): AccessResultInterface {
    $cacheability = new CacheableMetadata();
    $url = $this->resolveTarget($account, $cacheability);
    $result = $url->access($account, TRUE);
    return AccessResult::allowedIf($result->isAllowed())
      ->addCacheableDependency($result)
      ->addCacheableDependency($cacheability);
  }

  /**
   * Redirects to the front page's layout, or to basic site settings.
   */
  public function redirectToLayout(): RedirectResponse {
    $url = $this->resolveTarget($this->currentUser(), new CacheableMetadata());
    return new RedirectResponse($url->toString());
  }

  /**
   * Works out where the Landing Page link should go for an account.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account following the link.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Collects the cache dependencies of the decision.
   *
   * @return \Drupal\Core\Url
   *   The front page node's Layout Builder page when it has one and the
   *   account can use it; otherwise the basic site settings form, where the
   *   front page is chosen.
   */
  public function resolveTarget(AccountInterface $account, CacheableMetadata $cacheability): Url {
    $config = $this->config('system.site');
    $cacheability->addCacheableDependency($config);
    $fallback = Url::fromRoute('system.site_information_settings');

    $front = (string) $config->get('page.front');
    $url = $front === '' ? FALSE : $this->pathValidator->getUrlIfValidWithoutAccessCheck($front);
    if (!$url || !$url->isRouted() || $url->getRouteName() !== 'entity.node.canonical') {
      return $fallback;
    }

    $node = $this->entityTypeManager()->getStorage('node')->load($url->getRouteParameters()['node'] ?? 0);
    if (!$node instanceof NodeInterface) {
      return $fallback;
    }
    $cacheability->addCacheableDependency($node);

    // The route only exists for bundles with layout overrides enabled.
    if (count($this->routeProvider->getRoutesByNames(['layout_builder.overrides.node.view'])) === 0) {
      return $fallback;
    }
    $layout = Url::fromRoute('layout_builder.overrides.node.view', ['node' => $node->id()]);
    $access = $layout->access($account, TRUE);
    $cacheability->addCacheableDependency($access);

    return $access->isAllowed() ? $layout : $fallback;
  }

}
