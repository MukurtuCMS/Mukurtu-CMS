<?php

namespace Drupal\mukurtu_protocol\Form;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;

class CommunityOrganizationForm extends FormBase {
  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'community_organization_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $communities = \Drupal::entityTypeManager()->getStorage('community')->loadMultiple();
    $config = $this->config('mukurtu_protocol.community_organization');
    $org = $this->reconcileOrganization($config->get('organization') ?? [], $communities);
    $names = $this->getCommunityNames($communities);

    $form['description'] = [
      '#type' => 'item',
      '#description' => $this->t('Drag and indent the communities in the order you would like them to be shown on the site. To choose a parent without dragging, select Show row weights. This only changes site structure and does not impact community or cultural protocol memberships.') . ' ' . $this->t("Clear Show in listings to hide a community from the Browse by Community block and the Communities page. The community's own page stays available."),
    ];

    $form['communities'] = [
      '#type' => 'table',
      '#caption' => $this->t('Site Community Organization'),
      '#header' => [
        $this->t('Community'),
        $this->t('Show in listings'),
        $this->t('Weight'),
        $this->t('Parent'),
      ],
      '#empty' => $this->t('No communities have been created on this site.'),
      '#tableselect' => FALSE,
      '#tabledrag' => [
        [
          'action' => 'match',
          'relationship' => 'parent',
          'group' => 'field-parent',
          'subgroup' => 'field-parent',
          'source' => 'community-id',
          'hidden' => TRUE,
        ],
        [
          'action' => 'order',
          'relationship' => 'sibling',
          'group' => 'field-weight',
        ],
      ]
    ];

