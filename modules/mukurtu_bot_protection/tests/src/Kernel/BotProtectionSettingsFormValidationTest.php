<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_bot_protection\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mukurtu_bot_protection\Form\BotProtectionSettingsForm;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that the bot protection form checks its key fields on the server.
 *
 * The reCAPTCHA and Turnstile key fields are required only through #states.
 * Once enable_html5_validation is FALSE the browser no longer enforces that,
 * so validateForm() has to catch an empty key itself.
 *
 * @see https://github.com/MukurtuCMS/Mukurtu-CMS/issues/2468
 */
#[Group('mukurtu_bot_protection')]
class BotProtectionSettingsFormValidationTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'captcha',
    'honeypot',
    'key',
    'recaptcha',
    'turnstile',
    'mukurtu_bot_protection',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Honeypot alters every form, and the form reads and saves its settings.
    $this->installConfig(['honeypot']);
  }

  /**
   * Submits the form with a backend and no keys.
   *
   * @return array<string, mixed>
   *   The form errors, keyed by element name.
   */
  protected function submitWithoutKeys(string $backend): array {
    $form_state = (new FormState())->setValues([
      'backend' => $backend,
      'recaptcha_site_key' => '',
      'recaptcha_secret_key' => '',
      'turnstile_site_key' => '',
      'turnstile_secret_key' => '',
      'honeypot' => 0,
      'op' => 'Save configuration',
    ]);
    \Drupal::formBuilder()->submitForm(BotProtectionSettingsForm::class, $form_state);
    return $form_state->getErrors();
  }

  /**
   * Provides each backend that needs keys.
   */
  public static function backendProvider(): array {
    return [
      'reCAPTCHA' => ['recaptcha'],
      'Turnstile' => ['turnstile'],
    ];
  }

  /**
   * Tests that empty keys are rejected on the server.
   */
  #[DataProvider('backendProvider')]
  public function testEmptyKeysAreRejected(string $backend): void {
    $errors = $this->submitWithoutKeys($backend);

    $this->assertSame(
      [$backend . '_site_key', $backend . '_secret_key'],
      array_keys($errors),
    );
  }

  /**
   * Tests that a backend without keys submits without errors.
   */
  public function testBackendWithoutKeysHasNoErrors(): void {
    $this->assertSame([], $this->submitWithoutKeys('basic'));
  }

  /**
   * Tests that the form turns browser validation off when the setting says so.
   */
  public function testNovalidateFollowsSetting(): void {
    $this->setSetting('enable_html5_validation', FALSE);
    $this->assertStringContainsString('novalidate', $this->renderFormTag());

    $this->setSetting('enable_html5_validation', TRUE);
    $this->assertStringNotContainsString('novalidate', $this->renderFormTag());
  }

  /**
   * Renders the form and returns its opening <form> tag.
   */
  protected function renderFormTag(): string {
    $form = \Drupal::formBuilder()->getForm(BotProtectionSettingsForm::class);
    $html = (string) \Drupal::service('renderer')->renderInIsolation($form);
    $this->assertSame(1, preg_match('/<form\b[^>]*>/', $html, $matches));
    return $matches[0];
  }

}
