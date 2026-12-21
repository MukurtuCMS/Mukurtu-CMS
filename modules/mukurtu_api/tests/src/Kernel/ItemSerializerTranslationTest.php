<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_api\Kernel;

use Drupal\Core\Language\Language;
use Drupal\Core\Language\LanguageInterface;
use Drupal\language\Entity\ConfigurableLanguage;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that documents use the request's language, with fallback (#2899).
 */
#[Group('mukurtu_api')]
final class ItemSerializerTranslationTest extends ProtocolFixturesKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'language',
    'content_translation',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // 'en' isn't a real language entity until it's created, and the site
    // isn't multilingual without it.
    foreach (['en', 'es', 'fr'] as $langcode) {
      ConfigurableLanguage::createFromLangcode($langcode)->save();
    }
    $translation_manager = $this->container->get('content_translation.manager');
    $translation_manager->setEnabled('node', 'thing', TRUE);
    $translation_manager->setEnabled('taxonomy_term', 'keywords', TRUE);
    $translation_manager->setEnabled('paragraph', 'text_block', TRUE);
    // The fixtures were loaded before the languages existed.
    $entity_type_manager = $this->container->get('entity_type.manager');
    foreach (['open_term', 'open_paragraph', 'open_node'] as $key) {
      $entity = $this->fixtures[$key];
      $this->fixtures[$key] = $entity_type_manager->getStorage($entity->getEntityTypeId())->loadUnchanged($entity->id());
    }

    $term = $this->fixtures['open_term'];
    $term->addTranslation('es', ['name' => 'Término público'])->save();
    $paragraph = $this->fixtures['open_paragraph'];
    $paragraph->addTranslation('es', ['field_text' => 'Párrafo público'])->save();
    $node = $this->fixtures['open_node'];
    $node->addTranslation('es', ['title' => 'Nodo público'] + $node->toArray())->save();
  }

  /**
   * A translated item comes in the request's language.
   */
  public function testTranslatedItem(): void {
    $this->setContentLanguage('es');
    [$document, $cacheability] = $this->document('open_node', $this->outsider);
    $this->assertSame('es', $document['langcode']);
    $this->assertSame('Nodo público', $document['title']);
    $this->assertSame('Término público', $this->field($document, 'field_test_keywords')['value'][0]['name']);
    $this->assertSame('es', $this->field($document, 'field_test_keywords')['value'][0]['langcode']);
    $blocks = $this->field($document, 'field_test_blocks')['value'];
    $this->assertSame(['Párrafo público'], $blocks[0]['fields'][0]['value']);
    $this->assertSame('es', $blocks[0]['langcode']);
    $this->assertContains('languages:language_content', $cacheability->getCacheContexts());
  }

  /**
   * An item with no translation in the request's language falls back.
   */
  public function testFallsBackToOriginal(): void {
    $this->setContentLanguage('fr');
    [$document] = $this->document('open_node', $this->outsider);
    $this->assertSame('en', $document['langcode']);
    $this->assertSame('Public node', $document['title']);
    $this->assertSame('Public term', $this->field($document, 'field_test_keywords')['value'][0]['name']);
  }

  /**
   * Each part falls back on its own: a translated item, an untranslated term.
   */
  public function testPartsFallBackSeparately(): void {
    $this->fixtures['open_term']->removeTranslation('es');
    $this->fixtures['open_term']->save();

    $this->setContentLanguage('es');
    [$document] = $this->document('open_node', $this->outsider);
    $this->assertSame('Nodo público', $document['title']);
    $this->assertSame('Public term', $this->field($document, 'field_test_keywords')['value'][0]['name']);
    // The term says it's in English, so the app can mark it inside a
    // Spanish document.
    $this->assertSame('es', $document['langcode']);
    $this->assertSame('en', $this->field($document, 'field_test_keywords')['value'][0]['langcode']);
  }

  /**
   * An unpublished translation falls back to a published one, as on the site.
   *
   * Each translation has its own published status. Content translation
   * skips an unpublished translation the person can't view, and the
   * serializer then checks access on the translation it got.
   */
  public function testUnpublishedTranslationFallsBack(): void {
    $term = $this->fixtures['open_term'];
    $term->getTranslation('es')->setUnpublished()->save();

    $this->setContentLanguage('es');
    [$document] = $this->document('open_node', $this->outsider);
    $this->assertSame('Nodo público', $document['title']);
    $this->assertSame('Public term', $this->field($document, 'field_test_keywords')['value'][0]['name']);
    $this->assertStringNotContainsString('Término público', json_encode($document));
  }

  /**
   * Sets the negotiated content language.
   *
   * A Kernel test has no request to negotiate from, and the language manager
   * has no public setter for it.
   */
  private function setContentLanguage(string $langcode): void {
    $language_manager = $this->container->get('language_manager');
    $property = new \ReflectionProperty($language_manager, 'negotiatedLanguages');
    $property->setValue($language_manager, [LanguageInterface::TYPE_CONTENT => new Language(['id' => $langcode])]);
  }

}
