<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Controller;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\mukurtu_api\Device\Devices;
use Drupal\mukurtu_api\Device\SignInSetup;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs a device out of Mukurtu Mobile.
 *
 * A plain route rather than a JSON:API resource: JSON:API's read-only mode
 * refuses every write to a JSON:API route, and this is the app's only write.
 */
final class DeviceSignOutController implements ContainerInjectionInterface {

  /**
   * Constructs the controller.
   */
  public function __construct(
    private readonly Devices $devices,
    private readonly AccountProxyInterface $currentUser,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get(Devices::class),
      $container->get('current_user'),
    );
  }

  /**
   * Signs the device out.
   *
   * Someone else's device gets the same 404 as a missing one, unless the
   * person may manage everyone's devices.
   *
   * @param string $id
   *   The device ID.
   */
  public function signOut(string $id): Response {
    $device = $this->devices->load($id);
    $allowed = $device !== NULL
      && ($device['uid'] === (int) $this->currentUser->id() || $this->currentUser->hasPermission(SignInSetup::MANAGE_ALL));
    if (!$allowed) {
      return new Response('', 404);
    }
    $this->devices->revoke($id);
    return new Response('', 204);
  }

}
