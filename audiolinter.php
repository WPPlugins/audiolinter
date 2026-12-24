<?php

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols

/**
 * Plugin Name: AudioLinter – Podcast Loudness Check & Audio Normalization
 * Plugin URI: https://audiolinter.com
 * Description: Check podcast loudness (LUFS) and normalize audio to broadcast targets — inside the WordPress editor.
 * Version: 1.0.38
 * Author: SchweizerleLab
 * Text Domain: audiolinter
 * Domain Path: /languages
 * Requires at least: 6.4
 * Requires PHP: 8.1
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

defined('ABSPATH') || exit;

require_once plugin_dir_path(__FILE__) . 'includes/core/class-audiolinter-data-manager.php';
require_once plugin_dir_path(__FILE__) . 'includes/api/class-audiolinter-api-client.php';
require_once plugin_dir_path(__FILE__) . 'includes/api/class-audiolinter-rest-api.php';
require_once plugin_dir_path(__FILE__) . 'includes/services/class-audiolinter-upload-service.php';
require_once plugin_dir_path(__FILE__) . 'includes/admin/class-audiolinter-support-dialog.php';
require_once plugin_dir_path(__FILE__) . 'includes/admin/class-audiolinter-usage-view.php';
require_once plugin_dir_path(__FILE__) . 'includes/admin/class-audiolinter-settings-page.php';
require_once plugin_dir_path(__FILE__) . 'includes/admin/class-audiolinter-help-page.php';
require_once plugin_dir_path(__FILE__) . 'includes/admin/class-audiolinter-editor-panel.php';
require_once plugin_dir_path(__FILE__) . 'includes/admin/class-audiolinter-admin-ui.php';

class_alias(\AudioLinter\Core\DataManager::class, 'AudioLinter_Data_Manager');
class_alias(\AudioLinter\Api\ApiClient::class, 'AudioLinter_API_Client');
class_alias(\AudioLinter\Api\RestApi::class, 'AudioLinter_REST_API');
class_alias(\AudioLinter\Services\UploadService::class, 'AudioLinter_Upload_Service');
class_alias(\AudioLinter\Admin\AdminUi::class, 'AudioLinter_Admin_UI');

const AUDIOLINTER_VERSION = '1.0.38';
const AUDIOLINTER_OPTION_ACTIVE_POST_TYPES = 'audiolinter_active_post_types';
const AUDIOLINTER_OPTION_BACKEND_URL = 'audiolinter_backend_url';
const AUDIOLINTER_OPTION_AUTO_ANALYZE = 'audiolinter_auto_analyze';
// Which platform this site publishes to; decides the loudness the check
// judges against and the fix renders to.
const AUDIOLINTER_OPTION_TARGET = 'audiolinter_target';
const AUDIOLINTER_OPTION_WEBHOOK_TOKEN = 'audiolinter_webhook_token';
const AUDIOLINTER_OPTION_API_KEY = 'audiolinter_api_key';
const AUDIOLINTER_OPTION_LEGAL_CONSENT = 'audiolinter_legal_consent';
const AUDIOLINTER_OPTION_LEMON_CHECKOUT_URL = 'audiolinter_lemon_checkout_url';
const AUDIOLINTER_OPTION_LEMON_CHECKOUT_MONTHLY_URL = 'audiolinter_lemon_checkout_monthly_url';
const AUDIOLINTER_OPTION_LEMON_CHECKOUT_YEARLY_URL = 'audiolinter_lemon_checkout_yearly_url';
const AUDIOLINTER_OPTION_ENTERPRISE_CONTACT_URL = 'audiolinter_enterprise_contact_url';
const AUDIOLINTER_OPTION_SUPPORT_URL = 'audiolinter_support_url';
const AUDIOLINTER_OPTION_PENDING_TASK_ID = 'audiolinter_pending_task_id';
const AUDIOLINTER_OPTION_PENDING_ACTION = 'audiolinter_pending_action';
const AUDIOLINTER_OPTION_PENDING_POST_ID = 'audiolinter_pending_post_id';
// Per-post override of the site target, for the episode that goes somewhere
// else than the rest.
const AUDIOLINTER_META_KEY_TARGET = '_audiolinter_target';
const AUDIOLINTER_META_KEY_QC_RESULT = '_audiolinter_qc_result';
const AUDIOLINTER_META_KEY_PENDING_TASK_ID = '_audiolinter_pending_task_id';
const AUDIOLINTER_META_KEY_PENDING_ACTION = '_audiolinter_pending_action';

function audiolinter_bootstrap(): void
{
    $dataManager = new \AudioLinter\Core\DataManager();
    $apiClient = new \AudioLinter\Api\ApiClient();
    $uploadService = new \AudioLinter\Services\UploadService($apiClient);
    $restApi = new \AudioLinter\Api\RestApi($apiClient, $uploadService, $dataManager);
    $usageView = new \AudioLinter\Admin\UsageView($apiClient);
    $supportDialog = new \AudioLinter\Admin\SupportDialog($dataManager);
    $adminUi = new \AudioLinter\Admin\AdminUi(__FILE__, $dataManager, $usageView, $supportDialog);
    $editorPanel = new \AudioLinter\Admin\EditorPanel($dataManager, $usageView, $supportDialog);

    add_action('rest_api_init', array($restApi, 'registerRoutes'));
    add_action(
        'wp_ajax_audiolinter_save_pending_task',
        array($restApi, 'handleSavePendingTask')
    );
    add_action('admin_init', array($adminUi, 'registerSettings'));
    add_action('admin_menu', array($adminUi, 'addAdminMenu'));

    // First-run guidance. Arriving from wordpress.org, users find the plugin
    // before they have ever seen audiolinter.com — so nothing tells them a free
    // API key is needed. A Settings link in the plugin row is the conventional
    // discovery path, and a dismissible notice covers the rest; no activation
    // redirect, which would break bulk activation.
    add_filter(
        'plugin_action_links_' . plugin_basename(__FILE__),
        array($adminUi, 'addPluginActionLinks')
    );
    add_action('admin_notices', array($adminUi, 'renderSetupNotice'));
    add_action('add_meta_boxes', array($editorPanel, 'addMetaBox'));
    add_action('admin_footer', array($editorPanel, 'renderBlockEditorPanel'));
    add_action('admin_enqueue_scripts', array($adminUi, 'enqueueAdminAssets'));

    foreach ($dataManager->getActivePostTypes() as $postType) {
        add_filter(
            "manage_{$postType}_posts_columns",
            array($adminUi, 'addQcColumn')
        );
        add_action(
            "manage_{$postType}_posts_custom_column",
            array($adminUi, 'renderQcColumn'),
            10,
            2
        );
    }
}

audiolinter_bootstrap();

// phpcs:enable PSR1.Files.SideEffects.FoundWithSymbols
