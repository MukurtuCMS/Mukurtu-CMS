<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_community_records\Kernel;

use Drupal\mukurtu_community_records\Form\MukurtuCommunityRecordSettingsForm;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests which content types the community records settings form offers.
 */
#[Group('mukurtu_community_records')]
class CommunityRecordSettingsFormTest extends CommunityRecordTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // The base class already creates 'page' and a custom 'basic_page'.
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    NodeType::create(['type' => 'landing_page', 'name' => 'Landing page'])->save();
    NodeType::create(['type' => 'digital_heritage', 'name' => 'Digital Heritage'])->save();

    $this->config('mukurtu_community_records.settings')
      ->set('allowed_community_record_bundles', ['digital_heritage'])
      ->save();
  }

  /**
   * Returns the bundle options the settings form offers.
   */
  protected function getOptions(): array {
    $form = $this->container->get('form_builder')->getForm(MukurtuCommunityRecordSettingsForm::class);
    return array_keys($form['community_record_enabled_bundles']['#options']);
  }

  /**
   * Unsupported types are hidden; other types, custom ones included, are not.
   */
  public function testUnsupportedBundlesHidden(): void {
    $options = $this->getOptions();
    $this->assertContains('digital_heritage', $options);
    $this->assertContains('basic_page', $options);
    $this->assertNotContains('article', $options);
    $this->assertNotContains('page', $options);
    $this->assertNotContains('landing_page', $options);
  }

  /**
   * An unsupported type that is already enabled stays visible.
   */
  public function testEnabledUnsupportedBundleShown(): void {
    $this->config('mukurtu_community_records.settings')
      ->set('allowed_community_record_bundles', ['digital_heritage', 'article'])
      ->save();

    $options = $this->getOptions();
    $this->assertContains('article', $options);
    $this->assertNotContains('page', $options);
    $this->assertNotContains('landing_page', $options);
  }

}
