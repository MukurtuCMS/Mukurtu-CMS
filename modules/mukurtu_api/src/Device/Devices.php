<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Device;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\simple_oauth\Entity\Oauth2TokenInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Keeps track of the devices signed in to the Mukurtu Mobile app.
 *
 * A device is a family of tokens: the pair issued when someone signs in,
 * then each pair that replaces it on refresh. Simple OAuth doesn't link a
 * refreshed pair to the one it replaced, so every token records its device.
 * A refresh happens in one locked request, in a fixed order: the old tokens
 * are revoked, then the new ones are saved. The device is carried from the
 * first to the second.
 */
final class Devices {

  /**
   * The table holding devices.
   */
  public const TABLE = 'mukurtu_api_device';

  /**
   * The token field holding the token's device.
   */
  public const FIELD = 'mukurtu_device';

  /**
   * The longest device name kept.
   */
  public const NAME_LENGTH = 100;

  /**
   * The request the carried device belongs to.
   */
  private ?Request $request = NULL;

  /**
   * The device carried within the current token request.
   */
  private ?string $carried = NULL;

  /**
   * Constructs a Devices service.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly RequestStack $requestStack,
    private readonly TimeInterface $time,
    private readonly UuidInterface $uuid,
  ) {}

  /**
   * Notes the device of a token being revoked, for its replacement.
   */
  public function tokenRevoked(Oauth2TokenInterface $token): void {
    $device = $token->get(self::FIELD)->value;
    if ($device !== NULL && $device !== '') {
      $this->carry($device);
    }
  }

  /**
   * Gives a new access or refresh token its device.
   *
   * Signing in starts a device; refreshing keeps the device of the tokens
   * it replaced. Other tokens, such as authorization codes, have none.
   */
  public function tokenCreated(Oauth2TokenInterface $token): void {
    if (!in_array($token->bundle(), ['access_token', 'refresh_token'], TRUE)) {
      return;
    }
    $uid = (int) $token->get('auth_user_id')->target_id;
    if ($uid === 0) {
      return;
    }
    $request = $this->requestStack->getCurrentRequest();
    $device = $this->carried();
    if ($device === NULL && $request?->request->get('grant_type') === 'authorization_code') {
      $device = $this->create($uid, (int) $token->get('client')->target_id, $this->nameFrom($request));
      $this->carry($device);
    }
    if ($device !== NULL) {
      $token->set(self::FIELD, $device);
      $this->database->update(self::TABLE)
        ->fields(['last_used' => $this->time->getRequestTime()])
        ->condition('id', $device)
        ->execute();
    }
  }

  /**
   * Gets a device.
   *
   * @return array{id: string, uid: int, consumer: int, name: ?string, created: int, last_used: int}|null
   *   The device, or NULL if there is none with that ID.
   */
  public function load(string $id): ?array {
    $row = $this->database->select(self::TABLE, 'd')
      ->fields('d')
      ->condition('id', $id)
      ->execute()
      ->fetchAssoc();
    return $row ? $this->cast($row) : NULL;
  }

  /**
   * Gets a person's signed-in devices, most recently used first.
   *
   * Only devices that still hold a token that hasn't expired or been revoked
   * are signed in.
   *
   * @return array<int, array{id: string, uid: int, consumer: int, name: ?string, created: int, last_used: int}>
   *   The devices.
   */
  public function forUser(int $uid): array {
    $live = $this->liveDevices($uid);
    if ($live === []) {
      return [];
    }
    $rows = $this->database->select(self::TABLE, 'd')
      ->fields('d')
      ->condition('uid', $uid)
      ->condition('id', $live, 'IN')
      ->orderBy('last_used', 'DESC')
      ->orderBy('id')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    return array_map($this->cast(...), $rows);
  }

  /**
   * Signs a device out: deletes its tokens and the device.
   */
  public function revoke(string $id): void {
    $storage = $this->entityTypeManager->getStorage('oauth2_token');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition(self::FIELD, $id)
      ->execute();
    if ($ids) {
      $storage->delete($storage->loadMultiple($ids));
    }
    $this->database->delete(self::TABLE)->condition('id', $id)->execute();
  }

