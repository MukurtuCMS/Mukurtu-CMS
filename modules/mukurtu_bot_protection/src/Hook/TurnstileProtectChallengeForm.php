<?php

declare(strict_types=1);

namespace Drupal\mukurtu_bot_protection\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Hides the Submit button on the Turnstile Protect challenge page.
 *
 * The challenge page submits itself once the Turnstile widget passes. Its
 * Submit button is meant to stay hidden, but turnstile_protect hides it with
 * Bootstrap's "d-none" class, which the Mukurtu themes don't define. Clicking
 * the visible button before the widget passes sends no Turnstile token, so
 * the challenge fails. Core's "hidden" class hides it in any theme.
 */
class TurnstileProtectChallengeForm {

  /**
   * Implements hook_form_FORM_ID_alter() for turnstile_protect_challenge_form.
   */
  #[Hook('form_turnstile_protect_challenge_form_alter')]
  public function formAlter(array &$form): void {
    if (isset($form['submit'])) {
      $form['submit']['#attributes']['class'][] = 'hidden';
    }
  }

}
