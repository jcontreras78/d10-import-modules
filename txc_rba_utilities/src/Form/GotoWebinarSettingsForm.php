<?php

namespace Drupal\txc_rba_utilities\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

class GotoWebinarSettingsForm extends ConfigFormBase {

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

    // Initialize default values if not already set.
    $updated = FALSE;

    if (!$config->get('account_key')) {
      $config->set('account_key', '690580');
      $updated = TRUE;
    }
    if (!$config->get('base_url')) {
      $config->set('base_url', 'https://api.getgo.com/G2W/rest/v2');
      $updated = TRUE;
    }
    if (!$config->get('oauth_url')) {
      $config->set('oauth_url', 'https://api.getgo.com/oauth/v2');
      $updated = TRUE;
    }
    $host = \Drupal::request()->getHost();
    if (!$config->get('organizer_email') || !$config->get('organizer_key')) {
      if (str_contains($host, 'greence') || str_contains($host, 'ronblank')) {
        $config->set('organizer_email', 'webinars@infospecinc.com');
        $config->set('organizer_key', '732934');
        $updated = TRUE;
      }
      elseif (str_contains($host, 'ceacademy')) {
        $config->set('organizer_email', 'webinars@ceacademyinc.com');
        $config->set('organizer_key', '6700695847757658638');
        $updated = TRUE;
      }
    }
    if ($updated) {
      $config->save();
    }

    $server_type = $form_state->getValue('server_type') ?? $config->get('server_type') ?? 'dev_clone';
    $form['server_type'] = [
      '#type' => 'radios',
      '#title' => $this->t('Server Type'),
      '#options' => [
        'dev_clone' => $this->t('This is a dev clone of a live server'),
        'new_server' => $this->t('Live Site'),
      ],
      '#default_value' => $server_type,
    ];

    $form['live_credentials'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Live Credentials'),
      '#states' => [
        'visible' => [
          ':input[name="server_type"]' => ['value' => 'new_server'],
        ],
      ],
      '#tree' => TRUE,
    ];

    $form['sandbox_credentials'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Sandbox Credentials'),
      '#states' => [
        'visible' => [
          ':input[name="server_type"]' => ['value' => 'dev_clone'],
        ],
      ],
      '#tree' => TRUE,
    ];

    $live_client_secret = $config->get('client_secret_prod');
    $form['live_credentials']['client_id_prod'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Live Client ID'),
      '#default_value' => $config->get('client_id_prod'),
    ];
    $form['live_credentials']['client_secret_prod'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Live Client Secret'),
      '#default_value' => $live_client_secret ? str_repeat('*', 10) : '',
      '#description' => $this->t('Masked. To change, replace the value.'),
    ];

    $sandbox_client_secret = $config->get('client_secret_sandbox');
    $form['sandbox_credentials']['client_id_sandbox'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Sandbox Client ID'),
      '#default_value' => $config->get('client_id_sandbox'),
    ];
    $form['sandbox_credentials']['client_secret_sandbox'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Sandbox Client Secret'),
      '#default_value' => $sandbox_client_secret ? str_repeat('*', 10) : '',
      '#description' => $this->t('Masked. To change, replace the value.'),
    ];

    $redirect_uri_value = $config->get('redirect_uri') ?: \Drupal::request()->getSchemeAndHttpHost() . '/txc-rba-util/authenticate';

    $form['redirect_uri_display'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Redirect URI'),
      '#default_value' => $redirect_uri_value,
      '#disabled' => TRUE,
      '#description' => $this->t('Make sure this is the redirect URI configured in GoToWebinar.'),
    ];

    $form['redirect_uri'] = [
      '#type' => 'hidden',
      '#value' => $redirect_uri_value,
    ];

    $form['debug_log'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Enable Debug Logging'),
      '#default_value' => $config->get('debug_log'),
      '#description' => $this->t('↳ Will display and log debug data for all code in this module'),
    ];

    // Additional GTW configuration fields.
    $form['gtw_additional'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Other GTW Configuration Fields'),
      '#states' => [
        'visible' => [
          ':input[name="debug_log"]' => ['checked' => true ],
        ],
      ],
    ];

    $form['gtw_additional']['account_key'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Account Key'),
      '#default_value' => $config->get('account_key'),
      '#disabled' => TRUE,
      '#description' => $this->t('↳ Account for all RBA sites - should never change'),
    ];

    $form['gtw_additional']['organizer_email'] = [
      '#type' => 'email',
      '#title' => $this->t('Organizer Email'),
      '#default_value' => $config->get('organizer_email'),
      '#disabled' => TRUE,
      '#description' => $this->t('↳ GTW login user - see note above'),
    ];

    $form['gtw_additional']['organizer_key'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Organizer Key'),
      '#default_value' => $config->get('organizer_key'),
      '#disabled' => TRUE,
      '#description' => $this->t('↳ Unique ID created by GTW for organizer email'),
    ];

    $form['gtw_additional']['base_url'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Base API URL'),
      '#default_value' => $config->get('base_url'),
      '#disabled' => TRUE,
      '#description' => $this->t('↳ Should never change'),
    ];

    $form['gtw_additional']['oauth_url'] = [
      '#type' => 'textfield',
      '#title' => $this->t('OAuth URL'),
      '#default_value' => $config->get('oauth_url'),
      '#disabled' => TRUE,
      '#description' => $this->t('↳ Should never change'),
    ];

