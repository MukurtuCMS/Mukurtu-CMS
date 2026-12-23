<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_design\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the mobile menu's close button over a header or page image.
 *
 * Two ways phone users lost the only way to close the menu:
 *
 * - The light treatment's white reached the button while the menu was open,
 *   so the close X was white on the drawer's white panel.
 * - The open button was absolutely positioned, so a site that positioned its
 *   header moved it out of the strip the drawer leaves for it.
 *
 * These are structural guards on the compiled stylesheet. The behaviour, with
 * the real markup and both treatments, is covered by
 * tests/playwright/tests/mobile-menu-close.offline.spec.ts.
 */
#[Group('mukurtu_design')]
class MobileMenuCloseButtonTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system'];

  /**
   * Returns the compiled stylesheet, with comments stripped.
   *
   * See TextBrandingTest::css(): a comment that quotes a declaration would
   * otherwise match as one.
   */
  protected function css(): string {
    $path = \Drupal::service('extension.list.theme')->getPath('mukurtu_v4');
    $css = file_get_contents($path . '/css/style.css');

    return preg_replace('#/\*.*?\*/#s', '', $css);
  }

  /**
   * Returns the declarations of every rule that names a selector.
   *
   * See TextBrandingTest::declarationsFor().
   */
  protected function declarationsFor(string $selector): string {
    preg_match_all('/([^{}]+)\{([^{}]*)\}/', $this->css(), $rules, PREG_SET_ORDER);

    $declarations = '';
    foreach ($rules as [, $selectors, $body]) {
      $list = array_map(
        fn ($entry) => preg_replace('/\s+/', ' ', trim($entry)),
        explode(',', $selectors)
      );
      if (in_array($selector, $list, TRUE)) {
        $declarations .= $body;
      }
    }

    return $declarations;
  }

  /**
   * The treatment colour stops at the button once the menu is open.
   *
   * Open, the button sits on the drawer's white panel. Any rule that gives it
   * the treatment colour without excluding the open state puts a white X on
   * that panel under the light treatment.
   */
  public function testTreatmentColourSkipsTheOpenButton(): void {
    $scopes = [
      '.site-header--has-background',
      '.page--has-background .site-header',
    ];
    $parts = [
      '' => 'color',
      ' .mobile-nav-button__label' => 'color',
      ' .mobile-nav-button__icon' => 'border-block-start-color',
      ' .mobile-nav-button__icon::before' => 'border-block-start-color',
      ' .mobile-nav-button__icon::after' => 'border-block-start-color',
    ];

    foreach ($scopes as $scope) {
      foreach ($parts as $part => $property) {
        $this->assertMatchesRegularExpression(
          '/(^|;)\s*' . $property . ':\s*(inherit|currentcolor)/',
          $this->declarationsFor("$scope .mobile-nav-button:not([aria-expanded=true])$part"),
          "The closed button takes the treatment colour: $scope$part"
        );

        $unscoped = $part === '' ? "$scope .mobile-nav-button" : "$scope$part";
        $this->assertDoesNotMatchRegularExpression(
          '/(^|;)\s*' . $property . ':/',
          $this->declarationsFor($unscoped),
          "An unscoped rule would reach the open button too: $unscoped"
        );
      }
    }
  }

  /**
   * The open button is fixed in the drawer's strip, above the drawer.
   *
   * The drawer is fixed to the viewport and leaves a strip at its top, sized
   * with --drupal-displace-offset-top, for the close button. The button is
   * fixed the same way so it lands in that strip whatever a site does to the
   * header. Being fixed gives the wrapper its own stacking context, so it
   * needs a z-index above the drawer and overlay (101) or the drawer covers
   * it.
   */
  public function testOpenButtonSitsInTheDrawerStrip(): void {
    $declarations = $this->declarationsFor('.is-overlay-active .mobile-buttons');

    $this->assertMatchesRegularExpression('/position:\s*fixed/', $declarations);
    $this->assertMatchesRegularExpression(
      '/inset-block-start:[^;]*var\(--drupal-displace-offset-top/',
      $declarations,
      'The button has to clear the admin toolbar.'
    );
    $this->assertMatchesRegularExpression('/z-index:\s*(\d+)/', $declarations);
    preg_match('/z-index:\s*(\d+)/', $declarations, $matches);
    $this->assertGreaterThan(101, (int) $matches[1], 'The drawer and its overlay are 101.');
  }

}
