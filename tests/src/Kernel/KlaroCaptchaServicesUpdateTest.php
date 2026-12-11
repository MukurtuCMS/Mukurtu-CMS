<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu\Kernel;

use Drupal\captcha\Entity\CaptchaPoint;
use Drupal\KernelTests\KernelTestBase;
use Drupal\klaro\KlaroAppInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests mukurtu_update_40043().
 *
 * Klaro blocks external scripts that no enabled Klaro service claims. With no
 * service for Turnstile, and Klaro's reCAPTCHA service disabled, neither
 * widget loaded, so every submission of a form using them failed the
 * CAPTCHA. The hook adds a required Turnstile service, makes the reCAPTCHA
 * one required, and enables each only if the site uses its CAPTCHA.
 */
#[Group('mukurtu')]
class KlaroCaptchaServicesUpdateTest extends KernelTestBase {

  /**
   * The script URL the turnstile module attaches.
   */
  protected const TURNSTILE_SRC = 'https://challenges.cloudflare.com/turnstile/v0/api.js?onload=onloadTurnstileCallback&render=explicit';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'klaro',
    'captcha',
    'mukurtu_bot_protection',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['klaro', 'captcha']);
    require_once $this->root . '/' . \Drupal::service('extension.list.profile')->getPath('mukurtu') . '/mukurtu.install';
  }

  /**
   * Loads a Klaro service, bypassing the static cache.
   */
  protected function loadApp(string $id): ?KlaroAppInterface {
    $storage = \Drupal::entityTypeManager()->getStorage('klaro_app');
    $storage->resetCache([$id]);
    return $storage->load($id);
  }

  /**
   * Puts the given challenge on the login form.
   */
  protected function useChallenge(string $challenge): void {
    $this->config('captcha.settings')->set('default_challenge', $challenge)->save();
    CaptchaPoint::load('user_login_form')->setStatus(TRUE)->save();
  }

  /**
   * The hook adds Turnstile and makes reCAPTCHA required, both disabled.
   */
  public function testAddsRequiredCaptchaServices(): void {
    $this->assertNull($this->loadApp('cloudflare_turnstile'));
    $this->assertFalse((bool) $this->loadApp('google_recaptcha')->get('required'));

    $message = mukurtu_update_40043();

    $this->assertNotEmpty($message);
    foreach (['cloudflare_turnstile', 'google_recaptcha'] as $id) {
      $app = $this->loadApp($id);
      $this->assertFalse($app->status(), "$id is disabled while its CAPTCHA is unused.");
      $this->assertTrue((bool) $app->get('required'), "$id is required.");
      $this->assertSame(['security'], $app->get('purposes'), "$id is a Security service.");
    }
  }

  /**
   * The service for the CAPTCHA the site uses is enabled.
   */
  public function testEnablesTheServiceInUse(): void {
    $this->useChallenge('turnstile/Turnstile');

    mukurtu_update_40043();

    $this->assertTrue($this->loadApp('cloudflare_turnstile')->status());
    $this->assertFalse($this->loadApp('google_recaptcha')->status());
  }

  /**
   * Without the update, Klaro blocks the Turnstile script as unknown.
   *
   * The Klaro helper caches its services, so each test uses it only once.
   */
  public function testTurnstileScriptBlockedBeforeUpdate(): void {
    $this->config('klaro.settings')->set('block_unknown', TRUE)->save();
    $this->useChallenge('turnstile/Turnstile');

    $this->assertSame('unknown_app', \Drupal::service('klaro.helper')->matchKlaroApp(self::TURNSTILE_SRC)->id());
  }

  /**
   * After the update, Klaro claims the Turnstile script for the new service.
   */
  public function testTurnstileScriptClaimedAfterUpdate(): void {
    $this->config('klaro.settings')->set('block_unknown', TRUE)->save();
    $this->useChallenge('turnstile/Turnstile');

    mukurtu_update_40043();

    $this->assertSame('cloudflare_turnstile', \Drupal::service('klaro.helper')->matchKlaroApp(self::TURNSTILE_SRC)->id());
  }

  /**
   * A reCAPTCHA service a site set up itself stays optional.
   */
  public function testLeavesConfiguredRecaptchaOptional(): void {
    $this->loadApp('google_recaptcha')->setStatus(TRUE)->save();

    mukurtu_update_40043();

    $this->assertFalse((bool) $this->loadApp('google_recaptcha')->get('required'));
  }

  /**
   * Running twice is a no-op the second time.
   */
  public function testSecondRunChangesNothing(): void {
    $this->useChallenge('recaptcha/reCAPTCHA');
    mukurtu_update_40043();

    $this->assertNull(mukurtu_update_40043());
  }

}
