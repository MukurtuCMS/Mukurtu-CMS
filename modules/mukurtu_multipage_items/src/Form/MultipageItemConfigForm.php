<?php

namespace Drupal\mukurtu_multipage_items\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Configure mukurtu_multipage_items settings for this site.
 */
class MultipageItemConfigForm extends ConfigFormBase
{

  /**
   * Node bundles that don't support multipage items.
   *
   * These are hidden from the options unless already enabled or already used
   * as pages, so a site that enabled one before they were hidden can still
   * see it.
   */
  protected const EXCLUDED_BUNDLES = ['article', 'page', 'landing_page'];

  /**
   * {@inheritdoc}
   */
  public function getFormId()
  {
    return 'mukurtu_multipage_items_multipage_config';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames()
  {
    return ['mukurtu_multipage_items.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state)
  {
    $config = $this->config('mukurtu_multipage_items.settings');
    $bundle_config = $config->get('bundles_config') ?? [];
    $checked = array_keys(array_filter($bundle_config));
    $bundleInfo = \Drupal::service('entity_type.bundle.info')->getBundleInfo('node');
    $bundleNames = [];
    $preEnabledBundles = [];
    $options = [];

    // Fetch all bundles.
    foreach ($bundleInfo as $bundleName => $bundleValue) {
      $result = \Drupal::entityQuery('multipage_item')
        ->condition('field_pages.entity:node.type', $bundleName)
        ->accessCheck(FALSE)
        ->execute();

      if (!$result && in_array($bundleName, self::EXCLUDED_BUNDLES, TRUE) && !in_array($bundleName, $checked, TRUE)) {
        continue;
      }

      $options[$bundleName] = $this->t($bundleValue['label']);
      array_push($bundleNames, $bundleName);

      if ($result) {
        array_push($preEnabledBundles, $bundleName);
      }
    }

    $form['bundles_config'] = [
      '#type' => 'checkboxes',
      '#options' => $options,
      '#title' => $this->t('Enabled content types for multipage items'),
      '#default_value' => $checked,
    ];

    // Disable checkboxes for already existing bundles.
    foreach ($preEnabledBundles as $bundle) {
      $form['bundles_config'][$bundle] = [
        '#default_value' => TRUE,
        '#disabled' => TRUE,
      ];
    }

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state)
  {
    $bundle_config = array_map(fn($x) => $x ? TRUE : FALSE, $form_state->getValue('bundles_config'));
    $this->config('mukurtu_multipage_items.settings')
      ->set('bundles_config', $bundle_config)
      ->save();

      parent::submitForm($form, $form_state);
  }
}
