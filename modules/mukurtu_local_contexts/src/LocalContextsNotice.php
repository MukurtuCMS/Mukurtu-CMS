<?php

namespace Drupal\mukurtu_local_contexts;

class LocalContextsNotice extends LocalContextsHubBase
{
  protected $title;
  protected $privacy;
  protected $valid;
  protected $project_id;
  protected $type;
  protected $display;
  public $name;
  public $img_url;
  public $svg_url;
  public $default_text;
  public $locale;
  public $language;
  public $translations;

  public function __construct($id)
  {
    parent::__construct();
    list($this->project_id, $this->type, $this->display) = explode(':', $id);
    $this->load();
  }

  protected function load()
  {
    $query = $this->db->select('mukurtu_local_contexts_notices', 'n')
      ->condition('n.project_id', $this->project_id)
      ->condition('n.type', $this->type)
      ->fields('n', ['name', 'img_url', 'svg_url', 'default_text', 'locale', 'language']);
    $result = $query->execute();

    $notice = $result->fetchAssoc();
    $this->valid = $notice !== FALSE;
    $this->name = $notice['name'] ?? '';
    $this->img_url = $notice['img_url'] ?? NULL;
    $this->svg_url = $notice['svg_url'] ?? NULL;
    $this->default_text = $notice['default_text'] ?? '';
    $this->locale = $notice['locale'] ?? NULL;
    $this->language = $notice['language'] ?? NULL;

    $tQuery = $this->db->select('mukurtu_local_contexts_notice_translations', 't')
      ->condition('t.project_id', $this->project_id)
      ->condition('t.type', $this->type)
      ->fields('t', ['locale', 'language', 'name', 'text']);
    $tResult = $tQuery->execute();

    $this->translations = $this->indexTranslations($tResult->fetchAll(\PDO::FETCH_ASSOC));
  }

  /**
   * Whether the notice exists on this site.
   *
   * @return bool
   *   TRUE when its record was found.
   */
  public function isValid(): bool {
    return (bool) $this->valid;
  }

}
