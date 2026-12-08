<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\klaro\KlaroAppInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests mukurtu_update_40043().
 *
 * Klaro blocks external scripts that no enabled Klaro service claims. With no
 * service for Turnstile, and Klaro's reCAPTCHA service disabled, neither
 * widget loaded, so every submission of a form using them failed the
 * CAPTCHA. The hook adds a required Turnstile service and enables the
 * reCAPTCHA one, without overruling a site that already set reCAPTCHA up.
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
  protected static $modules = ['system', 'user', 'klaro'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['klaro']);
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
   * The hook adds Turnstile and enables reCAPTCHA as required services.
   */
  public function testAddsRequiredCaptchaServices(): void {
    $this->assertNull($this->loadApp('cloudflare_turnstile'));
    $this->assertFalse($this->loadApp('google_recaptcha')->status());

    $message = mukurtu_update_40043();

    $this->assertNotEmpty($message);
    foreach (['cloudflare_turnstile', 'google_recaptcha'] as $id) {
      $app = $this->loadApp($id);
      $this->assertTrue($app->status(), "$id is enabled.");
      $this->assertTrue((bool) $app->get('required'), "$id is required.");
      $this->assertSame(['security'], $app->get('purposes'), "$id is a Security service.");
    }
  }

  /**
   * Without the update, Klaro blocks the Turnstile script as unknown.
   *
   * The Klaro helper caches its services, so each test uses it only once.
   */
  public function testTurnstileScriptBlockedBeforeUpdate(): void {
    $this->config('klaro.settings')->set('block_unknown', TRUE)->save();

    $this->assertSame('unknown_app', \Drupal::service('klaro.helper')->matchKlaroApp(self::TURNSTILE_SRC)->id());
  }

  /**
   * After the update, Klaro claims the Turnstile script for the new service.
   */
  public function testTurnstileScriptClaimedAfterUpdate(): void {
    $this->config('klaro.settings')->set('block_unknown', TRUE)->save();

    mukurtu_update_40043();

    $this->assertSame('cloudflare_turnstile', \Drupal::service('klaro.helper')->matchKlaroApp(self::TURNSTILE_SRC)->id());
  }

  /**
   * A reCAPTCHA service a site already enabled keeps its settings.
   */
  public function testLeavesEnabledRecaptchaAlone(): void {
    $this->loadApp('google_recaptcha')->setStatus(TRUE)->set('required', FALSE)->save();

    mukurtu_update_40043();

    $this->assertFalse((bool) $this->loadApp('google_recaptcha')->get('required'));
  }

  /**
   * Running twice is a no-op the second time.
   */
  public function testSecondRunChangesNothing(): void {
    mukurtu_update_40043();

    $this->assertNull(mukurtu_update_40043());
  }

}