  /**
   * Signs out the device of a refresh token that was used after rotation.
   *
   * A refresh token only works once. If it comes back, someone else may
   * hold a copy, so the whole device is signed out.
   *
   * @param string $value
   *   The refresh token's identifier.
   */
  public function refreshTokenReused(string $value): void {
    $tokens = $this->entityTypeManager->getStorage('oauth2_token')
      ->loadByProperties(['value' => $value, 'bundle' => 'refresh_token']);
    $token = reset($tokens);
    if ($token instanceof Oauth2TokenInterface && $token->isRevoked()) {
      $device = $token->get(self::FIELD)->value;
      if ($device !== NULL && $device !== '') {
        $this->revoke($device);
      }
    }
  }

  /**
   * Deletes devices that no longer hold a live token.
   */
  public function purge(): void {
    $live = $this->liveDevices();
    $query = $this->database->delete(self::TABLE);
    if ($live !== []) {
      $query->condition('id', $live, 'NOT IN');
    }
    $query->execute();
  }

  /**
   * Gets a device name from the token request.
   *
   * The app may send device_name when it signs in. Without it, the name is
   * a guess from the User-Agent, such as "iPhone, iOS 18.1".
   */
  public function nameFrom(Request $request): ?string {
    $name = $request->request->get('device_name');
    if (is_string($name)) {
      $name = trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $name));
      if ($name !== '') {
        return mb_substr($name, 0, self::NAME_LENGTH);
      }
    }
    return self::nameFromUserAgent((string) $request->headers->get('User-Agent', ''));
  }

  /**
   * Guesses a device name from a User-Agent.
   *
   * Only uses product names, so the name needs no translation.
   */
  public static function nameFromUserAgent(string $user_agent): ?string {
    if (preg_match('/\b(iPhone|iPad|iPod)\b.*?\bOS (\d+)[_.](\d+)/', $user_agent, $matches)) {
      return "$matches[1], iOS $matches[2].$matches[3]";
    }
    if (preg_match('/\bAndroid (\d+(?:\.\d+)?)/', $user_agent, $matches)) {
      return "Android $matches[1]";
    }
    return NULL;
  }

  /**
   * Starts a device.
   */
  private function create(int $uid, int $consumer, ?string $name): string {
    $id = $this->uuid->generate();
    $now = $this->time->getRequestTime();
    $this->database->insert(self::TABLE)
      ->fields([
        'id' => $id,
        'uid' => $uid,
        'consumer' => $consumer,
        'name' => $name,
        'created' => $now,
        'last_used' => $now,
      ])
      ->execute();
    return $id;
  }

  /**
   * Gets the devices that still hold a live token.
   *
   * @return string[]
   *   The device IDs.
   */
  private function liveDevices(?int $uid = NULL): array {
    $query = $this->entityTypeManager->getStorage('oauth2_token')
      ->getAggregateQuery()
      ->accessCheck(FALSE)
      ->condition('status', 1)
      ->condition('expire', $this->time->getRequestTime(), '>')
      ->exists(self::FIELD)
      ->groupBy(self::FIELD);
    if ($uid !== NULL) {
      $query->condition('auth_user_id', $uid);
    }
    return array_values(array_filter(array_column($query->execute(), self::FIELD)));
  }

  /**
   * Carries a device for the rest of the current request.
   */
  private function carry(string $device): void {
    $this->request = $this->requestStack->getCurrentRequest();
    $this->carried = $device;
  }

  /**
   * Gets the device carried in the current request, if any.
   */
  private function carried(): ?string {
    return $this->request !== NULL && $this->request === $this->requestStack->getCurrentRequest()
      ? $this->carried
      : NULL;
  }

  /**
   * Casts a device row's values.
   */
  private function cast(array $row): array {
    return [
      'id' => (string) $row['id'],
      'uid' => (int) $row['uid'],
      'consumer' => (int) $row['consumer'],
      'name' => $row['name'] === NULL ? NULL : (string) $row['name'],
      'created' => (int) $row['created'],
      'last_used' => (int) $row['last_used'],
    ];
  }

}
