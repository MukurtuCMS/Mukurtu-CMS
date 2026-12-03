<?php

declare(strict_types=1);

namespace Drupal\mukurtu_bot_protection\Hook;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Security\TrustedCallbackInterface;

/**
 * Reports an unticked ALTCHA checkbox clearly, and marks it invalid.
 *
 * With browser validation off (#2468), a form submitted without ticking the
 * ALTCHA checkbox reaches the server. The captcha module then reports "The
 * answer you entered for the CAPTCHA was not correct.", although the visitor
 * entered nothing, and nothing marks the checkbox as invalid.
 *
 * A validator that runs just before the captcha module's own one sets a
 * clearer message when no ALTCHA solution was posted at all. The captcha
 * module doesn't replace an error that is already set, so its own message
 * still shows when a ticked solution fails to verify. The widget is also
 * marked with data-mukurtu-invalid, which the theme's ALTCHA script copies to
 * the checkbox as aria-invalid, since the widget draws the checkbox itself.
 */
class AltchaUnansweredError implements TrustedCallbackInterface {

  /**
   * The validate callback the altcha module gives the captcha element.
   */
  protected const ALTCHA_VALIDATE = 'altcha_captcha_validation';

  /**
   * Implements hook_element_info_alter().
   */
  #[Hook('element_info_alter')]
  public function elementInfoAlter(array &$info): void {
    if (isset($info['captcha'])) {
      $info['captcha']['#process'][] = [static::class, 'process'];
    }
  }

  /**
   * Process callback: hooks into the ALTCHA challenge, after captcha's own.
   */
  public static function process(array $element): array {
    if (($element['#captcha_validate'] ?? NULL) !== self::ALTCHA_VALIDATE || !isset($element['captcha_widgets']['captcha_response'])) {
      return $element;
    }
    // Only where the captcha module validates this element; it skips
    // validation in admin mode and on partial submissions.
    if (in_array('captcha_validate', $element['#element_validate'] ?? [], TRUE)) {
      array_unshift($element['#element_validate'], [static::class, 'validate']);
    }
    $element['captcha_widgets']['captcha_response']['#pre_render'][] = [static::class, 'preRenderResponse'];
    return $element;
  }

  /**
   * Element validate callback: reports a checkbox that was never ticked.
   */
  public static function validate(array $element, FormStateInterface $form_state): void {
    // The captcha module skips validation when the form denies access to
    // its CAPTCHA, so this must too.
    if (empty($form_state->get('captcha_info')['access'])) {
      return;
    }
    // The widget posts its solution as "altcha" only once it is ticked and
    // verified, which is also what altcha_captcha_validation() reads.
    $solution = \Drupal::request()->request->get('altcha');
    if (!is_string($solution) || $solution === '') {
      $form_state->setErrorByName('captcha_response', t("Select the checkbox to confirm that you're not a robot."));
    }
  }

  /**
   * Pre-render callback: marks the widget when its response has an error.
   */
  public static function preRenderResponse(array $element): array {
    if (!empty($element['#errors'])) {
      $element['#attributes']['data-mukurtu-invalid'] = 'true';
    }
    return $element;
  }

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks(): array {
    return ['preRenderResponse'];
  }

}
