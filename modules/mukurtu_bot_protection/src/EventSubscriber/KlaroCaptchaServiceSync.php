<?php

declare(strict_types=1);

namespace Drupal\mukurtu_bot_protection\EventSubscriber;

use Drupal\Core\Config\ConfigCrudEvent;
use Drupal\Core\Config\ConfigEvents;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ConfigInstallerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\mukurtu_bot_protection\CaptchaUsage;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Enables a CAPTCHA's Klaro service only while the site uses that CAPTCHA.
 *
 * Klaro blocks external scripts that no enabled Klaro service claims, so the
 * Turnstile and reCAPTCHA widgets need an enabled service to load. The
 * profile ships both as required services, which Klaro lists in its consent
 * dialog whenever they are enabled. Keeping each enabled only while its
 * CAPTCHA is in use means the dialog lists only services the site loads.
 *
 * This manages the services' enabled state: a change made to it by hand on
 * the Klaro pages is overwritten the next time the CAPTCHA settings change.
 */
class KlaroCaptchaServiceSync implements EventSubscriberInterface {

  /**
   * The Klaro service for each CAPTCHA challenge.
   */
  public const SERVICES = [
    CaptchaUsage::TURNSTILE => 'cloudflare_turnstile',
    CaptchaUsage::RECAPTCHA => 'google_recaptcha',
  ];

  public function __construct(
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly ConfigInstallerInterface $configInstaller,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      ConfigEvents::SAVE => 'onConfigChange',
      ConfigEvents::DELETE => 'onConfigChange',
    ];
  }

  /**
   * Re-syncs the services when config that decides CAPTCHA usage changes.
   */
  public function onConfigChange(ConfigCrudEvent $event): void {
    // A config import brings the services' own state with it.
    if ($this->configInstaller->isSyncing()) {
      return;
    }
    $name = $event->getConfig()->getName();
    if (in_array($name, ['captcha.settings', 'turnstile_protect.settings'], TRUE) || str_starts_with($name, 'captcha.captcha_point.')) {
      $this->sync();
    }
  }

  /**
   * Enables each CAPTCHA's Klaro service if, and only if, it is in use.
   *
   * @return bool
   *   TRUE if any service changed.
   */
  public function sync(): bool {
    if (!$this->entityTypeManager->hasDefinition('klaro_app')) {
      return FALSE;
    }
    $usage = new CaptchaUsage($this->configFactory, $this->entityTypeManager);
    $storage = $this->entityTypeManager->getStorage('klaro_app');
    $changed = FALSE;
    foreach (self::SERVICES as $challenge => $id) {
      $service = $storage->load($id);
      if (!$service) {
        continue;
      }
      $in_use = $usage->inUse($challenge);
      if ($service->status() !== $in_use) {
        $service->setStatus($in_use)->save();
        $changed = TRUE;
      }
    }
    return $changed;
  }

}
