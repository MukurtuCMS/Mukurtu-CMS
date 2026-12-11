<?php

namespace Drupal\mukurtu_local_contexts;

use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\Cache;

class LocalContextsProject extends LocalContextsHubBase {

  /**
   * Sync status values.
   */
  const STATUS_ACTIVE = 'active';
  const STATUS_UNAUTHORIZED = 'unauthorized';
  const STATUS_FORBIDDEN = 'forbidden';
  const STATUS_NOT_FOUND = 'not_found';
  const STATUS_ERROR = 'error';

  /**
   * Statuses that block a project/label from being offered as a NEW
   * selection in field widgets. A generic STATUS_ERROR (e.g. a transient
   * network failure) deliberately does not block new selections.
   */
  const UNAVAILABLE_STATUSES = [
    self::STATUS_UNAUTHORIZED,
    self::STATUS_FORBIDDEN,
    self::STATUS_NOT_FOUND,
  ];

  /**
   * Cache tag prefix for a project's data, followed by the project ID.
   *
   * The data lives in the module's own tables, which no entity cache tag
   * covers, so anything rendered from it carries this tag and every write
   * invalidates it (#2938).
   */
  const CACHE_TAG_PREFIX = 'mukurtu_local_contexts_project:';

  /**
   * Cache tag for which projects the site, communities and protocols support.
   */
  const LIST_CACHE_TAG = 'mukurtu_local_contexts_project_list';

  /**
   * @var string The 36 character Local Contexts project ID.
   */
  protected $id;

  /**
   * @var string|null The title of the project.
   */
  protected ?string $title;

  /**
   * @var string|null The privacy setting of the project.
   */
  protected ?string $privacy;

  /**
   * @var int|null Timestamp of the last updated time.
   */
  protected ?int $updated;

  /**
   * @var bool Whether the project has been loaded from the API.
   */
  protected bool $valid;

  /**
   * @var string|null The last known sync status. One of the STATUS_*
   *   constants.
   */
  protected ?string $status;

  /**
   * @var string|null The last error/detail message from the hub, if any.
   */
  protected ?string $statusMessage;

  /**
   * @var int|null Timestamp of the last sync attempt (success or failure).
   */
  protected ?int $statusUpdated;

  /**
   * @var bool Whether the hub has marked this project as archived.
   */
  protected bool $archived;

  /**
   * @var int|null Timestamp when the current unbroken run of not_found
   *   sync results began. NULL if not currently in such a run.
   */
  protected ?int $notFoundSince;

  /**
   * @var int Count of consecutive cron sync attempts that have returned
   *   not_found for this project.
   */
  protected int $notFoundCount;

  public function __construct($id) {
    parent::__construct();
    $this->id = $id;
    $project = $this->load();
    $this->valid = $project !== FALSE;
    $this->title = $project['title'] ?? NULL;
    $this->privacy = $project['privacy'] ?? NULL;
    $this->updated = $project['updated'] ?? NULL;
    $this->status = $project['status'] ?? self::STATUS_ACTIVE;
    $this->statusMessage = $project['status_message'] ?? NULL;
    $this->statusUpdated = $project['status_updated'] ?? NULL;
    $this->archived = !empty($project['archived']);
    $this->notFoundSince = $project['not_found_since'] ?? NULL;
    $this->notFoundCount = (int) ($project['not_found_count'] ?? 0);
  }

  /**
   * Loads this Local Contexts project from the database by its LC ID.
   *
   * @return array|bool
   *   The title and privacy information if found. FALSE if not found.
   */
  protected function load() {
    $query = $this->db
      ->select('mukurtu_local_contexts_projects', 'project')
      ->condition('project.id', $this->id)
      ->fields('project', ['id', 'provider_id', 'title', 'privacy', 'updated', 'status', 'status_message', 'status_updated', 'archived', 'not_found_since', 'not_found_count']);
    $result = $query->execute();
    return $result->fetchAssoc();
  }

