<?php

declare(strict_types=1);

namespace Drupal\mukurtu_bot_protection\Hook;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\mukurtu_bot_protection\CaptchaUsage;

/**
 * Tones down the Turnstile module's missing-keys status report entry.
 *
 * The turnstile module reports an error whenever its keys are empty, even
 * when nothing on the site uses Turnstile. Mukurtu installs Turnstile but
 * defaults to ALTCHA, so every new site would show that error for a feature
 * it never turned on. The entry is removed while Turnstile is unused, and
 * otherwise reported as a warning that points at Mukurtu's own settings form,
 * which is where Mukurtu stores the keys.
 */
class TurnstileRequirements {

  use StringTranslationTrait;

  public function __construct(
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Implements hook_runtime_requirements_alter().
   */
  #[Hook('runtime_requirements_alter')]
  public function runtimeRequirementsAlter(array &$requirements): void {
    if (!isset($requirements['turnstile'])) {
      return;
    }

    if (!$this->turnstileInUse()) {
      unset($requirements['turnstile']);
      return;
    }

    $requirements['turnstile']['severity'] = RequirementSeverity::Warning;
    $requirements['turnstile']['description'] = $this->t('Turnstile has no site key or secret key. Add them on the <a href=":url">Bot & spam protection</a> page.', [
      ':url' => Url::fromRoute('mukurtu_bot_protection.settings')->toString(),
    ]);
  }

  /**
   * Whether any enabled CAPTCHA point or protected route uses Turnstile.
   */
  protected function turnstileInUse(): bool {
    return (new CaptchaUsage($this->configFactory, $this->entityTypeManager))->inUse(CaptchaUsage::TURNSTILE);
  }

}
