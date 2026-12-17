<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_import\Kernel;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\migrate\MigrateException;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\Row;
use Drupal\mukurtu_import\Controller\ImportLogController;
use Drupal\mukurtu_import\Form\ImportBaseForm;
use Drupal\mukurtu_import\ImportBatchExecutable;
use Symfony\Component\Validator\ConstraintViolation;

/**
 * Tests that import row messages record the language they're in (#2972).
 *
 * Mukurtu ships no translations, so a message is in the importer's language
 * only when that language has a translation for it. Pages mark a message
 * with its language only when it differs from the page's.
 */
class ImportMessageLanguageTest extends MukurtuImportTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['language', 'locale'];

  /**
   * A message with a Spanish translation.
   */
  protected const TRANSLATED = 'The Administrator role cannot be assigned via import.';

  /**
   * Its Spanish translation.
   */
  protected const SPANISH = 'El rol de administrador no se puede asignar mediante importación.';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('locale', ['locales_source', 'locales_target', 'locales_location', 'locale_file']);
    $this->installSchema('mukurtu_import', ['mukurtu_import_log']);
    $this->installConfig(['language', 'locale']);
    ConfigurableLanguage::createFromLangcode('es')->save();

    $storage = $this->container->get('locale.storage');
    $translations = [
      self::TRANSLATED => self::SPANISH,
      '"@value" is not a valid Account Status. Use Active, Blocked, or Pending.' => '"@value" no es un estado de cuenta válido. Usa Active, Blocked o Pending.',
    ];
    foreach ($translations as $source_string => $translation) {
      $source = $storage->createString(['source' => $source_string])->save();
      $storage->createTranslation([
        'lid' => $source->lid,
        'language' => 'es',
        'translation' => $translation,
      ])->save();
    }
  }

  /**
   * Makes Spanish the language messages are translated into.
   */
  protected function useSpanish(): void {
    // The language manager was built before Spanish existed, so it takes the
    // current language from the default language service. t() uses the
    // language a request sets on the translation manager.
    $this->config('system.site')->set('default_langcode', 'es')->save();
    $this->container->get('language.default')->set(ConfigurableLanguage::load('es'));
    $this->container->get('language_manager')->reset();
    $this->container->get('string_translation')->setDefaultLangcode('es');
    $this->container->get('string_translation')->reset();
  }

  /**
   * Gets the message language service.
   */
  protected function service(): object {
    return $this->container->get('mukurtu_import.message_language');
  }

  /**
   * A message is in the importer's language only if it was translated.
   */
  public function testRenderedMessagesRecordTheirLanguage(): void {
    $this->useSpanish();
    $service = $this->service();

    // phpcs:ignore Drupal.Semantics.FunctionT.NotLiteralString
    $translated = $service->render(new TranslatableMarkup(self::TRANSLATED));
    $untranslated = $service->render(new TranslatableMarkup('Project "@project" not found in "@value".', [
      '@project' => 'Ama\'s',
      '@value' => 'x',
    ]));

    $this->assertSame(self::SPANISH, $translated);
    // Placeholders are decoded, since row messages are escaped when shown.
    $this->assertSame('Project "Ama\'s" not found in "x".', $untranslated);
    $this->assertSame(['es', 'en', 'en'], $service->langcodes("$translated\n$untranslated\nFrom another module"));
  }

  /**
   * An English site's messages are English.
   */
  public function testEnglishSiteMessagesAreEnglish(): void {
    // phpcs:ignore Drupal.Semantics.FunctionT.NotLiteralString
    $text = $this->service()->render(new TranslatableMarkup(self::TRANSLATED));
    $this->assertSame(self::TRANSLATED, $text);
    $this->assertSame(['en'], $this->service()->langcodes($text));
  }

  /**
   * A validation line takes the language of its violation's message.
   */
  public function testViolationLines(): void {
    $this->useSpanish();
    $service = $this->service();

    // Translated, as DrupalTranslator gives them.
    // phpcs:ignore Drupal.Semantics.FunctionT.NotLiteralString
    $translated = new ConstraintViolation(new TranslatableMarkup(self::TRANSLATED), self::TRANSLATED, [], NULL, 'title', NULL);
    // Untranslated, with a Symfony placeholder.
    $template = 'This value is too long. It should have {{ limit }} characters or less.';
    $untranslated = new ConstraintViolation('This value is too long. It should have <em class="placeholder">5</em> characters or less.', $template, ['{{ limit }}' => '5'], NULL, 'title', NULL);

    $service->recordViolation('Title: ' . self::SPANISH, $translated);
    $service->recordViolation('Title: This value is too long. It should have <em class="placeholder">5</em> characters or less.', $untranslated);
    $this->assertSame(['es', 'en'], $service->langcodes('Title: ' . self::SPANISH . "\nTitle: This value is too long. It should have <em class=\"placeholder\">5</em> characters or less."));
  }

  /**
   * The batch keeps each message's languages for the results page and log.
   */
  public function testFinishedBatchStoresLanguages(): void {
    $results = [
      'test_migration' => [
        '@numitems' => 1,
        '@created' => 0,
        '@updated' => 0,
        '@failures' => 1,
        '@ignored' => 0,
        '@name' => 'test_migration',
        'messages' => [
          (object) [
            'src__record_number' => 2,
            'message' => self::SPANISH . "\nSecond line",
            'langcodes' => ['es', 'en'],
          ],
        ],
      ],
    ];
    ImportBatchExecutable::batchFinishedImport(TRUE, $results, []);

    $messages = $this->container->get('tempstore.private')->get('mukurtu_import')->get('batch_results_messages');
    // The stored text is unchanged, with the row and languages beside it.
    $this->assertSame('Row 3: ' . self::SPANISH . "\nSecond line", $messages[0]['message']);
    $this->assertSame(3, $messages[0]['row']);
    $this->assertSame(self::SPANISH . "\nSecond line", $messages[0]['text']);
    $this->assertSame(['es', 'en'], $messages[0]['langcodes']);

    $log = $this->container->get('database')->select('mukurtu_import_log', 'l')->fields('l', ['details'])->execute()->fetchField();
    $details = json_decode($log, TRUE);
    $this->assertSame(['es', 'en'], $details[0]['langcodes']);
  }

  /**
   * Only lines in another language than the page's are marked.
   */
  public function testResultsPageMarksOtherLanguages(): void {
    $lines = array_map('strval', ImportBaseForm::formatImportMessageLines([
      'message' => 'unused',
      'row' => 3,
      'text' => self::SPANISH . "\nTitle: <em class=\"placeholder\">x</em> <b>bold</b>",
      'langcodes' => ['es', 'en'],
    ]));
    $this->assertSame([
      'Row 3: <span lang="es">' . self::SPANISH . '</span>',
      'Title: <em class="placeholder">x</em> bold',
    ], $lines);

    // A Spanish page marks the English line instead.
    $this->useSpanish();
    $lines = array_map('strval', ImportBaseForm::formatImportMessageLines([
      'message' => 'unused',
      'row' => NULL,
      'text' => self::SPANISH . "\nEnglish line",
      'langcodes' => ['es', 'en'],
    ]));
    $this->assertSame([self::SPANISH, '<span lang="en">English line</span>'], $lines);

    // Messages stored before #2972 are shown as they were.
    $lines = array_map('strval', ImportBaseForm::formatImportMessageLines(['message' => "Row 2: Old\nSecond"]));
    $this->assertSame(['Row 2: Old', 'Second'], $lines);
  }

  /**
   * The import log marks failed-row lines in another language.
   */
  public function testImportLogMarksOtherLanguages(): void {
    $controller = ImportLogController::create($this->container);
    $method = new \ReflectionMethod($controller, 'buildFailedTable');
    $table = $method->invoke($controller, [
      ['source_id' => 3, 'message' => self::SPANISH . "\nEnglish line", 'langcodes' => ['es', 'en']],
      ['source_id' => 4, 'message' => 'Logged before #2972'],
    ]);

    $items = $table['#rows'][0][1]['data']['#items'];
    $this->assertSame(['lang' => 'es'], $items[0]['#wrapper_attributes']);
    $this->assertArrayNotHasKey('#wrapper_attributes', $items[1]);
    $this->assertArrayNotHasKey('#wrapper_attributes', $table['#rows'][1][1]['data']['#items'][0]);

    $html = (string) $this->container->get('renderer')->renderInIsolation($table);
    $this->assertStringContainsString('<li lang="es">' . self::SPANISH . '</li>', $html);
  }

  /**
   * A row error from an import plugin records its language.
   */
  public function testPluginRowErrorRecordsLanguage(): void {
    $plugin = $this->container->get('plugin.manager.migrate.process')->createInstance('mukurtu_account_status_lookup', []);
    $executable = $this->createMock(MigrateExecutableInterface::class);
    $expected_messages = [
      'en' => '"Ama\'s" is not a valid Account Status. Use Active, Blocked, or Pending.',
      'es' => '"Ama\'s" no es un estado de cuenta válido. Usa Active, Blocked o Pending.',
    ];
    foreach ($expected_messages as $langcode => $expected) {
      if ($langcode === 'es') {
        $this->useSpanish();
      }
      try {
        $plugin->transform('Ama\'s', $executable, new Row(), 'status');
        $this->fail('An unknown account status was accepted.');
      }
      catch (MigrateException $e) {
        $this->assertSame($expected, $e->getMessage());
        $this->assertSame([$langcode], $this->service()->langcodes($e->getMessage()));
      }
    }
  }

}