  /**
   * Updates the local copy of a project from the hub and updates the object.
   *
   * @param $api_key
   *   The API key to use for the fetch request.
   *
   * @return bool
   *   Whether the project was successfully fetched from the hub. Any errors
   *   can be retrieved from the getErrorMessage() method.
   */
  public function fetchFromHub($api_key) {
    $id = $this->id;
    $project = $this->lcApi->makeRequest("projects/{$id}", $api_key);
    $http_code = $this->lcApi->getStatusCode();

    if (!empty($project['unique_id'])) {
      // Update the object properties.
      $this->title = $project['title'];
      $this->privacy = $project['project_privacy'];
      $this->updated = $this->requestTime;
      $this->status = self::STATUS_ACTIVE;
      $this->statusMessage = NULL;
      $this->statusUpdated = $this->requestTime;
      // The exact field name for the hub's archive flag should be confirmed
      // against a live response; both known candidate names are checked.
      $this->archived = (bool) ($project['archived'] ?? $project['is_archived'] ?? FALSE);
      // A successful fetch means the project is not (or no longer) deleted,
      // so any not_found streak is over.
      $this->notFoundSince = NULL;
      $this->notFoundCount = 0;

      // Provider ID seems to sometimes be an array, sometimes a string.
      $provider_id = is_array($project['external_ids']['providers_id']) ? reset($project['external_ids']['providers_id']) : $project['external_ids']['providers_id'];

      // Update our local copy of this project.
      $projectFields = [
        'id' => $id,
        'provider_id' => $provider_id,
        'title' => $this->title,
        'privacy' => $this->privacy,
        'updated' => $this->updated,
        'status' => $this->status,
        'status_message' => $this->statusMessage,
        'status_updated' => $this->statusUpdated,
        'archived' => (int) $this->archived,
        'not_found_since' => $this->notFoundSince,
        'not_found_count' => $this->notFoundCount,
      ];

      $query = $this->db->update('mukurtu_local_contexts_projects')
        ->condition('id', $id)
        ->fields($projectFields);
      $result = $query->execute();

      // Project doesn't exist in our local copy, insert it.
      if (!$result) {
        $query = $this->db->insert('mukurtu_local_contexts_projects')->fields($projectFields);
        $query->execute();
        $prior_saved_labels = [];
        $prior_saved_notices = [];
      }
      else {
        // Get any existing saved tk labels, bc labels, and notices so we can
        // compare to the response from the hub and delete any that are no
        // longer there.
        $prior_saved_labels = array_merge($this->getLabels("tk"), $this->getLabels("bc"));
        $prior_saved_notices = $this->getNotices();
      }
      // Save the tk labels and their translations.
      if (isset($project['tk_labels'])) {
        $this->saveLabels($project['tk_labels'], "tk", $project['unique_id'], $prior_saved_labels);
        $this->saveLabelTranslations($project['tk_labels'], $project['unique_id']);
      }

      // Save the bc labels and their translations.
      if (isset($project['bc_labels'])) {
        $this->saveLabels($project['bc_labels'], "bc", $project['unique_id'], $prior_saved_labels);
        $this->saveLabelTranslations($project['bc_labels'], $project['unique_id']);
      }

      // Save the notices and their translations.
      if (isset($project['notice'])) {
        $this->saveNoticesAndTranslations($project['notice'], $project['unique_id'], $prior_saved_notices);
      }

      // Delete any saved tk, bc labels, notices, and their translations that
      // no longer exist. This must only ever happen on a genuinely
      // successful fetch, never on a failed one (see below).
      $this->deleteSavedLabelsAndTranslations($prior_saved_labels, $project['unique_id']);
      $this->deleteSavedNoticesAndTranslations($prior_saved_notices, $project['unique_id']);

      // Pages show the project's labels, notices and last sync time.
      static::invalidateCacheFor((string) $id);

      return TRUE;
    }

    // The fetch failed. Classify the failure by HTTP status and persist only
    // the status columns, leaving title/privacy/updated/archived at their
    // last-known-good values so existing content keeps rendering correctly.
    // Cached labels/notices are deliberately left untouched here.
    $this->status = match (TRUE) {
      $http_code === 401 => self::STATUS_UNAUTHORIZED,
      $http_code === 403 => self::STATUS_FORBIDDEN,
      $http_code === 404 => self::STATUS_NOT_FOUND,
      default => self::STATUS_ERROR,
    };
    $this->statusMessage = $project['detail'] ?? ($this->lcApi->getErrorMessage() ?: "HTTP {$http_code}");
    $this->statusUpdated = $this->requestTime;

    // Only a not_found (404) result extends the not_found streak used to
    // confirm a genuine hub-side deletion (see isConfirmedDeleted()). A
    // 401/403/error result breaks the streak the same way a successful
    // fetch would - it is a different failure mode, not further evidence
    // of deletion, so it must never be allowed to accumulate toward one.
    if ($this->status === self::STATUS_NOT_FOUND) {
      $this->notFoundSince = $this->notFoundSince ?? $this->requestTime;
      $this->notFoundCount++;
    }
    else {
      $this->notFoundSince = NULL;
      $this->notFoundCount = 0;
    }

    $this->db->update('mukurtu_local_contexts_projects')
      ->condition('id', $id)
      ->fields([
        'status' => $this->status,
        'status_message' => $this->statusMessage,
        'status_updated' => $this->statusUpdated,
        'not_found_since' => $this->notFoundSince,
        'not_found_count' => $this->notFoundCount,
      ])
      ->execute();

    // Pages show whether the project is no longer available.
    static::invalidateCacheFor((string) $id);

    return FALSE;
  }

