<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_core\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\Core\Url;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the login form's redirect to the front page.
 *
 * The handler must replace only core's default redirect to the user's profile.
 * Other modules' redirects must stand: TFA sends the user to its second-factor
 * page without logging them in, and the handler used to send them to the front
 * page instead, still logged out.
 */
#[Group('mukurtu_core')]
class LoginRedirectTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The handler lives in mukurtu_core.module. Load the file alone, rather
    // than installing mukurtu_core and everything it depends on.
    require_once dirname(__DIR__, 3) . '/mukurtu_core.module';
  }

  /**
   * Runs the login submit handler on a form state, under the given path.
   */
  protected function submit(FormState $form_state, string $path = '/user/login'): FormState {
    $request_stack = $this->container->get('request_stack');
    $request = Request::create($path);
    $request->setSession($request_stack->getCurrentRequest()->getSession());
    $request_stack->push($request);
    $form = [];
    mukurtu_core_user_login_form_submit($form, $form_state);
    $request_stack->pop();
    return $form_state;
  }

  /**
   * Core's redirect to the user's profile becomes the front page.
   */
  public function testCoreProfileRedirectBecomesFrontPage(): void {
    $form_state = (new FormState())->setRedirect('entity.user.canonical', ['user' => 2]);

    $redirect = $this->submit($form_state)->getRedirect();

    $this->assertSame('<front>', $redirect->getRouteName());
  }

  /**
   * With no redirect set, the user goes to the front page.
   */
  public function testNoRedirectBecomesFrontPage(): void {
    $redirect = $this->submit(new FormState())->getRedirect();

    $this->assertSame('<front>', $redirect->getRouteName());
  }

  /**
   * Another module's redirect, such as TFA's second-factor page, stands.
   *
   * The user.pass route stands in for tfa.entry, so the test needs no TFA.
   */
  public function testOtherModuleRedirectIsKept(): void {
    $form_state = (new FormState())->setRedirect('user.pass');

    $redirect = $this->submit($form_state)->getRedirect();

    $this->assertSame('user.pass', $redirect->getRouteName());
  }

  /**
   * A ?destination parameter keeps core's redirect, so the user lands there.
   */
  public function testDestinationIsKept(): void {
    $form_state = (new FormState())->setRedirect('entity.user.canonical', ['user' => 2]);

    $redirect = $this->submit($form_state, '/user/login?destination=/node/1')->getRedirect();

    $this->assertInstanceOf(Url::class, $redirect);
    $this->assertSame('entity.user.canonical', $redirect->getRouteName());
  }

}
