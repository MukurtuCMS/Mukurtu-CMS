<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Device;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\simple_oauth\Service\KeyGeneratorService;
use Drupal\user\RoleInterface;

/**
 * Sets a site up for Mukurtu Mobile sign-in when the API is turned on.
 */
final class SignInSetup {

  /**
   * The shared Mukurtu Mobile app's client ID.
   */
  public const CLIENT_ID = 'mukurtu_mobile';

  /**
   * The scope the app asks for, which acts as the person.
   */
  public const SCOPE = 'mukurtu_mobile';

  /**
   * Where generated keys go.
   */
  public const KEY_DIRECTORY = 'private://simple_oauth';

  /**
   * Simple OAuth's permission to sign in to an app.
   */
  public const SIGN_IN = 'grant simple_oauth codes';

  /**
   * The permission to manage everyone's devices.
   */
  public const MANAGE_ALL = 'manage all mukurtu mobile devices';

  /**
   * Constructs a SignInSetup.
   */
  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly FileSystemInterface $fileSystem,
    private readonly StreamWrapperManagerInterface $streamWrapperManager,
    private readonly KeyGeneratorService $keyGenerator,
  ) {}

  /**
   * Runs every setup step.
   */
  public function setUp(): void {
    $this->ensureKeys();
    $this->ensureConsumer();
    $this->grantPermissions();
  }

  /**
   * Generates a key pair in private files, unless keys are already set.
   *
   * Simple OAuth won't issue tokens without keys. A host that keeps its own
   * keys elsewhere can point Simple OAuth at them instead.
   */
  public function ensureKeys(): void {
    $settings = $this->configFactory->getEditable('simple_oauth.settings');
    $public = (string) $settings->get('public_key');
    $private = (string) $settings->get('private_key');
    if ($public !== '' && $private !== '' && is_file($this->path($public)) && is_file($this->path($private))) {
      return;
    }
    if (!$this->streamWrapperManager->isValidScheme('private')) {
      return;
    }
    $directory = self::KEY_DIRECTORY;
    if (!$this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS)) {
      return;
    }
    $this->keyGenerator->generateKeys($directory);
    $settings
      ->set('public_key', "$directory/public.key")
      ->set('private_key', "$directory/private.key")
      ->save();
  }

  /**
   * Creates the shared Mukurtu Mobile app's consumer, unless it exists.
   */
  public function ensureConsumer(): void {
    $storage = $this->entityTypeManager->getStorage('consumer');
    if ($storage->loadByProperties(['client_id' => self::CLIENT_ID])) {
      return;
    }
    $storage->create([
      'label' => 'Mukurtu Mobile',
      'client_id' => self::CLIENT_ID,
      'confidential' => FALSE,
      'pkce' => TRUE,
      'grant_types' => ['authorization_code', 'refresh_token'],
      'redirect' => ['org.mukurtucms.mobile://oauth/callback'],
      'scopes' => [['scope_id' => self::SCOPE]],
      'automatic_authorization' => TRUE,
      'access_token_expiration' => 300,
      'refresh_token_expiration' => 30 * 24 * 60 * 60,
    ])->save();
  }

  /**
   * Lets everyone sign in to the app, and Mukurtu Managers manage devices.
   *
   * Simple OAuth only gives sign-in codes to people with "grant simple_oauth
   * codes", so every account needs it to use the app.
   */
  public function grantPermissions(): void {
    $grants = [
      RoleInterface::AUTHENTICATED_ID => self::SIGN_IN,
      'mukurtu_manager' => self::MANAGE_ALL,
    ];
    $storage = $this->entityTypeManager->getStorage('user_role');
    foreach ($grants as $role_id => $permission) {
      $role = $storage->load($role_id);
      if ($role instanceof RoleInterface && !$role->hasPermission($permission)) {
        $role->grantPermission($permission)->save();
      }
    }
  }

  /**
   * Gets a key setting's file path.
   */
  private function path(string $uri): string {
    return $this->fileSystem->realpath($uri) ?: $uri;
  }

}