  public function getLabels($tk_or_bc) {
    $query = $this->db->select('mukurtu_local_contexts_labels', 'l')
      ->condition('l.project_id', $this->id)
      ->condition('l.tk_or_bc', $tk_or_bc)
      ->fields('l', ['id', 'name', 'img_url', 'svg_url', 'audio_url', 'community', 'default_text', 'locale', 'language']);
    $result = $query->execute();

    $labels = [];
    while ($label = $result->fetchAssoc()) {
      $labels[$label['id']] = [
        'id' => $label['id'],
        'name' => $label['name'],
        'img_url' => $label['img_url'],
        'svg_url' => $label['svg_url'],
        'audio_url' => $label['audio_url'],
        'community' => $label['community'],
        'text' => $label['default_text'],
        'locale' => $label['locale'],
        'language' => $label['language'],
        'translations' => [],
        'dialog_id' => Html::getUniqueId('lc-label'),
      ];
    }

    if ($labels) {
      $tQuery = $this->db->select('mukurtu_local_contexts_label_translations', 't')
        ->condition('t.label_id', array_keys($labels), 'IN')
        ->fields('t', ['label_id', 'locale', 'language', 'name', 'text']);
      $tResult = $tQuery->execute();

      $translationsByLabel = [];
      while ($translation = $tResult->fetchAssoc()) {
        $translationsByLabel[$translation['label_id']][] = $translation;
      }

      foreach ($translationsByLabel as $labelId => $rows) {
        $labels[$labelId]['translations'] = $this->indexTranslations($rows);
      }
    }

    return $labels;
  }

  public function getNotices() {
    $query = $this->db->select('mukurtu_local_contexts_notices', 'n')
      ->condition('n.project_id', $this->id)
      ->fields('n', ['project_id', 'type', 'name', 'img_url', 'svg_url', 'default_text', 'locale', 'language']);
    $result = $query->execute();

    $notices = [];
    while ($notice = $result->fetchAssoc()) {
      $noticeId = $this->id . ':' . $notice['type'];
      $notices[$noticeId] = [
        'project_id' => $notice['project_id'],
        'notice_type' => $notice['type'],
        'name' => $notice['name'],
        'img_url' => $notice['img_url'],
        'svg_url' => $notice['svg_url'],
        'text' => $notice['default_text'],
        'locale' => $notice['locale'],
        'language' => $notice['language'],
        'translations' => [],
        'dialog_id' => Html::getUniqueId('lc-notice'),
      ];
    }

    if ($notices) {
      $tQuery = $this->db->select('mukurtu_local_contexts_notice_translations', 't')
        ->condition('t.project_id', $this->id)
        ->fields('t', ['type', 'locale', 'language', 'name', 'text']);
      $tResult = $tQuery->execute();

      $translationsByType = [];
      while ($translation = $tResult->fetchAssoc()) {
        $translationsByType[$translation['type']][] = $translation;
      }

      foreach ($translationsByType as $noticeType => $rows) {
        $noticeId = $this->id . ':' . $noticeType;
        if (isset($notices[$noticeId])) {
          $notices[$noticeId]['translations'] = $this->indexTranslations($rows);
        }
      }
    }

    return $notices;
  }

