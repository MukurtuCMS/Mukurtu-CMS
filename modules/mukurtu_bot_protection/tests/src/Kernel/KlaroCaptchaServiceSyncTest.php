<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_bot_protection\Kernel;

use Drupal\captcha\Entity\CaptchaPoint;
use Drupal\Core\Config\FileStorage;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that a CAPTCHA's Klaro service is enabled only while it is in use.
 *
 * Klaro lists every enabled service in its consent dialog, so a required
 * reCAPTCHA service on a site that uses Turnstile would be listed for a
 * script the site never loads.
 *
 * @see \Drupal\mukurtu_bot_protection\EventSubscriber\KlaroCaptchaServiceSync
 */
#[Group('mukurtu_bot_protection')]
class KlaroCaptchaServiceSyncTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'captcha',
    'key',
    'klaro',
    'turnstile',
    'turnstile_protect',
    'mukurtu_bot_protection',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['captcha', 'klaro', 'turnstile', 'turnstile_protect']);
    // Replace Klaro's own reCAPTCHA service with the profile's, and add the
    // profile's Turnstile one, as a site install does.
    $profile_path = \Drupal::service('extension.list.profile')->getPath('mukurtu');
    $shipped = new FileStorage($profile_path . '/config/install');
    $storage = \Drupal::entityTypeManager()->getStorage('klaro_app');
    $storage->load('google_recaptcha')->delete();
    foreach (['cloudflare_turnstile', 'google_recaptcha'] as $id) {
      $storage->createFromStorageRecord($shipped->read("klaro.klaro_app.$id"))->enforceIsNew()->save();
    }
    $this->config('turnstile_protect.settings')->set('routes', [])->save();
  }

  /**
   * Returns whether each service is enabled.
   */
  protected function enabled(): array {
    $storage = \Drupal::entityTypeManager()->getStorage('klaro_app');
    $storage->resetCache();
    return [
      'turnstile' => $storage->load('cloudflare_turnstile')->status(),
      'recaptcha' => $storage->load('google_recaptcha')->status(),
    ];
  }

  /**
   * Sets the challenge the captcha module falls back to.
   */
  protected function setDefaultChallenge(string $challenge): void {
    $this->config('captcha.settings')->set('default_challenge', $challenge)->save();
  }

  /**
   * Enables or disables the login form's CAPTCHA point.
   */
  protected function setLoginPoint(bool $enabled, string $type = 'default'): void {
    // setCaptchaType() returns nothing, so this can't be one chain.
    $point = CaptchaPoint::load('user_login_form');
    $point->setCaptchaType($type);
    $point->setStatus($enabled)->save();
  }

  /**
   * The default challenge decides which service is enabled.
   */
  public function testDefaultChallengeEnablesItsService(): void {
    $this->setLoginPoint(TRUE);

    $this->setDefaultChallenge('turnstile/Turnstile');
    $this->assertSame(['turnstile' => TRUE, 'recaptcha' => FALSE], $this->enabled());

    $this->setDefaultChallenge('recaptcha/reCAPTCHA');
    $this->assertSame(['turnstile' => FALSE, 'recaptcha' => TRUE], $this->enabled());

    $this->setDefaultChallenge('altcha/ALTCHA');
    $this->assertSame(['turnstile' => FALSE, 'recaptcha' => FALSE], $this->enabled());
  }

  /**
   * Disabling the CAPTCHA points disables the service.
   */
  public function testDisabledPointsDoNotCount(): void {
    $this->setDefaultChallenge('turnstile/Turnstile');
    $this->setLoginPoint(TRUE);
    $this->assertTrue($this->enabled()['turnstile']);

    $this->setLoginPoint(FALSE);
    $this->assertFalse($this->enabled()['turnstile']);
  }

  /**
   * A point's own challenge counts, and deleting the point stops it counting.
   */
  public function testPointWithItsOwnChallenge(): void {
    $this->setDefaultChallenge('altcha/ALTCHA');
    $this->setLoginPoint(TRUE, 'recaptcha/reCAPTCHA');
    $this->assertTrue($this->enabled()['recaptcha']);

    CaptchaPoint::load('user_login_form')->delete();
    $this->assertFalse($this->enabled()['recaptcha']);
  }

  /**
   * Turnstile Protect routes use Turnstile without any CAPTCHA point.
   */
  public function testProtectedRoutesEnableTurnstile(): void {
    $this->config('turnstile_protect.settings')->set('routes', ['user.register'])->save();

    $this->assertTrue($this->enabled()['turnstile']);
  }

  /**
   * A config import keeps the services' imported state.
   */
  public function testConfigImportIsLeftAlone(): void {
    $this->setLoginPoint(TRUE);
    $installer = \Drupal::service('config.installer');
    $installer->setSyncing(TRUE);
    $this->setDefaultChallenge('turnstile/Turnstile');
    $installer->setSyncing(FALSE);

    $this->assertFalse($this->enabled()['turnstile']);
  }

}
