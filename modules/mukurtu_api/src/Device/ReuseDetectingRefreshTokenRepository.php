<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Device;

use Drupal\simple_oauth\Repositories\OptionalRefreshTokenRepositoryInterface;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;

/**
 * Signs out a device whose old refresh token comes back.
 *
 * Refresh tokens rotate: each works once. When one is used again, either the
 * app retried after losing a response, or someone else holds a copy. Either
 * way the device's tokens can no longer be trusted, so its whole token
 * family is revoked and the person signs in again.
 */
final class ReuseDetectingRefreshTokenRepository implements OptionalRefreshTokenRepositoryInterface {

  /**
   * Constructs the repository.
   */
  public function __construct(
    private readonly OptionalRefreshTokenRepositoryInterface $inner,
    private readonly Devices $devices,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getNewRefreshToken(): ?RefreshTokenEntityInterface {
    return $this->inner->getNewRefreshToken();
  }

  /**
   * {@inheritdoc}
   */
  public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void {
    $this->inner->persistNewRefreshToken($refreshTokenEntity);
  }

  /**
   * {@inheritdoc}
   */
  public function revokeRefreshToken($tokenId): void {
    $this->inner->revokeRefreshToken($tokenId);
  }

  /**
   * {@inheritdoc}
   */
  public function isRefreshTokenRevoked($tokenId): bool {
    $revoked = $this->inner->isRefreshTokenRevoked($tokenId);
    if ($revoked) {
      $this->devices->refreshTokenReused((string) $tokenId);
    }
    return $revoked;
  }

  /**
   * {@inheritdoc}
   */
  public function disableRefreshToken(): void {
    $this->inner->disableRefreshToken();
  }

}
