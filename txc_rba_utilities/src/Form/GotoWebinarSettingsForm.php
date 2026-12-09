<?php

namespace Drupal\txc_rba_utilities\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Link;
use Drupal\Core\Render\Markup;
use Drupal\Core\Url;

class GotoWebinarSettingsForm extends ConfigFormBase {

  protected const MASK_VALUE = '**********';

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'txc_rba_utilities_gtw_settings_form';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames() {
    return ['txc_rba_utilities.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $config = $this->config('txc_rba_utilities.settings');
    $goToConfig = \Drupal::config('go_to_webinar.settings');
    $form['#attached']['library'][] = 'txc_rba_utilities/gotowebinar_settings';

    // Initialize default values if not already set.
    $updated = FALSE;

    if (!$config->get('account_key')) {
      $config->set('account_key', '690580');
      $updated = TRUE;
    }
    if ($config->get('group_manager_hours') === NULL) {
      $config->set('group_manager_hours', 72);
      $updated = TRUE;
    }
    if ($updated) {
      $config->save();
    }

    $form['layout'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['gtw-settings-layout']],
      '#weight' => -100,
    ];
    $form['layout']['main'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['gtw-settings-main']],
    ];
    $form['layout']['sidebar'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['gtw-settings-sidebar']],
    ];

    $helpLinks = [
      'create_client' => Link::fromTextAndUrl($this->t('Create an OAuth client'), Url::fromUri('https://developer.goto.com/guides/Get%20Started/02_HOW_createClient'))->toString(),
      'auth_token' => Link::fromTextAndUrl($this->t('How to obtain an OAuth access token'), Url::fromUri('https://developer.goto.com/guides/Authentication/03_HOW_accessToken'))->toString(),
      'account_info' => Link::fromTextAndUrl($this->t('My Account page'), Url::fromUri('https://myaccount.logmeininc.com'))->toString(),
      'support' => Link::fromTextAndUrl($this->t('GoTo Developer Support'), Url::fromUri('https://developer.goto.com/support'))->toString(),
    ];

    $form['layout']['sidebar']['help'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['gtw-settings-help']],
      'title' => [
        '#markup' => '<h4>' . $this->t('Module Configuration Instructions') . '</h4>',
      ],
      // 'body' => [
      //   '#markup' => '<p>' . $this->t('Use this panel to configure how webinar submissions and imports behave, and to connect to GoTo Webinar (GTW).') . '</p>',
      // ],
      'section_hours' => [
        '#markup' => '<h6>' . $this->t('Hours') . '</h6>'
          . '<p>' . $this->t('Controls how long group managers can submit attendance after a webinar ends. Default is 72 hours.') . '</p>',
      ],
      'section_batch_cron' => [
        '#markup' => '<h6>' . $this->t('Batch Import Cron') . '</h6>'
          . '<p>' . $this->t('When enabled, queued GTW batches are imported during cron. Set the max number of batches to process per run to control runtime.') . '</p>'
          . '<p>' . $this->t('Each batch processes all attendees in a single run (no per-attendee chunking).') . '</p>',
      ],
      'section_goto_auth' => [
        '#markup' => '<h6>' . $this->t('GoTo Auth Setup Instructions') . '</h6>'
          . '<p>' . $this->t('Create an OAuth client in the GoTo developer console, then copy the Redirect URI shown on this page into the client’s redirect list. Save this page, then click Authenticate to finish the connection.') . '</p>'
          . '<ul>'
          . '<li>' . $this->t('<strong>Live Client ID/Secret</strong>: Open the GoTo developer console instructions, click the top <strong>OAuth Clients</strong> menu link, then create or open a client and copy its Client ID and Client Secret. @link', ['@link' => $helpLinks['create_client']]) . '</li>'
          . '<li>' . $this->t('<strong>Redirect URI</strong>: Copy the Redirect URI shown on this page into the OAuth client redirect list. @link', ['@link' => $helpLinks['create_client']]) . '</li>'
          . '<li>' . $this->t('<strong>Account Key</strong>: Open <a href="https://admin.goto.com" target="_blank" rel="noopener noreferrer">admin.goto.com</a> &gt; Users, then click the user who will own/create webinars. In the user details URL, copy the first number after admin.goto.com. Example URL format: admin.goto.com/<mark>{account_key}</mark>/people/users/details/{organizer_key}/overview.') . '</li>'
          . '<li>' . $this->t('<strong>Organizer Email</strong>: Use the GoTo account email that owns the webinars. @link', ['@link' => $helpLinks['account_info']]) . '</li>'
          . '<li>' . $this->t('<strong>Organizer Key</strong>: Open <a href="https://admin.goto.com" target="_blank" rel="noopener noreferrer">admin.goto.com</a> &gt; Users, then click the organizer user. From that user details URL, copy the long number after /details/. Example URL format: admin.goto.com/{account_key}/people/users/details/<mark>{organizer_key}</mark>/overview.') . '</li>'
          . '<li>' . $this->t('<strong>Enable Debug Logging</strong>: When enabled, extra GoTo webinar debug data is displayed and logged for troubleshooting.') . '</li>'
          . '<li>' . $this->t('<strong>Save & Authenticate</strong>: Save your configuration first, then click Authenticate. If already authenticated, an "Un-authenticate" button will appear so you can disconnect from GoTo if needed.') . '</li>'
          . '</ul>',
      ],
    ];

    $form['layout']['main']['group_manager_hours'] = [
      '#type' => 'number',
      '#title' => $this->t('Group Manager Submission Window (Hours)'),
      '#default_value' => (int) ($config->get('group_manager_hours') ?? 72),
      '#min' => 1,
      '#step' => 1,
      '#required' => TRUE,
      '#description' => $this->t('Number of hours group managers are allowed to submit their attendees after webinars ends.'),
      '#weight' => -30,
    ];

    $redirect_uri_value = \Drupal::request()->getSchemeAndHttpHost() . '/txc-rba-util/authenticate';
    if ($config->get('redirect_uri') !== $redirect_uri_value) {
      $config->set('redirect_uri', $redirect_uri_value);
      $config->save();
    }

    $form['layout']['main']['redirect_uri_row'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['gtw-copy-row']],
      '#weight' => -10,
    ];

    $form['layout']['main']['redirect_uri_row']['redirect_uri_display'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Redirect URI'),
      '#default_value' => $redirect_uri_value,
      '#disabled' => TRUE,
      '#description' => $this->t('Copy and paste this in GoTo OAuth Client when creating one.'),
    ];

    $form['layout']['main']['redirect_uri_row']['redirect_uri_copy'] = [
      '#type' => 'html_tag',
      '#tag' => 'button',
      '#value' => '',
      '#attributes' => [
        'class' => ['button', 'gtw-copy-button'],
        'type' => 'button',
        'onclick' => 'return false;',
        'data-copy-value' => $redirect_uri_value,
        'data-label' => $this->t('Copy'),
        'data-icon' => 'copy',
        'data-icon-success' => 'check',
      ],
    ];

    $form['layout']['main']['redirect_uri'] = [
      '#type' => 'hidden',
      '#value' => $redirect_uri_value,
    ];

    $survey_default = $config->get('goto_webinar_enabled') ?? TRUE;
    $form['layout']['main']['goto_webinar_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Allow GoTo Webinar API creation'),
      '#default_value' => $survey_default,
      '#description' => $this->t('When enabled, saving webinar nodes can create or update webinars in GoTo Webinar. Disable to prevent any GTW API calls from node saves.'),
      '#weight' => -20,
    ];

    $cronEnabled = $goToConfig->get('batch_import_cron_enabled');
    if ($cronEnabled === NULL) {
      $cronEnabled = TRUE;
    }
    $cronLimit = (int) ($goToConfig->get('batch_import_cron_limit') ?? 10);
    if ($cronLimit < 1) {
      $cronLimit = 10;
    }
    $form['layout']['main']['batch_import_cron'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Batch Import Cron'),
      '#weight' => -29,
    ];
    $form['layout']['main']['batch_import_cron']['batch_import_cron_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Process batch imports during cron'),
      '#default_value' => $cronEnabled,
      '#description' => $this->t('When enabled, queued webinar batches are imported during cron runs.'),
    ];
    $form['layout']['main']['batch_import_cron']['batch_import_cron_limit'] = [
      '#type' => 'number',
      '#title' => $this->t('Max batches per cron run'),
      '#default_value' => $cronLimit,
      '#min' => 1,
      '#step' => 1,
      '#description' => $this->t('Limits how many queued batches are processed per cron run.'),
      '#states' => [
        'visible' => [
          ':input[name="batch_import_cron_enabled"]' => ['checked' => TRUE],
        ],
      ],
    ];

    $server_type = 'new_server';

    $form['layout']['main']['live_credentials'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Live Credentials'),
      '#tree' => TRUE,
      '#weight' => 10,
    ];

    $form['layout']['main']['live_credentials']['client_id_prod'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Live Client ID'),
      '#default_value' => $config->get('client_id_prod'),
    ];
    $live_client_secret = $config->get('client_secret_prod');
    $form['layout']['main']['live_credentials']['client_secret_prod'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Live Client Secret'),
      '#default_value' => $live_client_secret ? static::MASK_VALUE : '',
      '#description' => $this->t('Masked. To change, replace the value.'),
      '#attributes' => ['autocomplete' => 'off'],
    ];


    $accountKey = $goToConfig->get('account_key') ?? $config->get('account_key');
    $form['layout']['main']['account_key'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Account Key'),
      '#default_value' => $accountKey,
      '#description' => $this->t('↳ Go to https://admin.goto.com/690580/people/users, click the organizer user, then copy the first number after admin.goto.com from the details URL. Example format: admin.goto.com/<mark>{account_key}</mark>/people/users/details/{organizer_key}/overview.'),
      '#required' => TRUE,
    ];

    $form['layout']['main']['debug_log'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Enable Debug Logging'),
      '#default_value' => $config->get('debug_log'),
      '#description' => $this->t('↳ Will display and log debug data for all code in this module'),
    ];

    // Additional GTW configuration fields.
    $form['layout']['main']['gtw_additional'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Other GTW Configuration Fields'),
      '#weight' => 100,
      '#states' => [
        'visible' => [
          ':input[name="debug_log"]' => ['checked' => TRUE],
        ],
      ],
      '#tree' => TRUE,
    ];

    $form['layout']['main']['gtw_additional']['organizer_email'] = [
      '#type' => 'email',
      '#title' => $this->t('Organizer Email'),
      '#default_value' => $goToConfig->get('organizer_email') ?? $config->get('organizer_email') ?? '',
      '#description' => $this->t('↳ GTW login user - see note above'),
    ];

    $form['layout']['main']['gtw_additional']['organizer_key'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Organizer Key'),
      '#default_value' => $goToConfig->get('organizer_key') ?? $config->get('organizer_key') ?? '',
      '#description' => $this->t('↳ Go to https://admin.goto.com/690580/people/users, click the organizer user, then copy the long number after /people/users/details/ from the details URL. Example format: admin.goto.com/{account_key}/people/users/details/<mark>{organizer_key}</mark>/overview.'),
    ];

    $form['layout']['main']['gtw_additional']['access_token'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Access Token'),
      '#default_value' => $goToConfig->get('access_token') ?? $config->get('access_token'),
      '#disabled' => TRUE,
      '#description' => $this->t('↳ Never set manually'),
    ];

    $form['layout']['main']['gtw_additional']['refresh_token'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Refresh Token'),
      '#default_value' => $goToConfig->get('refresh_token') ?? $config->get('refresh_token'),
      '#disabled' => TRUE,
      '#description' => $this->t('↳ Never set manually'),
    ];

    $expiration = $goToConfig->get('token_expiration') ?? $config->get('token_expiration');
    $formatted_expiration = $expiration ? \Drupal::service('date.formatter')->format($expiration, 'custom', 'M j, Y g:i:s a T') : '';
    $form['layout']['main']['gtw_additional']['token_expiration'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Token Expiration'),
      '#default_value' => $formatted_expiration,
      '#disabled' => TRUE,
      '#description' => $this->t('↳ Never set manually'),
    ];

    // Show authenticate button only if appropriate credentials for the selected environment are set.
    $client_id = $form_state->getValue(['live_credentials', 'client_id_prod']) ?? $config->get('client_id_prod');
    $entered_secret = $form_state->getValue(['live_credentials', 'client_secret_prod']);
    if ($entered_secret === static::MASK_VALUE || $entered_secret === NULL || $entered_secret === '') {
      $client_secret = $config->get('client_secret_prod');
    }
    else {
      $client_secret = $entered_secret;
    }

    // Actions container for buttons.
    if (!isset($form['actions'])) {
      $form['actions'] = [];
    }
    // Save Configuration button.
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save Configuration'),
      '#submit' => ['::submitForm'],
      '#button_type' => 'primary',
    ];

    // Authenticate / Un-authenticate buttons.
    $has_token = (bool) ($goToConfig->get('access_token') ?? $config->get('access_token'));

    if ($has_token) {
      // When authenticated, show an Un-authenticate button instead.
      $form['actions']['unauthenticate'] = [
        '#type' => 'submit',
        '#value' => $this->t('Un-authenticate'),
        '#submit' => ['::unauthenticate'],
        '#button_type' => 'secondary',
        '#attributes' => ['class' => ['button', 'gtw-unauth-button']],
      ];
    }
    elseif (!empty($client_id) && !empty($client_secret) && !empty($config->get('redirect_uri'))) {
      $form['actions']['authenticate'] = [
        '#type' => 'submit',
        '#value' => $this->t('Authenticate with GoToWebinar'),
        '#submit' => ['::authenticateWithGotoWebinar'],
        '#button_type' => 'primary',
        '#attributes' => ['class' => ['button', 'gtw-auth-button']],
      ];
    }

    // Display authentication status/info if available.
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {

    $config = $this->configFactory()->getEditable('txc_rba_utilities.settings');

    $config->set('server_type', 'new_server');

    $client_id_prod = $form_state->getValue(['live_credentials', 'client_id_prod']);
    if ($form_state->hasValue(['live_credentials', 'client_id_prod']) || $client_id_prod !== NULL) {
      $config->set('client_id_prod', $client_id_prod);
    }

    $client_secret_prod = $form_state->getValue(['live_credentials', 'client_secret_prod']);
    if ($client_secret_prod !== NULL && $client_secret_prod !== '' && $client_secret_prod !== static::MASK_VALUE) {
      $config->set('client_secret_prod', $client_secret_prod);
    }

    $config->set('redirect_uri', $form_state->getValue('redirect_uri'));

    $config->set('account_key', $form_state->getValue('account_key'));
    $config->set('group_manager_hours', (int) $form_state->getValue('group_manager_hours'));
    $config->set('goto_webinar_enabled', (bool) $form_state->getValue('goto_webinar_enabled'));
    $config->set('organizer_email', $form_state->getValue(['gtw_additional', 'organizer_email']));
    $config->set('organizer_key', $form_state->getValue(['gtw_additional', 'organizer_key']));
    $config->set('debug_log', $form_state->getValue('debug_log'));

    $goToEditable = $this->configFactory()->getEditable('go_to_webinar.settings');
    $goToEditable->set('account_key', $config->get('account_key'));
    $goToEditable->set('organizer_email', $config->get('organizer_email'));
    $goToEditable->set('organizer_key', $config->get('organizer_key'));
    $goToEditable->set('batch_import_cron_enabled', (bool) $form_state->getValue('batch_import_cron_enabled'));
    $goToEditable->set('batch_import_cron_limit', (int) $form_state->getValue('batch_import_cron_limit'));
    $goToEditable->save();

    $config->save();
    \Drupal::messenger()->addMessage($this->t('Settings saved.'));

    parent::submitForm($form, $form_state);
  }

  /**
   * Custom submit handler for authentication.
   */
  public function authenticateWithGotoWebinar(array &$form, FormStateInterface $form_state) {
    $form_state->setRedirect('txc_rba_utilities.redirect_to_auth');
  }

  /**
   * Submit handler to clear stored authentication and tokens.
   */
  public function unauthenticate(array &$form, FormStateInterface $form_state) {
    $config = $this->configFactory()->getEditable('txc_rba_utilities.settings');

    // Clear tokens and related metadata.
    $config->clear('access_token');
    $config->clear('refresh_token');
    $config->clear('token_expiration');
    $config->clear('authenticated_at');
    $config->clear('authenticated_user');
    $config->clear('one_time_auth_code');

    $config->save();

    $goToEditable = $this->configFactory()->getEditable('go_to_webinar.settings');
    $goToEditable->clear('access_token');
    $goToEditable->clear('refresh_token');
    $goToEditable->clear('token_expiration');
    $goToEditable->clear('authenticated_at');
    $goToEditable->clear('authenticated_user');
    $goToEditable->clear('organizers');
    $goToEditable->save();

    \Drupal::messenger()->addStatus($this->t('GoToWebinar authentication has been cleared.'));

    // Rebuild the form so the Authenticate button reappears.
    $form_state->setRebuild(TRUE);
  }

}
