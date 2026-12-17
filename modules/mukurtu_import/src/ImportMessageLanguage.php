<?php

declare(strict_types=1);

namespace Drupal\mukurtu_import;

use Drupal\Component\Utility\Html;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\StringTranslation\TranslationInterface;
use Symfony\Component\Validator\ConstraintViolationInterface;

/**
 * Records which language each import row message is in (#2972).
 *
 * Row messages are translated into the importer's language when the row
 * runs, and stored as text. Mukurtu ships no translations, so most messages
 * stay in English even when the importer's language isn't. Each message is
 * therefore rendered in English too: if the two match, it's English,
 * otherwise it's in the importer's language. The results page and import log
 * use this to mark text that isn't in the page's language.
 *
 * Messages are recorded for the request that renders them, which is the
 * batch request that runs the row and collects its messages.
 */
class ImportMessageLanguage {

  /**
   * Language codes of the messages rendered in this request, keyed by text.
   *
   * @var array<string, string>
   */
  protected array $langcodes = [];

  public function __construct(
    protected LanguageManagerInterface $languageManager,
    protected TranslationInterface $translation,
  ) {}

  /**
   * Renders a translated message as row message text and records its language.
   *
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $message
   *   The message.
   *
   * @return string
   *   Plain text. Row messages are escaped when shown, so what t() escaped is
   *   decoded.
   */
  public function render(TranslatableMarkup $message): string {
    $text = Html::decodeEntities((string) $message);
    $this->langcodes[trim($text)] = $this->langcodeOf($message);
    return $text;
  }

  /**
   * Records the language of a validation message line.
   *
   * @param string $line
   *   The line as shown, which may start with the field's label.
   * @param \Symfony\Component\Validator\ConstraintViolationInterface $violation
   *   The violation the line reports.
   *
   * @return string
   *   The line.
   */
  public function recordViolation(string $line, ConstraintViolationInterface $violation): string {
    $message = $violation->getMessage();
    if (!$message instanceof TranslatableMarkup) {
      // Rebuilt from its template, so it can be rendered in English too.
      // Symfony's "{{ name }}" placeholders become Drupal's "%name".
      $template = $violation->getMessageTemplate();
      $arguments = [];
      foreach ($violation->getParameters() as $key => $value) {
        if (is_object($value) && !$value instanceof \Stringable) {
          continue;
        }
        if (str_starts_with($key, '{{ ') && str_ends_with($key, ' }}')) {
          $placeholder = '%' . substr($key, 3, -3);
          $template = str_replace($key, $placeholder, $template);
          $key = $placeholder;
        }
        $arguments[$key] = (string) $value;
      }
      // phpcs:ignore Drupal.Semantics.FunctionT.NotLiteralString
      $message = new TranslatableMarkup($template, $arguments, [], $this->translation);
      if ((string) $message !== (string) $violation->getMessage()) {
        // The template didn't produce the message, so its language is
        // unknown: the importer's language is the likelier one.
        $this->langcodes[trim($line)] = $this->currentLangcode();
        return $line;
      }
    }
    $this->langcodes[trim($line)] = $this->langcodeOf($message);
    return $line;
  }

  /**
   * Gets the language a translated message rendered in.
   */
  protected function langcodeOf(TranslatableMarkup $message): string {
    // phpcs:disable Drupal.Semantics.FunctionT.NotLiteralString
    $english = new TranslatableMarkup(
      $message->getUntranslatedString(),
      $message->getArguments(),
      ['langcode' => 'en'] + $message->getOptions(),
      $this->translation,
    );
    // phpcs:enable Drupal.Semantics.FunctionT.NotLiteralString
    return (string) $message === (string) $english ? 'en' : ($message->getOption('langcode') ?: $this->currentLangcode());
  }

  /**
   * Gets the language of each line of a row message.
   *
   * @param string $message
   *   A row message, with one line per problem.
   *
   * @return string[]
   *   A language code per non-empty line. Lines not recorded in this request,
   *   such as ones from other modules, count as English.
   */
  public function langcodes(string $message): array {
    $langcodes = [];
    foreach (array_filter(explode("\n", $message), fn($line) => trim($line) !== '') as $line) {
      $langcodes[] = $this->langcodes[trim($line)] ?? 'en';
    }
    return $langcodes;
  }

  /**
   * Gets the language messages are translated into in this request.
   */
  protected function currentLangcode(): string {
    return $this->languageManager->getCurrentLanguage(LanguageInterface::TYPE_INTERFACE)->getId();
  }

}