  /**
   * Builds a themed render array for a label from getLabels().
   *
   * @param array $label
   *   A single label array as returned by getLabels().
   * @param string|null $projectTitle
   *   The project title to link to from within the label's dialog, or NULL
   *   to omit the link.
   * @param string|null $projectUrl
   *   The project URL to link to from within the label's dialog, or NULL
   *   to omit the link.
   *
   * @return array
   *   A '#theme' => 'local_contexts_label' render array.
   */
  public static function buildLabelRenderArray(array $label, ?string $projectTitle, ?string $projectUrl): array {
    return [
      '#theme' => 'local_contexts_label',
      '#name' => $label['name'],
      '#text' => $label['text'],
      '#svg_url' => $label['svg_url'],
      '#img_url' => $label['img_url'],
      '#audio_url' => $label['audio_url'],
      '#community' => $label['community'] ?? NULL,
      '#locale' => $label['locale'],
      '#language' => $label['language'],
      '#translations' => $label['translations'],
      '#dialog_id' => $label['dialog_id'],
      '#project_title' => $projectTitle,
      '#project_url' => $projectUrl,
    ];
  }

  /**
   * Builds a themed render array for a notice from getNotices().
   *
   * @param array $notice
   *   A single notice array as returned by getNotices().
   * @param string|null $projectTitle
   *   The project title to link to from within the notice's dialog, or NULL
   *   to omit the link.
   * @param string|null $projectUrl
   *   The project URL to link to from within the notice's dialog, or NULL
   *   to omit the link.
   *
   * @return array
   *   A '#theme' => 'local_contexts_notice' render array.
   */
  public static function buildNoticeRenderArray(array $notice, ?string $projectTitle, ?string $projectUrl): array {
    return [
      '#theme' => 'local_contexts_notice',
      '#name' => $notice['name'],
      '#text' => $notice['text'],
      '#svg_url' => $notice['svg_url'],
      '#img_url' => $notice['img_url'],
      '#locale' => $notice['locale'],
      '#language' => $notice['language'],
      '#translations' => $notice['translations'],
      '#dialog_id' => $notice['dialog_id'],
      '#project_title' => $projectTitle,
      '#project_url' => $projectUrl,
    ];
  }

  /**
   * Gets the compound label/notice keys for this project's labels/notices.
   *
   * Uses the same "{project_id}:{id}:{label|notice}" compound key format
   * stored in field_local_contexts_labels_and_notices, so a project's
   * labels/notices can be matched against selections of that field even
   * when the individual label/notice was never directly applied and only
   * the project itself was.
   *
   * @return string[]
   *   The compound label/notice keys belonging to this project.
   */
  public function getLabelAndNoticeKeys(): array {
    $keys = [];
    foreach (['tk', 'bc'] as $tk_or_bc) {
      foreach ($this->getLabels($tk_or_bc) as $label) {
        $keys[] = $this->id . ':' . $label['id'] . ':label';
      }
    }
    foreach ($this->getNotices() as $notice) {
      $keys[] = $notice['project_id'] . ':' . $notice['notice_type'] . ':notice';
    }
    return $keys;
  }

  protected function saveLabels($labels, $tk_or_bc, $id, &$prior_saved_labels) {
    foreach ($labels as $label) {
      $labelFields = [
        'id' => $label['unique_id'],
        'project_id' => $id,
        'name' => $label['name'],
        'type' => $label['label_type'],
        'locale' => $label['language_tag'] ?? NULL,
        'language' => $label['language'] ?? NULL,
        'img_url' => $label['img_url'],
        'svg_url' => $label['svg_url'],
        'audio_url' => $label['audiofile'] ?? NULL,
        'community' => $label['community']['name'],
        'default_text' => $label['label_text'],
        'display' => 'label',
        'tk_or_bc' => $tk_or_bc,
        'updated' => time(),
      ];

      $query = $this->db->update('mukurtu_local_contexts_labels')
        ->condition('id', $label['unique_id'])
        ->condition('project_id', $id)
        ->fields($labelFields);
      $result = $query->execute();

      // Track labels we've updated so we can compare versus our last result
      // from the hub and determine if any have been deleted.
      if (isset($prior_saved_labels[$label['unique_id']])) {
        unset($prior_saved_labels[$label['unique_id']]);
      }

      if (!$result) {
        $query = $this->db->insert('mukurtu_local_contexts_labels')->fields($labelFields);
        $query->execute();
      }
    }
  }

