<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;
use Drupal\mukurtu_api\Device\Devices;
use Drupal\mukurtu_api\Device\ReuseDetectingRefreshTokenRepository;
use Drupal\mukurtu_api\Device\SignInSetup;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Adds the services that use Simple OAuth, once it's installed.
 *
 * Simple OAuth is a dependency, but a site that already had this module on
 * builds its container before the dependency is installed. Services naming
 * Simple OAuth's classes or services would break that container.
 */
final class MukurtuApiServiceProvider extends ServiceProviderBase {

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    if (!isset($container->getParameter('container.modules')['simple_oauth'])) {
      return;
    }
    $container->register(SignInSetup::class, SignInSetup::class)
      ->setAutowired(TRUE)
      ->setArgument('$keyGenerator', new Reference('simple_oauth.key.generator'));
    // Signs out a device whose rotated refresh token is used again.
    $container->register(ReuseDetectingRefreshTokenRepository::class, ReuseDetectingRefreshTokenRepository::class)
      ->setDecoratedService('simple_oauth.repositories.refresh_token')
      ->setArgument('$inner', new Reference(ReuseDetectingRefreshTokenRepository::class . '.inner'))
      ->setArgument('$devices', new Reference(Devices::class));
  }

}
