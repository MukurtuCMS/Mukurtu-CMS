<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_export\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\mukurtu_export\Form\ExportListAddItemForm;
use Drupal\Tests\mukurtu_protocol\Kernel\ProtocolAwareEntityTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that "Add to export list" checks the new list name on the server.
 *
 * The new list name is required only through #states when "Create a new
 * list" is selected. Once enable_html5_validation is FALSE the browser no
 * longer enforces that, so validateForm() has to catch an empty name itself.
 *
 * @see https://github.com/MukurtuCMS/Mukurtu-CMS/issues/2468
 */
#[Group('mukurtu_export')]
class ExportListAddItemFormValidationTest extends ProtocolAwareEntityTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'mukurtu_export',
    'mukurtu_multipage_items',
    'field',
  ];

  /**
   * Runs the form's validation with the given values.
   *
   * @return array<string, mixed>
   *   The form errors, keyed by element name.
   */
  protected function validate(array $values): array {
    $form_state = (new FormState())->setValues($values);
    $form = [];
    ExportListAddItemForm::create($this->container)->validateForm($form, $form_state);
    return $form_state->getErrors();
  }

  /**
   * Tests that a new list without a name is rejected.
   */
  public function testNewListWithoutNameIsRejected(): void {
    $errors = $this->validate(['export_list_id' => '_new', 'new_list_name' => '']);
    $this->assertSame(['new_list_name'], array_keys($errors));

    $errors = $this->validate(['export_list_id' => '_new', 'new_list_name' => '   ']);
    $this->assertSame(['new_list_name'], array_keys($errors), 'A name of only spaces is rejected too.');
  }

  /**
   * Tests that an existing list, or a named new list, passes.
   */
  public function testValidChoicesPass(): void {
    $this->assertSame([], $this->validate(['export_list_id' => '1', 'new_list_name' => '']));
    $this->assertSame([], $this->validate(['export_list_id' => '_new', 'new_list_name' => 'My list']));
  }

}