  protected function saveLabelTranslations($labels, $projectId) {
    foreach ($labels as $label) {
      $translations = $label['translations'] ?? [];
      foreach ($translations as $translation) {
        $translationFields = [
          'label_id' => $label['unique_id'],
          'project_id' => $projectId,
          'locale' => $translation['language_tag'] ?? NULL,
          'language' => $translation['language'] ?? NULL,
          'name' => $translation['translated_name'] ?? '',
          'text' => $translation['translated_text'] ?? '',
          'updated' => time(),
        ];

        // The label hub doesn't identify translations. Users can
        // alter locale/language as they see fit, so we will delete all
        // translations and insert them all fresh rather than trying to
        // update. Label ids are not unique across projects, so scope by
        // project_id too, or this would also delete another project's
        // translations for a same-id label.
        $query = $this->db->delete('mukurtu_local_contexts_label_translations')
          ->condition('label_id', $label['unique_id'])
          ->condition('project_id', $projectId);
        $query->execute();
        $query = $this->db->insert('mukurtu_local_contexts_label_translations')->fields($translationFields);
        $query->execute();
      }
    }
  }

  protected function saveNoticesAndTranslations($notices, $projectId, &$prior_saved_notices) {
    // For our db storage, notice translations need notice_type and project_id,
    // so merging the caching of notices with translations makes more sense here.
    foreach ($notices as $notice) {
      $noticeFields = [
        'project_id' => $projectId,
        'name' => $notice['name'],
        'type' => $notice['notice_type'],
        'img_url' => $notice['img_url'],
        'svg_url' => $notice['svg_url'],
        'locale' => $notice['language_tag'] ?? NULL,
        'language' => $notice['language'] ?? NULL,
        'default_text' => $notice['default_text'],
        'display' => 'notice',
        'updated' => time(),
      ];

      $query = $this->db->update('mukurtu_local_contexts_notices')
        ->condition('type', $notice['notice_type'])
        ->condition('project_id', $projectId)
        ->fields($noticeFields);
      $result = $query->execute();

      // Save any translations for this notice.
      $this->saveNoticeTranslations($notice, $projectId, $notice['notice_type']);

      // Track notices we've updated so we can compare versus our last result
      // from the hub and determine if any have been deleted.
      // The ids of prior saved notices are 'project_id:notice_type'.
      $noticeId = $projectId . ':' . $notice['notice_type'];
      if (isset($prior_saved_notices[$noticeId])) {
        unset($prior_saved_notices[$noticeId]);
      }

      if (!$result) {
        $query = $this->db->insert('mukurtu_local_contexts_notices')->fields($noticeFields);
        $result = $query->execute();
      }
    }
  }

  protected function saveNoticeTranslations($notice, $projectId, $noticeType) {
    $translations = $notice['translations'] ?? [];
    foreach ($translations as $translation) {
      $translationFields = [
        'project_id' => $projectId,
        'type' => $noticeType,
        'locale' => $translation['language_tag'] ?? NULL,
        'language' => $translation['language'] ?? NULL,
        'name' => $translation['translated_name'] ?? '',
        'text' => $translation['translated_text'] ?? '',
        'updated' => time(),
      ];

      // The label hub doesn't identify translations. Users can
      // alter locale/language as they see fit, so we will delete all
      // translations and insert them all fresh rather than trying to
      // update.
      $query = $this->db->delete('mukurtu_local_contexts_notice_translations')
        ->condition('project_id', $projectId)
        ->condition('type', $noticeType)
        ->condition('locale', $translation['language_tag']);
      $query->execute();
      $query = $this->db->insert('mukurtu_local_contexts_notice_translations')->fields($translationFields);
      $query->execute();
    }

  }

  protected function deleteSavedLabelsAndTranslations(&$prior_saved_labels, $id) {
    foreach ($prior_saved_labels as $deleted_label_id => $deleted_label) {
      $query = $this->db->delete('mukurtu_local_contexts_label_translations')
        ->condition('label_id', $deleted_label_id)
        ->condition('project_id', $id);
      $query->execute();

      $query = $this->db->delete('mukurtu_local_contexts_labels')
        ->condition('id', $deleted_label_id)
        ->condition('project_id', $id);
      $query->execute();
    }
  }

