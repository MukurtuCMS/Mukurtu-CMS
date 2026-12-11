<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_multipage_items\Kernel;

use Drupal\mukurtu_multipage_items\Form\MultipageItemConfigForm;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests which content types the multipage items settings form offers.
 */
#[Group('mukurtu_multipage_items')]
class MultipageItemConfigFormTest extends MultipageItemTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // The base class already creates 'collection' and 'page'.
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    NodeType::create(['type' => 'landing_page', 'name' => 'Landing page'])->save();
    NodeType::create(['type' => 'digital_heritage', 'name' => 'Digital Heritage'])->save();
    NodeType::create(['type' => 'custom_type', 'name' => 'Custom type'])->save();
  }

  /**
   * Builds the settings form.
   */
  protected function buildConfigForm(): array {
    return $this->container->get('form_builder')->getForm(MultipageItemConfigForm::class);
  }

  /**
   * Unsupported types are hidden; other types, custom ones included, are not.
   */
  public function testUnsupportedBundlesHidden(): void {
    $options = array_keys($this->buildConfigForm()['bundles_config']['#options']);
    $this->assertContains('digital_heritage', $options);
    $this->assertContains('collection', $options);
    $this->assertContains('custom_type', $options);
    $this->assertNotContains('article', $options);
    $this->assertNotContains('page', $options);
    $this->assertNotContains('landing_page', $options);
  }

  /**
   * An unsupported type that is already enabled stays visible.
   */
  public function testEnabledUnsupportedBundleShown(): void {
    $this->config('mukurtu_multipage_items.settings')
      ->set('bundles_config', [
        'digital_heritage' => TRUE,
        'article' => TRUE,
      ])
      ->save();

    $options = array_keys($this->buildConfigForm()['bundles_config']['#options']);
    $this->assertContains('article', $options);
    $this->assertNotContains('page', $options);
    $this->assertNotContains('landing_page', $options);
  }

  /**
   * An unsupported type already used as a page stays visible and locked.
   */
  public function testInUseUnsupportedBundleShownAndLocked(): void {
    $node = Node::create([
      'type' => 'page',
      'title' => 'A page',
      'status' => TRUE,
      'uid' => $this->currentUser->id(),
    ]);
    $node->save();
    $mpi = $this->buildMultipageItem('MPI with a page');
    $mpi->set('field_pages', [$node->id()]);
    $mpi->save();

    $form = $this->buildConfigForm();
    $this->assertArrayHasKey('page', $form['bundles_config']['#options']);
    $this->assertTrue($form['bundles_config']['page']['#disabled']);
    $this->assertNotContains('article', array_keys($form['bundles_config']['#options']));
  }

}
