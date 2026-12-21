<?php

declare(strict_types = 1);

namespace Drupal\Tests\mukurtu_import\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\mukurtu_import\Form\ImportFieldDescriptionListForm;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the import format-description page, including the required/optional
 * field split and the user import format's virtual target keys.
 *
 * Regression coverage: buildTargetOptions() injects two virtual, non-field
 * target keys (communities, protocols) for the user entity type. Before this
 * fix, ImportFieldDescriptionListForm::buildForm() unconditionally looked up
 * a field definition for every target key and handed it to the field
 * process plugin manager, which fatally errored ("Call to a member function
 * getType() on null") for these two synthetic keys, since they have no
 * matching field definition. That made /admin/import/format/user/user
 * inaccessible, leaving the Communities/Protocols import format entirely
 * undocumented.
 *
 * @see \Drupal\mukurtu_import\Form\ImportFieldDescriptionListForm
 */
#[Group('mukurtu_import')]
class ImportFieldDescriptionListFormTest extends MukurtuImportTestBase {

  /**
   * The form under test.
   *
   * @var \Drupal\mukurtu_import\Form\ImportFieldDescriptionListForm
   */
  protected ImportFieldDescriptionListForm $form;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->form = ImportFieldDescriptionListForm::create($this->container);
  }

  /**
   * Required fields land in the Required table, optional fields don't.
   */
  public function testRequiredFieldsAreSeparatedFromOptionalFields(): void {
    $form = $this->form->buildForm([], new FormState(), 'node', 'protocol_aware_content');

    $required_options = $form['table_required']['#options'];
    $optional_options = $form['table_optional']['#options'];

    // Title and both Cultural Protocol sub-properties are required base
    // fields on every Mukurtu content node type.
    $this->assertArrayHasKey('title', $required_options);
    $this->assertArrayHasKey('field_cultural_protocols/protocols', $required_options);
    $this->assertArrayHasKey('field_cultural_protocols/sharing_setting', $required_options);

    // The entity UUID is a valid import target but is never itself
    // "required" - a blank value just means "create new content".
    $this->assertArrayHasKey('uuid', $optional_options);

    // No field should appear in both sections.
    $this->assertEmpty(array_intersect_key($required_options, $optional_options));

    // The identifier note explaining the ID/UUID/label rule is present.
    $this->assertStringContainsString('uniquely identify each row', (string) $form['identifier_note']['#markup']);
  }

  /**
   * Landing pages don't expose Cultural Protocols/Sharing Setting to import.
   *
   * Landing pages pick up a required field_cultural_protocols base field
   * from the shared MukurtuNode bundle class, but the field is hidden on
   * the landing page edit form and isn't part of its editing workflow, so
   * it should not appear as either required or optional here.
   */
  public function testLandingPageExcludesCulturalProtocols(): void {
    NodeType::create([
      'type' => 'landing_page',
      'name' => 'Landing Page',
    ])->save();

    $form = $this->form->buildForm([], new FormState(), 'node', 'landing_page');

    $required_options = $form['table_required']['#options'] ?? [];
    $optional_options = $form['table_optional']['#options'] ?? [];

    $this->assertArrayNotHasKey('field_cultural_protocols/protocols', $required_options);
    $this->assertArrayNotHasKey('field_cultural_protocols/sharing_setting', $required_options);
    $this->assertArrayNotHasKey('field_cultural_protocols/protocols', $optional_options);
    $this->assertArrayNotHasKey('field_cultural_protocols/sharing_setting', $optional_options);

    // Title is still required, confirming the bundle's other required
    // fields are unaffected.
    $this->assertArrayHasKey('title', $required_options);
  }

  /**
   * The CSV template download includes fields checked in either section.
   */
  public function testCsvTemplateIncludesBothSections(): void {
    $form = $this->form->buildForm([], new FormState(), 'node', 'protocol_aware_content');

    $form_state = new FormState();
    $form_state->setValue('entity_type_id', 'node');
    $form_state->setValue('bundle', 'protocol_aware_content');
    $form_state->setValue('table_required', ['title' => 'title']);
    $form_state->setValue('table_optional', ['uuid' => 'uuid']);

    $this->form->submitForm($form, $form_state);
    $response = $form_state->getResponse();

    $this->assertStringContainsString((string) $form['table_required']['#options']['title']['label'], $response->getContent());
    $this->assertStringContainsString((string) $form['table_optional']['#options']['uuid']['label'], $response->getContent());
  }

  /**
   * Every field option in both tables should be checked by default.
   *
   * Regression test for issue #1933: the "Download CSV Template" button
   * produced a CSV with no header row because the field tableselects never
   * pre-checked any rows.
   */
  public function testAllFieldsCheckedByDefaultInBothTables(): void {
    $form = $this->form->buildForm([], new FormState(), 'node', 'protocol_aware_content');

    $required_keys = array_keys($form['table_required']['#options']);
    $optional_keys = array_keys($form['table_optional']['#options']);
    $this->assertNotEmpty($required_keys, 'The required tableselect has at least one option to select from.');
    $this->assertNotEmpty($optional_keys, 'The optional tableselect has at least one option to select from.');

    $this->assertSame(array_combine($required_keys, $required_keys), $form['table_required']['#default_value'], 'Every required field option is checked by default.');
    $this->assertSame(array_combine($optional_keys, $optional_keys), $form['table_optional']['#default_value'], 'Every optional field option is checked by default.');
  }

  /**
   * Submitting the form untouched should download a CSV with every header.
   */
  public function testDefaultSubmissionProducesFullCsvHeaders(): void {
    $form = $this->form->buildForm([], new FormState(), 'node', 'protocol_aware_content');
    $expected_headers = array_map(fn ($option) => (string) $option['label'], $form['table_required']['#options'] + $form['table_optional']['#options']);

    $form_state = new FormState();
    $form_state->setValues([
      'entity_type_id' => 'node',
      'bundle' => 'protocol_aware_content',
      'table_required' => $form['table_required']['#default_value'],
      'table_optional' => $form['table_optional']['#default_value'],
    ]);
    $this->form->submitForm($form, $form_state);

    $response = $form_state->getResponse();
    $this->assertNotNull($response, 'Submitting the form produces a downloadable response.');
    $headers = str_getcsv(rtrim($response->getContent(), "\r\n"), ',', '"', '\\');
    $this->assertSame(array_values($expected_headers), $headers, 'The downloaded CSV contains a header for every field in both sections.');
  }

  /**
   * Test that the user/user format-description page renders without a fatal
   * and documents the Communities/Protocols import format.
   */
  public function testUserFormatDescriptionPageDoesNotCrash(): void {
    $form = $this->form->buildForm([], new FormState(), 'user', 'user');

    $optional_options = $form['table_optional']['#options'];
    $this->assertArrayHasKey('communities', $optional_options);
    $this->assertArrayHasKey('protocols', $optional_options);
    $this->assertStringContainsString('CommunityName>role', (string) $optional_options['communities']['format']);
    $this->assertStringContainsString('ProtocolName>role', (string) $optional_options['protocols']['format']);
  }

  /**
   * Communities/protocols are never required, even though they have no
   * FieldDefinitionInterface to check isRequired() on. The username is a
   * required base field, so the required/optional split still applies to
   * the user entity type like any other.
   */
  public function testUserFormatDescriptionPageSeparatesRequiredFromOptional(): void {
    $form = $this->form->buildForm([], new FormState(), 'user', 'user');

    $required_options = $form['table_required']['#options'];
    $optional_options = $form['table_optional']['#options'];

    $this->assertArrayHasKey('name', $required_options);
    $this->assertArrayNotHasKey('communities', $required_options);
    $this->assertArrayNotHasKey('protocols', $required_options);
    $this->assertEmpty(array_intersect_key($required_options, $optional_options));
  }

  /**
   * The Roles field's description clarifies that "Authenticated user" is
   * always granted automatically, since Drupal core computes it dynamically
   * for every account (User::getRoles()) regardless of what's mapped here.
   */
  public function testRolesFieldDescriptionExplainsAuthenticatedIsAutomatic(): void {
    $form = $this->form->buildForm([], new FormState(), 'user', 'user');

    $optional_options = $form['table_optional']['#options'];
    $this->assertArrayHasKey('roles', $optional_options);
    $this->assertStringContainsString('automatically receives the "Authenticated user" role', (string) $optional_options['roles']['description']);
  }

  /**
   * A user list field whose options come from a callback renders (#3022).
   *
   * The notification preference fields mukurtu_notifications adds to user
   * accounts are list_string fields with an allowed_values_function and an
   * empty allowed_values setting. The format description read only the
   * setting, so its '%value' placeholder was NULL, and rendering the table
   * fatally errored in Html::escape(). Building the form alone doesn't
   * trigger it, so this renders the whole form.
   */
  public function testUserListFieldWithAllowedValuesFunctionRenders(): void {
    $this->enableModules(['mukurtu_import_list_test']);
    FieldStorageConfig::create([
      'field_name' => 'field_list_callback',
      'entity_type' => 'user',
      'type' => 'list_string',
      'cardinality' => 1,
      'settings' => [
        'allowed_values' => [],
        'allowed_values_function' => 'mukurtu_import_list_test_allowed_values',
      ],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_list_callback',
      'entity_type' => 'user',
      'bundle' => 'user',
      'label' => 'List callback',
    ])->save();

    $form = $this->container->get('form_builder')
      ->getForm(ImportFieldDescriptionListForm::class, 'user', 'user');
    $html = (string) $this->container->get('renderer')->renderInIsolation($form);

    $this->assertStringContainsString('List callback', $html);
    $this->assertStringContainsString('immediate', $html);
  }

}