  protected function deleteSavedNoticesAndTranslations(&$prior_saved_notices, $id) {
    $id = '';
    $noticeType = '';

    foreach ($prior_saved_notices as $deleted_notice_id => $deleted_notice) {
      [$id, $noticeType] = explode(':', $deleted_notice_id);

      // Delete all translations before deleting the corresponding notice.
      $query = $this->db->delete('mukurtu_local_contexts_notice_translations')
        ->condition('project_id', $id)
        ->condition('type', $noticeType);
      $query->execute();

      $query = $this->db->delete('mukurtu_local_contexts_notices')
        ->condition('project_id', $id)
        ->condition('type', $noticeType);
      $query->execute();
    }
  }

  public function id() {
    return $this->id;
  }

  /**
   * Returns the cache tags for this project's data.
   *
   * @return string[]
   *   The cache tags.
   */
  public function getCacheTags(): array {
    return static::getCacheTagsFor((string) $this->id);
  }

  /**
   * Returns the cache tags for a project's data.
   *
   * @param string $project_id
   *   The project ID.
   *
   * @return string[]
   *   The cache tags.
   */
  public static function getCacheTagsFor(string $project_id): array {
    return [self::CACHE_TAG_PREFIX . $project_id];
  }

  /**
   * Invalidates everything rendered from a project's data.
   *
   * @param string $project_id
   *   The project ID.
   */
  public static function invalidateCacheFor(string $project_id): void {
    Cache::invalidateTags(static::getCacheTagsFor($project_id));
  }

  public function getTitle() {
    return $this->title;
  }

  public function getUrl(): string {
    return static::buildUrl($this->id);
  }

  /**
   * Builds the Local Contexts Hub URL for a given project ID.
   *
   * @param string $id
   *   The 36 character Local Contexts project ID.
   *
   * @return string
   *   The URL of the project's page on the Local Contexts Hub.
   */
  public static function buildUrl(string $id): string {
    $endpoint = \Drupal::config(self::SETTINGS_CONFIG_KEY)->get('hub_endpoint') ?? LocalContextsApi::DEFAULT_HUB_URL;
    $baseUrl = preg_replace('#/api/v2/?$#', '', rtrim($endpoint, '/'));
    return $baseUrl . '/projects/' . $id . '/';
  }

  public function getPrivacy() {
    return $this->privacy;
  }

  public function getUpdated() {
    return $this->updated;
  }

  public function isValid() {
    return $this->valid;
  }

  public function getStatus(): ?string {
    return $this->status;
  }

  public function getStatusMessage(): ?string {
    return $this->statusMessage;
  }

  public function getStatusUpdated(): ?int {
    return $this->statusUpdated;
  }

  public function isArchived(): bool {
    return $this->archived;
  }

  /**
   * Whether this project should be treated as unavailable for new content.
   *
   * A project is not available when the last sync attempt failed for any
   * reason (401/403/404/other). Archived projects are NOT considered
   * unavailable - they remain fully active and usable on our end.
   *
   * @return bool
   */
  public function isNotAvailable(): bool {
    return $this->status !== NULL && $this->status !== self::STATUS_ACTIVE;
  }

  public function getNotFoundSince(): ?int {
    return $this->notFoundSince;
  }

  public function getNotFoundCount(): int {
    return $this->notFoundCount;
  }

  /**
   * Whether this project has been confirmed as genuinely deleted from the
   * Local Contexts Hub, as opposed to a transient not_found result.
   *
   * This is TRUE only for an unbroken run of not_found (404) sync results
   * that has lasted at least the configured grace period AND reached the
   * configured minimum number of consecutive attempts. It is never TRUE for
   * unauthorized (401), forbidden (403), or a generic error - those are
   * recoverable states and must never be treated as a deletion signal, no
   * matter how long they persist.
   *
   * @return bool
   */
  public function isConfirmedDeleted(): bool {
    if ($this->status !== self::STATUS_NOT_FOUND || $this->notFoundSince === NULL) {
      return FALSE;
    }

    $config = $this->configFactory->get(self::SETTINGS_CONFIG_KEY);
    $gracePeriod = (int) ($config->get('deleted_project_grace_period') ?? 2419200);
    $minConsecutiveFailures = (int) ($config->get('deleted_project_min_consecutive_failures') ?? 4);

    $elapsed = $this->requestTime - $this->notFoundSince;
    return $elapsed >= $gracePeriod && $this->notFoundCount >= $minConsecutiveFailures;
  }

