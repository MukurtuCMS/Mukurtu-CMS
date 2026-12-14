<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_bot_protection\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that update 40004 restores missing Turnstile settings.
 *
 * Turnstile's page_attachments hook passes turnstile_src to parse_url() on
 * every page, so a missing value takes the whole site down.
 */
#[Group('mukurtu_bot_protection')]
class TurnstileSettingsRepairUpdateTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'captcha',
    'key',
    'turnstile',
    'mukurtu_bot_protection',
  ];

  /**
   * The URL turnstile ships as its default.
   */
  protected const DEFAULT_SRC = 'https://challenges.cloudflare.com/turnstile/v0/api.js';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['turnstile']);
    \Drupal::moduleHandler()->loadInclude('mukurtu_bot_protection', 'install');
  }

  /**
   * Partial config gets its missing values back and keeps the rest.
   */
  public function testRestoresMissingValues(): void {
    \Drupal::configFactory()->getEditable('turnstile.settings')
      ->setData(['keys' => 'mukurtu_turnstile', 'widget' => ['theme' => 'dark']])
      ->save();

    $this->assertNotNull(mukurtu_bot_protection_update_40004());

    $config = $this->config('turnstile.settings');
    $this->assertSame(self::DEFAULT_SRC, $config->get('turnstile_src'));
    $this->assertSame('mukurtu_turnstile', $config->get('keys'));
    $this->assertSame('dark', $config->get('widget.theme'));
    $this->assertSame('auto', $config->get('widget.language'));
    $this->assertSame(8000, $config->get('widget.retry_interval'));
  }

  /**
   * Config left by turnstile_update_8001() alone is completed.
   *
   * This is the exact shape found on affected production sites.
   */
  public function testRepairsConfigCreatedByTurnstileUpdate8001(): void {
    \Drupal::configFactory()->getEditable('turnstile.settings')
      ->setData([
        'widget' => [
          'size' => 'auto',
          'language' => 'auto',
          'retry' => 'auto',
          'retry_interval' => 8000,
          'appearance' => 'auto',
        ],
      ])
      ->save();

    $this->assertNotNull(mukurtu_bot_protection_update_40004());

    $config = $this->config('turnstile.settings');
    $this->assertSame(self::DEFAULT_SRC, $config->get('turnstile_src'));
    $this->assertSame('', $config->get('keys'));
    $this->assertSame('auto', $config->get('widget.theme'));
    $this->assertSame(0, $config->get('widget.tabindex'));
    // Values the site already had are kept, even where they differ from the
    // shipped defaults.
    $this->assertSame('auto', $config->get('widget.size'));
  }

  /**
   * A missing config object is recreated from the defaults.
   */
  public function testRecreatesMissingConfig(): void {
    \Drupal::configFactory()->getEditable('turnstile.settings')->delete();

    $this->assertNotNull(mukurtu_bot_protection_update_40004());

    $this->assertSame(self::DEFAULT_SRC, $this->config('turnstile.settings')->get('turnstile_src'));
  }

  /**
   * Complete config, including a custom URL, is left alone.
   */
  public function testLeavesCompleteConfigAlone(): void {
    $custom = 'https://example.com/turnstile/api.js';
    \Drupal::configFactory()->getEditable('turnstile.settings')
      ->set('turnstile_src', $custom)
      ->save();

    $this->assertNull(mukurtu_bot_protection_update_40004());

    $this->assertSame($custom, $this->config('turnstile.settings')->get('turnstile_src'));
  }

}
