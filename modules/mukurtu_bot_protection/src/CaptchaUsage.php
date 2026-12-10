<?php

declare(strict_types=1);

namespace Drupal\mukurtu_bot_protection;

use Drupal\captcha\Constants\CaptchaConstants;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Works out which CAPTCHA challenges the site actually uses.
 */
class CaptchaUsage {

  /**
   * The challenge identifier the captcha module uses for Turnstile.
   */
  public const TURNSTILE = 'turnstile/Turnstile';

  /**
   * The challenge identifier the captcha module uses for reCAPTCHA.
   */
  public const RECAPTCHA = 'recaptcha/reCAPTCHA';

  public function __construct(
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Whether an enabled CAPTCHA point, or a protected route, uses a challenge.
   *
   * A CAPTCHA point with no challenge of its own falls back to the default
   * challenge. CaptchaPoint::getCaptchaType() only resolves that fallback when
   * the type is unset, and points loaded from config store the literal
   * 'default' instead, so it is resolved here. Only enabled points count:
   * choosing "None" on the settings form disables the points but leaves the
   * default challenge as it was. Turnstile Protect challenges visitors on its
   * routes without any CAPTCHA point, so those routes count for Turnstile.
   *
   * @param string $challenge
   *   The challenge identifier, such as 'turnstile/Turnstile'.
   */
  public function inUse(string $challenge): bool {
    if ($this->entityTypeManager->hasDefinition('captcha_point')) {
      $default = $this->configFactory->get('captcha.settings')->get('default_challenge');
      $points = $this->entityTypeManager->getStorage('captcha_point')
        ->loadByProperties(['status' => TRUE]);
      foreach ($points as $point) {
        $type = $point->getCaptchaType();
        if ($type === NULL || $type === CaptchaConstants::CAPTCHA_TYPE_DEFAULT) {
          $type = $default;
        }
        if ($type === $challenge) {
          return TRUE;
        }
      }
    }

    return $challenge === self::TURNSTILE
      && !empty($this->configFactory->get('turnstile_protect.settings')->get('routes'));
  }

}
