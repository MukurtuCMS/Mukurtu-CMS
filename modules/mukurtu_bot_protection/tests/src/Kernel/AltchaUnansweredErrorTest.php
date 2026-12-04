<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_bot_protection\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mukurtu_bot_protection\Hook\AltchaUnansweredError;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the clearer error for an unticked ALTCHA checkbox.
 *
 * @see \Drupal\mukurtu_bot_protection\Hook\AltchaUnansweredError
 * @see https://github.com/MukurtuCMS/Mukurtu-CMS/issues/2468
 */
#[Group('mukurtu_bot_protection')]
class AltchaUnansweredErrorTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'captcha',
    'altcha',
    'mukurtu_bot_protection',
  ];

  /**
   * The message for an unticked checkbox.
   */
  protected const MESSAGE = "Select the checkbox to confirm that you're not a robot.";

  /**
   * Returns a captcha element as the captcha module processes it for ALTCHA.
   */
  protected function altchaElement(): array {
    return [
      '#type' => 'captcha',
      '#captcha_validate' => 'altcha_captcha_validation',
      '#element_validate' => ['captcha_validate'],
      'captcha_widgets' => [
        'captcha_response' => ['#theme' => 'altcha_widget', '#attributes' => []],
      ],
    ];
  }

  /**
   * Runs the validator with the given posted data.
   */
  protected function validate(array $post, bool $access = TRUE): FormStateInterface {
    $request = Request::create('/user/login', 'POST', $post);
    $request->setSession(\Drupal::request()->getSession());
    \Drupal::requestStack()->push($request);
    $form_state = new FormState();
    // Set by Captcha::processCaptchaElement().
    $form_state->set('captcha_info', ['access' => $access]);
    AltchaUnansweredError::validate($this->altchaElement(), $form_state);
    return $form_state;
  }

  /**
   * Tests that the hook adds the process callback to the captcha element.
   */
  public function testProcessCallbackIsRegistered(): void {
    $info = \Drupal::service('plugin.manager.element_info')->getInfo('captcha');
    $this->assertContains([AltchaUnansweredError::class, 'process'], $info['#process']);
  }

  /**
   * Tests that processing runs the validator first, only for ALTCHA.
   */
  public function testProcessOnlyChangesAltcha(): void {
    $element = AltchaUnansweredError::process($this->altchaElement());
    $this->assertSame([[AltchaUnansweredError::class, 'validate'], 'captcha_validate'], $element['#element_validate']);
    $this->assertContains([AltchaUnansweredError::class, 'preRenderResponse'], $element['captcha_widgets']['captcha_response']['#pre_render']);

    $math = ['#captcha_validate' => 'captcha_validate_strict_equality'] + $this->altchaElement();
    $this->assertSame($math, AltchaUnansweredError::process($math));

    // The captcha module leaves out its validator in admin mode and on
    // partial submissions; ours must not validate there either.
    $unvalidated = $this->altchaElement();
    $unvalidated['#element_validate'] = [];
    $this->assertSame([], AltchaUnansweredError::process($unvalidated)['#element_validate']);
  }

  /**
   * Tests that an unticked checkbox gets the clearer message.
   */
  public function testUntickedCheckboxIsReported(): void {
    $form_state = $this->validate([]);
    $this->assertSame(self::MESSAGE, (string) ($form_state->getErrors()['captcha_response'] ?? ''));

    // The captcha module's own error for the failed answer, set next, must
    // not replace it.
    _captcha_set_response_error($this->altchaElement(), $form_state, 'The answer you entered for the CAPTCHA was not correct.');
    $this->assertSame([self::MESSAGE], array_map('strval', array_values($form_state->getErrors())));
  }

  /**
   * Tests that nothing is reported when the form hides its CAPTCHA.
   */
  public function testNoErrorWithoutCaptchaAccess(): void {
    $this->assertSame([], $this->validate([], FALSE)->getErrors());
  }

  /**
   * Tests that a posted solution is left to the altcha module to verify.
   */
  public function testPostedSolutionIsLeftAlone(): void {
    $this->assertSame([], $this->validate(['altcha' => base64_encode('{}')])->getErrors());
  }

  /**
   * Tests that the widget is marked only when its response has an error.
   */
  public function testWidgetIsMarkedOnError(): void {
    $response = $this->altchaElement()['captcha_widgets']['captcha_response'];
    $this->assertArrayNotHasKey('data-mukurtu-invalid', AltchaUnansweredError::preRenderResponse($response)['#attributes']);

    $response['#errors'] = self::MESSAGE;
    $this->assertSame('true', AltchaUnansweredError::preRenderResponse($response)['#attributes']['data-mukurtu-invalid']);
  }

}