    $form['gtw_additional']['one_time_auth_code'] = [
      '#type' => 'textfield',
      '#title' => $this->t('One Time Auth Code'),
      '#default_value' => $config->get('one_time_auth_code'),
      '#disabled' => TRUE,
      '#description' => $this->t('↳ Never set manually'),
    ];

    $form['gtw_additional']['access_token'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Access Token'),
      '#default_value' => $config->get('access_token'),
      '#disabled' => TRUE,
      '#description' => $this->t('↳ Never set manually'),
    ];

    $form['gtw_additional']['refresh_token'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Refresh Token'),
      '#default_value' => $config->get('refresh_token'),
      '#disabled' => TRUE,
      '#description' => $this->t('↳ Never set manually'),
    ];

    $expiration = $config->get('token_expiration');
    $formatted_expiration = $expiration ? \Drupal::service('date.formatter')->format($expiration, 'custom', 'M j, Y g:i:s a T') : '';
    $form['gtw_additional']['token_expiration'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Token Expiration'),
      '#default_value' => $formatted_expiration,
      '#disabled' => TRUE,
      '#description' => $this->t('↳ Never set manually'),
    ];

    // Show authenticate button only if appropriate credentials for the selected environment are set.
    $client_id = '';
    $client_secret = '';
    if ($server_type === 'new_server') {
      $client_id = $form_state->getValue(['live_credentials', 'client_id_prod']) ?? $config->get('client_id_prod');
      $client_secret = $form_state->getValue(['live_credentials', 'client_secret_prod']) ?? $config->get('client_secret_prod');
    }
    else {
      $client_id = $form_state->getValue(['sandbox_credentials', 'client_id_sandbox']) ?? $config->get('client_id_sandbox');
      $client_secret = $form_state->getValue(['sandbox_credentials', 'client_secret_sandbox']) ?? $config->get('client_secret_sandbox');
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
    $has_token = (bool) $config->get('access_token');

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
    $token = $config->get('access_token');
    $authenticated_at = $config->get('authenticated_at');
    $authenticated_user = $config->get('authenticated_user');

    if ($token) {
      $form['auth_info'] = [
        '#type' => 'details',
        '#title' => $this->t('Authentication Info'),
        '#open' => TRUE,
        'user' => [
          '#markup' => $this->t('<strong>Authenticated User:</strong> @user', ['@user' => $authenticated_user ?: 'Unknown']),
        ],
        'timestamp' => [
          '#markup' => $this->t('<br/><strong>Authenticated At:</strong> @time', ['@time' => $authenticated_at ?: 'Unknown']),
        ],
      ];
    }

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    
    $config = $this->configFactory()->getEditable('txc_rba_utilities.settings');

    $config->set('server_type', $form_state->getValue('server_type'));

    $client_id_prod = $form_state->getValue(['live_credentials', 'client_id_prod']);
    if ($form_state->hasValue(['live_credentials', 'client_id_prod']) || $client_id_prod !== NULL) {
      $config->set('client_id_prod', $client_id_prod);
    }

    $client_secret_prod = $form_state->getValue(['live_credentials', 'client_secret_prod']);
    if ($form_state->hasValue(['live_credentials', 'client_secret_prod']) && $client_secret_prod !== str_repeat('*', 10)) {
      $config->set('client_secret_prod', $client_secret_prod);
    } elseif ($client_secret_prod === '' || $client_secret_prod === NULL) {
      $config->clear('client_secret_prod');
    }

    $client_id_sandbox = $form_state->getValue(['sandbox_credentials', 'client_id_sandbox']);
    if ($form_state->hasValue(['sandbox_credentials', 'client_id_sandbox']) || $client_id_sandbox !== NULL) {
      $config->set('client_id_sandbox', $client_id_sandbox);
    }

    $client_secret_sandbox = $form_state->getValue(['sandbox_credentials', 'client_secret_sandbox']);
    if ($form_state->hasValue(['sandbox_credentials', 'client_secret_sandbox']) && $client_secret_sandbox !== str_repeat('*', 10)) {
      $config->set('client_secret_sandbox', $client_secret_sandbox);
    } elseif ($client_secret_sandbox === '' || $client_secret_sandbox === NULL) {
      $config->clear('client_secret_sandbox');
    }

    $config->set('redirect_uri', $form_state->getValue('redirect_uri'));

    // Save additional GTW configuration fields.
    $config->set('account_key', $form_state->getValue(['gtw_additional', 'account_key']));
    $config->set('organizer_email', $form_state->getValue(['gtw_additional', 'organizer_email']));
    $config->set('organizer_key', $form_state->getValue(['gtw_additional', 'organizer_key']));
    $config->set('base_url', $form_state->getValue(['gtw_additional', 'base_url']));
    $config->set('oauth_url', $form_state->getValue(['gtw_additional', 'oauth_url']));
    $config->set('debug_log', $form_state->getValue('debug_log'));

    $config->save();
    // $form_state->setRebuild();
    // \Drupal::logger('txc_rba_utilities')->notice('Settings form submitted.');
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

    \Drupal::messenger()->addStatus($this->t('GoToWebinar authentication has been cleared.'));

    // Rebuild the form so the Authenticate button reappears.
    $form_state->setRebuild(TRUE);
  }

}