  public function inUse() : bool {
    $referencing = $this->getReferencingNodeIds();

    if (!empty($referencing['project'])) {
      return TRUE;
    }

    foreach ($referencing['labels_and_notices'] as $nids) {
      if (!empty($nids)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Get the IDs of nodes referencing this project.
   *
   * Checks both the whole-project field (field_local_contexts_projects) and
   * the individual label/notice field (field_local_contexts_labels_and_notices),
   * independently - a project can be referenced via either or both, and
   * unlike a simple "is this project in use" check, this needs per-label/
   * notice granularity so callers can tell exactly which references exist.
   *
   * @return array
   *   An array with keys:
   *   - 'project': int[] of node IDs referencing this project via the
   *     whole-project field.
   *   - 'labels_and_notices': array keyed by label ID or notice type (the
   *     same identifier that appears as the middle segment of a
   *     "project_id:label_id_or_type:display" field value), each value an
   *     int[] of node IDs referencing that specific label/notice.
   */
  public function getReferencingNodeIds(): array {
    $referencing = [
      'project' => [],
      'labels_and_notices' => [],
    ];

    $query = \Drupal::entityQuery('node')
      ->condition('field_local_contexts_projects', $this->id)
      ->accessCheck(FALSE);
    $referencing['project'] = array_values($query->execute());

    $labels = array_merge($this->getLabels('tk'), $this->getLabels('bc'));
    foreach ($labels as $labelId => $label) {
      $value = $this->id . ':' . $labelId . ':label';
      $query = \Drupal::entityQuery('node')
        ->condition('field_local_contexts_labels_and_notices', $value)
        ->accessCheck(FALSE);
      $results = array_values($query->execute());
      if (!empty($results)) {
        $referencing['labels_and_notices'][$labelId] = $results;
      }
    }

    $notices = $this->getNotices();
    foreach ($notices as $notice) {
      $type = $notice['notice_type'];
      $value = $this->id . ':' . $type . ':notice';
      $query = \Drupal::entityQuery('node')
        ->condition('field_local_contexts_labels_and_notices', $value)
        ->accessCheck(FALSE);
      $results = array_values($query->execute());
      if (!empty($results)) {
        $referencing['labels_and_notices'][$type] = $results;
      }
    }

    return $referencing;
  }

  /**
   * Resolve the display name of a specific label or notice on this project.
   *
   * @param string $refType
   *   Either 'label' or 'notice'.
   * @param string $refId
   *   The label ID (for 'label') or notice type (for 'notice').
   *
   * @return string|null
   *   The display name, or NULL if no matching label/notice is found.
   */
  public function resolveLabelOrNoticeName(string $refType, string $refId): ?string {
    if ($refType === 'notice') {
      foreach ($this->getNotices() as $notice) {
        if ($notice['notice_type'] === $refId) {
          return $notice['name'];
        }
      }
      return NULL;
    }

    $labels = array_merge($this->getLabels('tk'), $this->getLabels('bc'));
    return $labels[$refId]['name'] ?? NULL;
  }

  /**
   * Get the node IDs referencing one specific label or notice.
   *
   * Unlike getReferencingNodeIds()['labels_and_notices'][$refId], this
   * queries the exact "project_id:ref_id:ref_type" compound value directly,
   * so it can't be affected by a label ID and a notice type colliding on the
   * same string (which would otherwise silently overwrite one another in
   * that merged, flatly-keyed array).
   *
   * @param string $refType
   *   Either 'label' or 'notice'.
   * @param string $refId
   *   The label ID (for 'label') or notice type (for 'notice').
   *
   * @return int[]
   *   Node IDs referencing this exact label/notice.
   */
  public function getReferencingNodeIdsForRef(string $refType, string $refId): array {
    $value = $this->id . ':' . $refId . ':' . $refType;
    $query = \Drupal::entityQuery('node')
      ->condition('field_local_contexts_labels_and_notices', $value)
      ->accessCheck(FALSE);
    return array_values($query->execute());
  }

}
