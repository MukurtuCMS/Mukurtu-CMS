<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_core\Kernel;

use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Form\FormState;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that heavy editing libraries load only where they are used.
 *
 * The map widget (Leaflet + Geoman), the Tagify overrides and the jQuery UI
 * dialog used to be attached to every page, including pages anonymous
 * visitors see, which cost slow connections hundreds of kilobytes.
 *
 * @see mukurtu_core_page_attachments()
 * @see mukurtu_core_library_info_alter()
 * @see \Drupal\mukurtu_core\Plugin\Field\FieldWidget\GeofieldMukurtuWidget::formElement()
 */
#[Group('mukurtu_core')]
class GlobalLibraryScopingTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'entity_test',
    'geofield',
    'leaflet',
    'tagify',
    'mukurtu_core',
  ];

  /**
   * Libraries that must not be attached to every page.
   */
  protected const SCOPED_LIBRARIES = [
    'mukurtu_core/mukurtu-leaflet-widget',
    'mukurtu_core/tagify-override',
  ];

  /**
   * Runs mukurtu_core_page_attachments() as the given account.
   */
  protected function pageAttachments(AccountInterface $account): array {
    $this->container->get('current_user')->setAccount($account);
    $attachments = [];
    mukurtu_core_page_attachments($attachments);
    return $attachments;
  }

  /**
   * Builds a mock authenticated account.
   */
  protected function authenticatedAccount(): AccountInterface {
    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn(2);
    $account->method('isAnonymous')->willReturn(FALSE);
    $account->method('isAuthenticated')->willReturn(TRUE);
    return $account;
  }

  /**
   * Anonymous pages get no map widget, Tagify overrides or dialog library.
   */
  public function testAnonymousPageAttachments(): void {
    $attachments = $this->pageAttachments(new AnonymousUserSession());
    $libraries = $attachments['#attached']['library'];

    foreach ([...self::SCOPED_LIBRARIES, 'core/drupal.dialog.ajax', 'mukurtu_core/modal-click-guard-ready'] as $library) {
      $this->assertNotContains($library, $libraries);
    }
    $this->assertArrayNotHasKey('html_head', $attachments['#attached']);
    $this->assertContains('mukurtu_core/form-disable-enter-submit', $libraries);
    $this->assertContains('user.roles:authenticated', $attachments['#cache']['contexts']);
  }

  /**
   * Logged-in users keep the dialog library and its click guard.
   */
  public function testAuthenticatedPageAttachments(): void {
    $attachments = $this->pageAttachments($this->authenticatedAccount());
    $libraries = $attachments['#attached']['library'];

    $this->assertContains('core/drupal.dialog.ajax', $libraries);
    $this->assertContains('mukurtu_core/modal-click-guard-ready', $libraries);
    $this->assertCount(2, $attachments['#attached']['html_head']);
    foreach (self::SCOPED_LIBRARIES as $library) {
      $this->assertNotContains($library, $libraries);
    }
    $this->assertContains('user.roles:authenticated', $attachments['#cache']['contexts']);
  }

  /**
   * The Tagify overrides load wherever the Tagify library loads.
   */
  public function testTagifyLibraryPullsInOverrides(): void {
    $library = $this->container->get('library.discovery')->getLibraryByName('tagify', 'tagify');
    $this->assertContains('mukurtu_core/tagify-override', $library['dependencies']);
  }

  /**
   * Every Leaflet map, including display maps, gets the focus outlines.
   */
  public function testLeafletMapsPullInFocusStyles(): void {
    $library = $this->container->get('library.discovery')->getLibraryByName('leaflet', 'leaflet-drupal');
    $this->assertContains('mukurtu_core/mukurtu-leaflet-focus', $library['dependencies']);
  }

  /**
   * The Mukurtu map widget attaches its own JavaScript.
   */
  public function testMapWidgetAttachesLibrary(): void {
    $this->installEntitySchema('entity_test');
    $definition = BaseFieldDefinition::create('geofield')
      ->setName('field_coverage')
      ->setLabel('Map Points')
      ->setTargetEntityTypeId('entity_test')
      ->setTargetBundle('entity_test');
    $widget = $this->container->get('plugin.manager.field.widget')->createInstance('geofield_mukurtu', [
      'field_definition' => $definition,
      'settings' => [],
      'third_party_settings' => [],
    ]);
    $items = $this->container->get('typed_data_manager')->create(
      $definition,
      NULL,
      'field_coverage',
      EntityTest::create()->getTypedData(),
    );
    $items->appendItem();

    $form = [];
    $element = $widget->formElement($items, 0, ['#field_parents' => [], '#title' => 'Map Points'], $form, (new FormState())->setUserInput([]));

    $this->assertContains('mukurtu_core/mukurtu-leaflet-widget', $element['#attached']['library']);
  }

}
