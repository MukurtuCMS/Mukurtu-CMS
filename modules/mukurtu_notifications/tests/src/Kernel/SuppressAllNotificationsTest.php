<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_notifications\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\message\Entity\MessageTemplate;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests turning off every notification with 'mukurtu_notifications_suppress_all'.
 *
 * The Mukurtu 3 migration turns notifications off while it saves migrated
 * content, accounts and memberships, which aren't new activity.
 *
 * @see _mukurtu_notifications_all_suppressed()
 * @see \Drupal\mukurtu_migrate\Batch\MukurtuMigrateImportBatch::run()
 */
#[Group('mukurtu_notifications')]
class SuppressAllNotificationsTest extends KernelTestBase {

  /**
   * Disabled for the same reason as in NewAccountCreatedRecipientsTest.
   *
   * {@inheritdoc}
   */
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'comment',
    'field',
    'field_group',
    'file',
    'filter',
    'flag',
    'geofield',
    'image',
    'layout_builder',
    'leaflet',
    'media',
    'message',
    'message_notify',
    'message_subscribe',
    'message_subscribe_email',
    'message_ui',
    'node',
    'og',
    'options',
    'system',
    'taxonomy',
    'text',
    'user',
    'views',
    'mukurtu_collection',
    'mukurtu_core',
    'mukurtu_notifications',
    'mukurtu_protocol',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $module_path = \Drupal::service('extension.list.module')->getPath('mukurtu_notifications');
    require_once $module_path . '/mukurtu_notifications.install';

    $this->installEntitySchema('user');
    $this->installEntitySchema('message');
    $this->installEntitySchema('og_membership');
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('system', ['sequences']);

    $this->installConfig(['message']);
    mukurtu_notifications_create_field_notify_email_categories();

    // Create only the templates and fields this test needs. See
    // NewAccountCreatedRecipientsTest::setUp() for why the module's own
    // config isn't installed.
    foreach (['mukurtu_new_user_account_created', 'mukurtu_new_user_registration'] as $template) {
      MessageTemplate::create(['template' => $template, 'label' => $template])->save();
    }
    FieldStorageConfig::create([
      'field_name' => 'field_title',
      'entity_type' => 'message',
      'type' => 'string',
    ])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_user',
      'entity_type' => 'message',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'user'],
    ])->save();
    foreach (['mukurtu_new_user_account_created', 'mukurtu_new_user_registration'] as $template) {
      foreach (['field_title', 'field_user'] as $field_name) {
        FieldConfig::create([
          'field_name' => $field_name,
          'entity_type' => 'message',
          'bundle' => $template,
        ])->save();
      }
    }

    // Keep the real test users from being uid 1.
    User::create(['name' => 'throwaway'])->save();

    Role::create(['id' => 'authenticated', 'label' => 'Authenticated'])->save();
    Role::create(['id' => 'mukurtu_manager', 'label' => 'Mukurtu Manager'])->save();
    $manager = User::create(['name' => 'manager', 'status' => 1]);
    $manager->addRole('mukurtu_manager');
    $manager->save();
  }

  /**
   * Turns every notification off or back on.
   */
  protected function setSuppressed(bool $suppressed): void {
    $flag = &drupal_static('mukurtu_notifications_suppress_all', FALSE);
    $flag = $suppressed;
  }

  /**
   * Counts the messages created from a template.
   */
  protected function countMessages(string $template): int {
    return count(\Drupal::entityTypeManager()
      ->getStorage('message')
      ->loadByProperties(['template' => $template]));
  }

  /**
   * Tests that a notification sent directly creates no message while off.
   */
  public function testDirectNotificationIsSkipped(): void {
    $new_user = User::create(['name' => 'new_user', 'status' => 1]);
    $new_user->save();

    $this->setSuppressed(TRUE);
    mukurtu_notifications_notify_new_account_created($new_user, []);
    $this->assertSame(0, $this->countMessages('mukurtu_new_user_account_created'));

    $this->setSuppressed(FALSE);
    mukurtu_notifications_notify_new_account_created($new_user, []);
    $this->assertSame(1, $this->countMessages('mukurtu_new_user_account_created'), 'The manager is notified once notifications are back on.');
  }

  /**
   * Tests that a notification sent from an entity hook is skipped while off.
   */
  public function testHookNotificationIsSkipped(): void {
    // A blocked account notifies managers that it's waiting for approval.
    $this->setSuppressed(TRUE);
    User::create(['name' => 'migrated_blocked_user', 'status' => 0])->save();
    $this->assertSame(0, $this->countMessages('mukurtu_new_user_registration'));

    $this->setSuppressed(FALSE);
    User::create(['name' => 'new_blocked_user', 'status' => 0])->save();
    $this->assertSame(1, $this->countMessages('mukurtu_new_user_registration'), 'The manager is notified once notifications are back on.');
  }

}