    // Build rows, but only if there are communities on the site.
    if ($communities) {
      foreach ($org as $id => $communityOrg) {
        $community = $communities[$id];
        $parent = $communityOrg['parent'];
        $weight = $communityOrg['weight'];
        $org[$id]['level'] = $this->getLevel($id, $org);
        $form['communities'][$id]['#weight'] = $weight;
        $form['communities'][$id]['#attributes']['class'][] = 'draggable';

        $form['communities'][$id]['label'] = [
          [
            '#theme' => 'indentation',
            '#size' => $org[$id]['level'],
          ],
          [
            '#plain_text' => $names[$id],
          ],
          [
            '#type' => 'hidden',
            '#title_display' => 'invisible',
            '#value' => $community->id(),
            '#attributes' => ['class' => ['community-id']],
          ],
        ];

        $form['communities'][$id]['listed'] = [
          '#type' => 'checkbox',
          '#title' => $this->t('Show @title in community listings', ['@title' => $names[$id]]),
          '#title_display' => 'invisible',
          '#default_value' => $communityOrg['listed'],
        ];

        $form['communities'][$id]['weight'] = [
          '#type' => 'weight',
          '#title' => $this->t('Weight for @title', ['@title' => $names[$id]]),
          '#title_display' => 'invisible',
          '#default_value' => $weight ?? 0,
          '#attributes' => ['class' => ['field-weight']],
        ];

        // Shown with the row weights, so people can nest a community without
        // dragging. Tabledrag keeps it in sync when they do drag.
        $form['communities'][$id]['parent'] = [
          '#type' => 'select',
          '#title' => $this->t('Parent for @title', ['@title' => $names[$id]]),
          '#title_display' => 'invisible',
          '#options' => [0 => $this->t('Top level')] + array_filter($names, fn($other) => !$this->isInside($other, $id, $org), ARRAY_FILTER_USE_KEY),
          '#default_value' => $parent ?? 0,
          '#attributes' => ['class' => ['field-parent']],
        ];
      }
    }

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save'),
    ];
    return $form;
  }

  /**
   * Gets the community names to display, sorted by name.
   *
   * @param \Drupal\mukurtu_protocol\Entity\CommunityInterface[] $communities
   *   The communities, keyed by ID.
   *
   * @return string[]
   *   The names in the current content language, keyed by community ID.
   */
  protected function getCommunityNames(array $communities): array {
    $entityRepository = \Drupal::service('entity.repository');
    $names = array_map(fn($community) => $entityRepository->getTranslationFromContext($community)->getName(), $communities);
    natcasesort($names);
    return $names;
  }

  /**
   * Matches the saved organization to the communities that exist.
   *
   * Entries for communities that no longer exist are dropped, children of a
   * missing parent move to the root level, and communities missing from the
   * saved organization are added to the end of the root level.
   *
   * @param array $org
   *   The saved organization, keyed by community ID.
   * @param \Drupal\mukurtu_protocol\Entity\CommunityInterface[] $communities
   *   All communities on the site, keyed by ID.
   *
   * @return array
   *   The organization, keyed by community ID, with 'parent', 'weight' and
   *   'listed'.
   */
  protected function reconcileOrganization(array $org, array $communities): array {
    $org = array_intersect_key($org, $communities);

    $maxWeight = 0;
    foreach ($org as $id => $settings) {
      $parent = intval($settings['parent'] ?? 0);
      if ($parent !== 0 && !isset($org[$parent])) {
        $parent = 0;
      }
      $org[$id] = [
        'parent' => $parent,
        'weight' => intval($settings['weight'] ?? 0),
        'listed' => (bool) ($settings['listed'] ?? TRUE),
      ];
      if ($parent === 0) {
        $maxWeight = max($maxWeight, $org[$id]['weight']);
      }
    }

    foreach (array_keys($communities) as $id) {
      if (!isset($org[$id])) {
        $org[$id] = ['parent' => 0, 'weight' => ++$maxWeight, 'listed' => TRUE];
      }
    }

    return $org;
  }

  /**
   * Gets the indentation level of a community in the organization.
   *
   * @param int|string $id
   *   The community ID.
   * @param array $org
   *   The organization, keyed by community ID.
   *
   * @return int
   *   The number of ancestors, stopping if the parent chain loops.
   */
  protected function getLevel($id, array $org): int {
    $level = 0;
    $seen = [$id => TRUE];
    $parent = $org[$id]['parent'] ?? 0;
    while ($parent && isset($org[$parent]) && !isset($seen[$parent])) {
      $seen[$parent] = TRUE;
      $level++;
      $parent = $org[$parent]['parent'] ?? 0;
    }
    return $level;
  }

  /**
   * Checks whether a community is, or is nested inside, another community.
   *
   * @param int|string $id
   *   The community ID.
   * @param int|string $ancestor
   *   The possible ancestor's community ID.
   * @param array $org
   *   The organization, keyed by community ID.
   *
   * @return bool
   *   TRUE if $id is $ancestor or one of its descendants.
   */
  protected function isInside($id, $ancestor, array $org): bool {
    $seen = [];
    while ($id && !isset($seen[$id])) {
      if ($id == $ancestor) {
        return TRUE;
      }
      $seen[$id] = TRUE;
      $id = $org[$id]['parent'] ?? 0;
    }
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    $parents = array_map(fn($row) => intval($row['parent']), $form_state->getValue('communities') ?? []);
    $names = $this->getCommunityNames(\Drupal::entityTypeManager()->getStorage('community')->loadMultiple(array_keys($parents)));

    // The parent selects can form a loop that dragging can't. Report each
    // loop once, on a community whose parent was changed.
    $reported = [];
    foreach ($parents as $id => $parent) {
      $chain = [$id => TRUE];
      $ancestor = $parent;
      while ($ancestor && isset($parents[$ancestor]) && !isset($chain[$ancestor])) {
        $chain[$ancestor] = TRUE;
        $ancestor = $parents[$ancestor];
      }
      if ($ancestor !== $id || isset($reported[$id])) {
        continue;
      }
      $reported += $chain;
      $changed = array_filter(array_keys($chain), fn($member) => $parents[$member] != $form['communities'][$member]['parent']['#default_value']);
      $member = $changed ? reset($changed) : $id;
      $form_state->setError($form['communities'][$member]['parent'], $this->t('Choose a different parent for @community. @parent is already inside @community.', [
        '@community' => $names[$member] ?? $member,
        '@parent' => $names[$parents[$member]] ?? $parents[$member],
      ]));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $config = \Drupal::service('config.factory')->getEditable('mukurtu_protocol.community_organization');
    $values = $form_state->getValues();
    $communities = $values['communities'] ?? [];
    foreach ($communities as &$community) {
      $community['parent'] = intval($community['parent']);
      $community['weight'] = intval($community['weight']);
      $community['listed'] = (bool) ($community['listed'] ?? TRUE);
      if (isset($community['label'])) {
        unset($community['label']);
      }
    }
    $config->set('organization', $communities)->save();

    // Invalidate cache tags to recalculate parent/child community fields.
    $ids = array_keys($communities);
    $tags = array_map(fn($id) => "community:$id", $ids);
    $tags[] = 'community_list';
    Cache::invalidateTags($tags);
  }

}
