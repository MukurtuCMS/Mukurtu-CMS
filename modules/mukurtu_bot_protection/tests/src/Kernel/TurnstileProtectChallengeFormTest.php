<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_bot_protection\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that the Turnstile Protect challenge page hides its Submit button.
 *
 * The page submits itself once Turnstile passes. A visible Submit button,
 * clicked before then, posts no Turnstile token and fails the challenge.
 *
 * @see \Drupal\mukurtu_bot_protection\Hook\TurnstileProtectChallengeForm
 */
#[Group('mukurtu_bot_protection')]
class TurnstileProtectChallengeFormTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'mukurtu_bot_protection'];

  /**
   * The alter adds core's "hidden" class and keeps the module's own.
   */
  public function testSubmitButtonIsHidden(): void {
    // The button as turnstile_protect's Challenge form builds it.
    $form = [
      'submit' => [
        '#type' => 'submit',
        '#value' => 'Submit',
        '#attributes' => ['class' => ['d-none']],
      ],
    ];
    $form_state = new FormState();
    $form_id = 'turnstile_protect_challenge_form';

    \Drupal::moduleHandler()->alter(['form', "form_$form_id"], $form, $form_state, $form_id);

    $this->assertSame(['d-none', 'hidden'], $form['submit']['#attributes']['class']);
  }

  /**
   * Other forms are left alone.
   */
  public function testOtherFormsUnchanged(): void {
    $form = ['submit' => ['#type' => 'submit', '#attributes' => ['class' => []]]];
    $form_state = new FormState();
    $form_id = 'user_login_form';

    \Drupal::moduleHandler()->alter(['form', "form_$form_id"], $form, $form_state, $form_id);

    $this->assertSame([], $form['submit']['#attributes']['class']);
  }

}
