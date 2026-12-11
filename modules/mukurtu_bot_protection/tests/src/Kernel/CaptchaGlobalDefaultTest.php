<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_bot_protection\Kernel;

use Drupal\captcha\Constants\CaptchaConstants;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests Mukurtu's site-wide CAPTCHA defaults.
 *
 * The captcha module's "Add CAPTCHA challenges on all forms" setting puts a
 * challenge on every form, not just the CAPTCHA points Mukurtu enables. It
 * must be off on new sites and is turned off on existing ones.
 *
 * Persistence must be "always add a challenge". With "skip once solved per
 * form instance", a solved challenge is hidden when the form fails for
 * another reason (such as a wrong password), and the next submission then
 * fails because its new challenge was never shown.
 */
#[Group('mukurtu_bot_protection')]
class CaptchaGlobalDefaultTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'captcha',
    'honeypot',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['captcha', 'honeypot']);
    $this->installSchema('captcha', ['captcha_sessions']);
    \Drupal::moduleHandler()->loadInclude('captcha', 'inc');
    require_once dirname(__DIR__, 3) . '/mukurtu_bot_protection.install';
  }

  /**
   * Sets the captcha module's "all forms" setting.
   */
  protected function setEnableGlobally(bool $enabled): void {
    $this->config('captcha.settings')->set('enable_globally', $enabled)->save();
  }

  /**
   * Returns the captcha module's "all forms" setting.
   */
  protected function getEnableGlobally(): bool {
    return (bool) $this->config('captcha.settings')->get('enable_globally');
  }

  /**
   * Installing the module turns the setting off.
   */
  public function testInstallDisablesGlobalCaptcha(): void {
    $this->setEnableGlobally(TRUE);

    mukurtu_bot_protection_install(FALSE);

    $this->assertFalse($this->getEnableGlobally());
    $this->assertSame('altcha/ALTCHA', $this->config('captcha.settings')->get('default_challenge'));
  }

  /**
   * The update hook turns the setting off and reports it.
   */
  public function testUpdateTurnsOffGlobalCaptcha(): void {
    $this->setEnableGlobally(TRUE);

    $message = mukurtu_bot_protection_update_40002();

    $this->assertFalse($this->getEnableGlobally());
    $this->assertNotEmpty((string) $message);
  }

  /**
   * The update hook is silent when the setting is already off.
   */
  public function testUpdateLeavesDisabledSettingAlone(): void {
    $this->setEnableGlobally(FALSE);

    $this->assertNull(mukurtu_bot_protection_update_40002());
    $this->assertFalse($this->getEnableGlobally());
  }

  /**
   * Sets the captcha module's persistence setting.
   */
  protected function setPersistence(int $persistence): void {
    $this->config('captcha.settings')->set('persistence', $persistence)->save();
  }

  /**
   * Returns the captcha module's persistence setting.
   */
  protected function getPersistence(): int {
    return (int) $this->config('captcha.settings')->get('persistence');
  }

  /**
   * Installing the module always shows a challenge.
   */
  public function testInstallSetsPersistenceToAlways(): void {
    $this->setPersistence(CaptchaConstants::CAPTCHA_PERSISTENCE_SKIP_ONCE_SUCCESSFUL_PER_FORM_INSTANCE);

    mukurtu_bot_protection_install(FALSE);

    $this->assertSame(CaptchaConstants::CAPTCHA_PERSISTENCE_SHOW_ALWAYS, $this->getPersistence());
  }

  /**
   * The update hook replaces "skip once solved per form instance".
   */
  public function testUpdateSetsPersistenceToAlways(): void {
    $this->setPersistence(CaptchaConstants::CAPTCHA_PERSISTENCE_SKIP_ONCE_SUCCESSFUL_PER_FORM_INSTANCE);

    $message = mukurtu_bot_protection_update_40003();

    $this->assertSame(CaptchaConstants::CAPTCHA_PERSISTENCE_SHOW_ALWAYS, $this->getPersistence());
    $this->assertNotEmpty((string) $message);
  }

  /**
   * The update hook leaves every other persistence setting alone.
   */
  #[DataProvider('otherPersistenceProvider')]
  public function testUpdateLeavesOtherPersistenceAlone(int $persistence): void {
    $this->setPersistence($persistence);

    $this->assertNull(mukurtu_bot_protection_update_40003());
    $this->assertSame($persistence, $this->getPersistence());
  }

  /**
   * Provides the persistence settings the update hook must not change.
   */
  public static function otherPersistenceProvider(): array {
    return [
      'always' => [CaptchaConstants::CAPTCHA_PERSISTENCE_SHOW_ALWAYS],
      'per form type' => [CaptchaConstants::CAPTCHA_PERSISTENCE_SKIP_ONCE_SUCCESSFUL_PER_FORM_TYPE],
      'site wide' => [CaptchaConstants::CAPTCHA_PERSISTENCE_SKIP_ONCE_SUCCESSFUL],
    ];
  }

  /**
   * A solved challenge stays on the form after a failed submission.
   *
   * The captcha module removes the challenge from a re-rendered form when
   * _captcha_required_for_user() returns FALSE for its solved session. That
   * must not happen with the persistence the module installs.
   */
  public function testSolvedChallengeStaysOnForm(): void {
    $csid = _captcha_generate_captcha_session('user_login_form', CaptchaConstants::CAPTCHA_STATUS_SOLVED);

    $this->setPersistence(CaptchaConstants::CAPTCHA_PERSISTENCE_SKIP_ONCE_SUCCESSFUL_PER_FORM_INSTANCE);
    $this->assertFalse(_captcha_required_for_user($csid, 'user_login_form'), 'The old setting hides a solved challenge.');

    mukurtu_bot_protection_install(FALSE);
    $this->assertTrue(_captcha_required_for_user($csid, 'user_login_form'));
  }

}
