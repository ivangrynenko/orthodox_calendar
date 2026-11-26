<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Form;

use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\orthodox_calendar\Service\CalendarApiService;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Configure Orthodox Calendar settings for this site.
 */
final class OrthodoxCalendarSettingsForm extends ConfigFormBase {

  /**
   * Constructs an OrthodoxCalendarSettingsForm object.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The config factory.
   * @param \Drupal\Core\Config\TypedConfigManagerInterface $typed_config_manager
   *   The typed config manager.
   * @param \Drupal\orthodox_calendar\Service\CalendarApiService $calendarApi
   *   The calendar API service.
   */
  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typed_config_manager,
    protected CalendarApiService $calendarApi,
  ) {
    parent::__construct($config_factory, $typed_config_manager);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new self(
      $container->get('config.factory'),
      $container->get('config.typed'),
      $container->get('orthodox_calendar.api'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'orthodox_calendar_settings_form';
  }

  /**
   * {@inheritdoc}
   *
   * @return array<int, string>
   *   Editable config names.
   */
  protected function getEditableConfigNames(): array {
    return ['orthodox_calendar.settings'];
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   Form render array.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['api_url'] = [
      '#type' => 'url',
      '#title' => $this->t('API URL'),
      '#description' => $this->t('The base URL for the Orthodox Calendar API.'),
      '#default_value' => $this->config('orthodox_calendar.settings')->get('api_url'),
      '#required' => TRUE,
    ];

    $form['cache'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Cache Settings'),
    ];

    $form['cache']['description'] = [
      '#type' => 'markup',
      '#markup' => '<p>' . $this->t('Calendar data is cached permanently until manually cleared. Use the button below to refresh data from the API.') . '</p>',
    ];

    $form['cache']['clear_cache'] = [
      '#type' => 'submit',
      '#value' => $this->t('Clear Calendar Cache'),
      '#submit' => ['::clearCache'],
      '#button_type' => 'danger',
    ];

    $form['display'] = [
      '#type' => 'details',
      '#title' => $this->t('Display'),
      '#open' => TRUE,
    ];

    $form['display']['day_page_embed_month_block'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Show the month calendar inside the day page'),
      '#description' => $this->t('Renders the month calendar block next to the day content and hides any separately placed copy of it on day pages. Leave unchecked to place the block with the block layout instead.'),
      '#default_value' => (bool) $this->config('orthodox_calendar.settings')->get('day_page_embed_month_block'),
    ];

    $form['icon_sync'] = [
      '#type' => 'details',
      '#title' => $this->t('Icon Sync Settings'),
      '#open' => TRUE,
    ];

    $settings = $this->config('orthodox_calendar.settings');

    $form['icon_sync']['icon_sync_cron_limit'] = [
      '#type' => 'number',
      '#title' => $this->t('Cron processing limit'),
      '#description' => $this->t('How many queued icon downloads cron should process per run.'),
      '#default_value' => $settings->get('icon_sync_cron_limit') ?? 10,
      '#min' => 1,
    ];

    $form['icon_sync']['icon_sync_log_retention_days'] = [
      '#type' => 'number',
      '#title' => $this->t('Activity retention (days)'),
      '#default_value' => $settings->get('icon_sync_log_retention_days') ?? 30,
      '#min' => 1,
    ];

    $form['icon_sync']['icon_sync_batch_chunk'] = [
      '#type' => 'number',
      '#title' => $this->t('Batch chunk size'),
      '#default_value' => $settings->get('icon_sync_batch_chunk') ?? 25,
      '#min' => 1,
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   *
   * @SuppressWarnings(PHPMD.StaticAccess)
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $apiUrl = trim((string) $form_state->getValue('api_url'));

    if (!UrlHelper::isValid($apiUrl, TRUE)) {
      $form_state->setErrorByName('api_url', $this->t('Enter a valid absolute URL.'));
      parent::validateForm($form, $form_state);
      return;
    }

    $parts = parse_url($apiUrl);
    $scheme = mb_strtolower((string) ($parts['scheme'] ?? ''));
    $host = (string) ($parts['host'] ?? '');

    if ($scheme !== 'https') {
      $form_state->setErrorByName('api_url', $this->t('API URL must use HTTPS.'));
    }

    if ($host === '') {
      $form_state->setErrorByName('api_url', $this->t('API URL must include a host.'));
      $form_state->setValue('api_url', rtrim($apiUrl, '/'));
      parent::validateForm($form, $form_state);
      return;
    }

    $ip = filter_var($host, FILTER_VALIDATE_IP);
    if ($ip !== FALSE && !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
      $form_state->setErrorByName('api_url', $this->t('Private or reserved IP addresses are not allowed.'));
    }

    $form_state->setValue('api_url', rtrim($apiUrl, '/'));

    foreach (['icon_sync_cron_limit', 'icon_sync_log_retention_days', 'icon_sync_batch_chunk'] as $numericKey) {
      if ((int) $form_state->getValue($numericKey) < 1) {
        $form_state->setErrorByName($numericKey, $this->t('Enter a value greater than 0.'));
      }
    }

    parent::validateForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $apiUrl = (string) $form_state->getValue('api_url');
    $previousApiUrl = (string) $this->config('orthodox_calendar.settings')->get('api_url');

    $this->configFactory->getEditable('orthodox_calendar.settings')
      ->set('api_url', $apiUrl)
      ->set('icon_sync_cron_limit', (int) $form_state->getValue('icon_sync_cron_limit'))
      ->set('icon_sync_log_retention_days', (int) $form_state->getValue('icon_sync_log_retention_days'))
      ->set('icon_sync_batch_chunk', (int) $form_state->getValue('icon_sync_batch_chunk'))
      ->set('day_page_embed_month_block', (bool) $form_state->getValue('day_page_embed_month_block'))
      ->save();

    if ($apiUrl !== $previousApiUrl) {
      $this->calendarApi->invalidateCache();
    }

    parent::submitForm($form, $form_state);
  }

  /**
   * Submit handler for clearing cache.
   */
  public function clearCache(array &$form, FormStateInterface $form_state): void {
    unset($form, $form_state);
    $this->calendarApi->invalidateCache();
    $this->messenger()->addStatus($this->t('Calendar cache has been cleared.'));
  }

}
