<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Resource;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Http\Exception\CacheableAccessDeniedHttpException;
use Drupal\Core\Http\Exception\CacheableNotFoundHttpException;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\jsonapi\JsonApiResource\LinkCollection;
use Drupal\jsonapi\JsonApiResource\ResourceObject;
use Drupal\jsonapi\JsonApiResource\ResourceObjectData;
use Drupal\jsonapi\ResourceResponse;
use Drupal\jsonapi\ResourceType\ResourceType;
use Drupal\jsonapi\ResourceType\ResourceTypeAttribute;
use Drupal\jsonapi_resources\Resource\ResourceBase;
use Drupal\mukurtu_api\Device\Devices;
use Drupal\mukurtu_api\Device\SignInSetup;
use Drupal\simple_oauth\Authentication\TokenAuthUserInterface;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;

/**
 * Lists a person's signed-in devices.
 *
 * Everyone can list their own devices. People with the "manage all mukurtu
 * mobile devices" permission can list anyone's, from a signed-in website
 * session: app tokens only carry the Authenticated role, so the permission
 * never applies through the app.
 *
 * @see \Drupal\mukurtu_api\Controller\DeviceSignOutController
 */
final class DevicesResource extends ResourceBase implements ContainerInjectionInterface {

  /**
   * Constructs the resource.
   */
  public function __construct(
    private readonly Devices $devices,
    private readonly EntityRepositoryInterface $entityRepository,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AccountProxyInterface $currentUser,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get(Devices::class),
      $container->get('entity.repository'),
      $container->get('entity_type.manager'),
      $container->get('current_user'),
    );
  }

  /**
   * Builds the response.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   */
  public function process(Request $request): ResourceResponse {
    $cacheability = (new CacheableMetadata())
      ->addCacheContexts(['user', 'url.query_args'])
      ->setCacheMaxAge(0);
    $filters = $request->query->all('filter');
    $uid = (int) $this->currentUser->id();
    if (isset($filters['user'])) {
      $user = is_string($filters['user'])
        ? $this->entityRepository->loadEntityByUuid('user', $filters['user'])
        : NULL;
      if ((int) $user?->id() !== $uid) {
        if (!$this->currentUser->hasPermission(SignInSetup::MANAGE_ALL)) {
          throw new CacheableAccessDeniedHttpException($cacheability);
        }
        if (!$user instanceof UserInterface) {
          throw new CacheableNotFoundHttpException($cacheability);
        }
        $uid = (int) $user->id();
      }
    }

    $account = $this->currentUser->getAccount();
    $current = $account instanceof TokenAuthUserInterface
      ? $account->getToken()->get(Devices::FIELD)->value
      : NULL;
    $objects = [];
    foreach ($this->devices->forUser($uid) as $device) {
      $objects[] = new ResourceObject(
        $cacheability,
        static::deviceType(),
        $device['id'],
        NULL,
        [
          'name' => $device['name'],
          'app' => $this->appName($device['consumer']),
          'signed_in' => date(DATE_RFC3339, $device['created']),
          'last_used' => date(DATE_RFC3339, $device['last_used']),
          'current' => $device['id'] === $current,
        ],
        new LinkCollection([]),
      );
    }
    $response = $this->createJsonapiResponse(new ResourceObjectData($objects), $request);
    if ($response instanceof CacheableResponseInterface) {
      $response->addCacheableDependency($cacheability);
    }
    return $response;
  }

  /**
   * Gets the name of the app a device signed in with.
   */
  private function appName(int $consumer): ?string {
    $entity = $this->entityTypeManager->getStorage('consumer')->load($consumer);
    return $entity === NULL ? NULL : (string) $this->entityRepository->getTranslationFromContext($entity)->label();
  }

  /**
   * {@inheritdoc}
   */
  public function getRouteResourceTypes(Route $route, string $route_name): array {
    return [static::deviceType()];
  }

  /**
   * The resource type for devices.
   */
  private static function deviceType(): ResourceType {
    $fields = [];
    foreach (['name', 'app', 'signed_in', 'last_used', 'current'] as $attribute) {
      $fields[$attribute] = new ResourceTypeAttribute($attribute);
    }
    // Not internal, locatable, not mutable, not versionable.
    $type = new ResourceType('mukurtu', 'device', NULL, FALSE, TRUE, FALSE, FALSE, $fields);
    $type->setRelatableResourceTypes([]);
    return $type;
  }

}
