<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_browse\Kernel;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that BEF checkbox filters keep the selector the soft limit needs.
 *
 * @see \Drupal\mukurtu_browse\Hook\BefSoftLimitHooks
 */
#[Group('mukurtu_browse')]
class BefSoftLimitSelectorTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'better_exposed_filters',
    'mukurtu_browse',
    'search_api',
    'search_api_autocomplete',
    'system',
    'views',
  ];

  /**
   * Builds and renders a form with BEF filters and a plain checkboxes field.
   */
  private function renderTestForm(): \DOMXPath {
    $form_object = new class extends FormBase {

      /**
       * {@inheritdoc}
       */
      public function getFormId(): string {
        return 'mukurtu_browse_bef_soft_limit_test_form';
      }

      /**
       * {@inheritdoc}
       */
      public function buildForm(array $form, FormStateInterface $form_state): array {
        $options = ['a' => 'Alpha', 'b' => 'Beta', 'c' => 'Gamma'];
        $form['keywords'] = [
          '#type' => 'checkboxes',
          '#theme' => 'bef_checkboxes',
          '#options' => $options,
        ];
        $form['plain'] = [
          '#type' => 'checkboxes',
          '#options' => $options,
        ];
        $form['lc_project'] = [
          '#type' => 'radios',
          '#theme' => 'bef_radios',
          '#options' => $options,
        ];
        return $form;
      }

      /**
       * {@inheritdoc}
       */
      public function submitForm(array &$form, FormStateInterface $form_state): void {}

    };

    $form_state = new FormState();
    $form = $this->container->get('form_builder')->buildForm($form_object, $form_state);
    $html = (string) $this->container->get('renderer')->renderRoot($form);

    $dom = new \DOMDocument();
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    return new \DOMXPath($dom);
  }

  /**
   * The BEF filter's wrapper carries the selector and contains the list.
   */
  public function testBefCheckboxesWrapperKeepsSelector(): void {
    $xpath = $this->renderTestForm();

    // Mirrors bef_soft_limit.js:
    // [data-drupal-selector="edit-keywords"] .bef-checkboxes.
    $lists = $xpath->query('//*[@data-drupal-selector="edit-keywords"]//*[contains(concat(" ", normalize-space(@class), " "), " bef-checkboxes ")]');
    $this->assertSame(1, $lists->length, 'The soft limit selector matches the BEF checkbox list.');
  }

  /**
   * The BEF radios filter's wrapper carries the selector too.
   */
  public function testBefRadiosWrapperKeepsSelector(): void {
    $xpath = $this->renderTestForm();

    // Mirrors bef_soft_limit.js for radios:
    // [data-drupal-selector="edit-lc-project"] .form-radios.
    $lists = $xpath->query('//*[@data-drupal-selector="edit-lc-project"]//*[contains(concat(" ", normalize-space(@class), " "), " form-radios ")]');
    $this->assertSame(1, $lists->length, 'The soft limit selector matches the BEF radio list.');
  }

  /**
   * Checkboxes that BEF doesn't theme are left as core renders them.
   */
  public function testPlainCheckboxesWrapperUnchanged(): void {
    $xpath = $this->renderTestForm();

    $this->assertSame(1, $xpath->query('//div[starts-with(@id, "edit-plain")][contains(@class, "form-checkboxes")]')->length);
    $this->assertSame(0, $xpath->query('//*[@data-drupal-selector="edit-plain"]')->length);
  }

}
