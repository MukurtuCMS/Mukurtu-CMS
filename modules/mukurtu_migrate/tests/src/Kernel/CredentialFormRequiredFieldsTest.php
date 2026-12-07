<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_migrate\Kernel;

use Drupal\Core\Database\Database;
use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mukurtu_migrate\Form\CredentialForm;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that the migration form checks its database fields on the server.
 *
 * The database name, username and password are required only through
 * #states. Once enable_html5_validation is FALSE the browser no longer
 * enforces that, so an empty field used to reach the connection attempt and
 * fail with a vague "Failed to connect" error.
 *
 * @see https://github.com/MukurtuCMS/Mukurtu-CMS/issues/2468
 */
#[Group('mukurtu_migrate')]
class CredentialFormRequiredFieldsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'migrate',
    'migrate_drupal_ui',
    'search_api',
    'mukurtu_migrate',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // CredentialForm::buildForm() only builds its fields on the wizard's
    // 'credential' step.
    \Drupal::service('tempstore.private')
      ->get('mukurtu_migrate')
      ->set('step', 'credential');
    RecordingCredentialForm::$connectionAttempts = 0;
  }

  /**
   * Returns the form's key for a driver, such as the mysql driver's namespace.
   */
  protected function driverKey(string $driver): string {
    // The installable list depends on install.inc, as in the form itself.
    include_once DRUPAL_ROOT . '/core/includes/install.inc';
    foreach (array_keys(Database::getDriverList()->getInstallableList()) as $key) {
      if ($key === $driver || str_ends_with($key, '\\' . $driver)) {
        return $key;
      }
    }
    $this->markTestSkipped("The $driver database driver is not available here.");
  }

  /**
   * Submits the form for a driver with the given settings.
   *
   * @return array<string, string>
   *   The form errors, keyed by element name, as plain strings.
   */
  protected function submit(string $driver, array $settings): array {
    $form_state = (new FormState())->setValues([
      'driver' => $driver,
      $driver => $settings,
      'op' => 'Review migration',
    ]);
    \Drupal::formBuilder()->submitForm(RecordingCredentialForm::class, $form_state);
    return array_map('strval', $form_state->getErrors());
  }

  /**
   * Provides drivers, and the titles of their required fields.
   */
  public static function driverProvider(): array {
    return [
      'MySQL' => [
        'mysql',
        [
          'database' => 'Database name',
          'username' => 'Database username',
          'password' => 'Database password',
        ],
      ],
      'SQLite' => ['sqlite', ['database' => 'Database file']],
    ];
  }

  /**
   * Tests that empty required fields are named, and stop the connection.
   */
  #[DataProvider('driverProvider')]
  public function testEmptyRequiredFieldsAreRejected(string $driver, array $required): void {
    $key = $this->driverKey($driver);
    $errors = $this->submit($key, ['database' => '', 'username' => '', 'password' => '']);

    foreach ($required as $field => $title) {
      $this->assertSame("$title field is required.", $errors["$key][$field"] ?? NULL);
    }
    $this->assertCount(count($required), array_filter($errors, fn ($error) => str_ends_with($error, 'field is required.')), 'Only fields the driver has are required.');
    $this->assertSame(0, RecordingCredentialForm::$connectionAttempts, 'No connection is attempted while a required field is empty.');
  }

  /**
   * Tests that filled-in fields go on to the connection attempt.
   */
  #[DataProvider('driverProvider')]
  public function testFilledFieldsAttemptConnection(string $driver): void {
    $key = $this->driverKey($driver);
    $errors = $this->submit($key, ['database' => 'mukurtu3', 'username' => 'user', 'password' => 'secret']);

    $this->assertSame(1, RecordingCredentialForm::$connectionAttempts);
    $this->assertStringContainsString('Failed to connect to your database server', $errors["$key][database"] ?? '');
  }

}

/**
 * A CredentialForm that records connection attempts instead of connecting.
 *
 * It also stubs siteHasContent(), for the same reason as
 * CredentialFormLandingPageDefaultTest: the constructor queries entity types
 * this test doesn't install.
 */
class RecordingCredentialForm extends CredentialForm {

  /**
   * How many times the form tried to connect to the source database.
   */
  public static int $connectionAttempts = 0;

  /**
   * {@inheritdoc}
   */
  protected function siteHasContent() {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  protected function getConnection(array $database) {
    static::$connectionAttempts++;
    throw new \RuntimeException('Connections are not made in this test.');
  }

}
