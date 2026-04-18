<?php
/**
 * Admin UI and actions.
 *
 * @package CF7DatabaseManager
 */

if (! defined('ABSPATH')) {
    exit;
}

class CF7DBM_Admin
{
    /**
     * Storage service.
     *
     * @var CF7DBM_Storage
     */
    protected $storage;

    /**
     * Settings service.
     *
     * @var CF7DBM_Settings
     */
    protected $settings;

    /**
     * Constructor.
     *
     * @param CF7DBM_Storage  $storage Storage service.
     * @param CF7DBM_Settings $settings Settings service.
     */
    public function __construct($storage, $settings)
    {
        $this->storage  = $storage;
        $this->settings = $settings;
    }

    /**
     * Register hooks.
     *
     * @return void
     */
    public function register_hooks()
    {
        add_action('admin_menu', array($this, 'register_menu'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_assets'));
        add_action('admin_notices', array($this, 'render_notices'));
        add_action('wp_ajax_cf7dbm_get_entry_details', array($this, 'handle_get_entry_details'));
        add_action('admin_post_cf7dbm_save_settings', array($this, 'handle_save_settings'));
        add_action('admin_post_cf7dbm_delete_entry', array($this, 'handle_delete_entry'));
        add_action('admin_post_cf7dbm_bulk_action', array($this, 'handle_bulk_action'));
        add_action('admin_post_cf7dbm_save_entry', array($this, 'handle_save_entry'));
        add_action('admin_post_cf7dbm_export_csv', array($this, 'handle_export_csv'));
    }

    /**
     * Register admin menu pages.
     *
     * @return void
     */
    public function register_menu()
    {
        add_menu_page(
            __('CF7 Database', 'cf7-database-manager'),
            __('CF7 Database', 'cf7-database-manager'),
            'manage_options',
            'cf7db-dashboard',
            array($this, 'render_dashboard'),
            'dashicons-database-view',
            26
        );

        add_submenu_page(
            'cf7db-dashboard',
            __('Dashboard', 'cf7-database-manager'),
            __('Dashboard', 'cf7-database-manager'),
            'manage_options',
            'cf7db-dashboard',
            array($this, 'render_dashboard')
        );

        add_submenu_page(
            'cf7db-dashboard',
            __('Settings', 'cf7-database-manager'),
            __('Settings', 'cf7-database-manager'),
            'manage_options',
            'cf7db-settings',
            array($this, 'render_settings')
        );

        add_submenu_page(
            null,
            __('Edit Entry', 'cf7-database-manager'),
            __('Edit Entry', 'cf7-database-manager'),
            'manage_options',
            'cf7db-entry-edit',
            array($this, 'render_edit_entry_page')
        );

        foreach ($this->storage->get_menu_forms() as $form) {
            $form_id = (int) $form['id'];
            add_submenu_page(
                'cf7db-dashboard',
                esc_html($form['title']),
                esc_html($form['title']),
                'manage_options',
                'cf7db-form-' . $form_id,
                function () use ($form_id) {
                    $this->render_form_page($form_id);
                }
            );
        }
    }

    /**
     * Enqueue assets.
     *
     * @param string $hook Current admin hook.
     * @return void
     */
    public function enqueue_assets($hook)
    {
        if (false === strpos((string) $hook, 'cf7db')) {
            return;
        }

        wp_enqueue_style('cf7dbm-admin', CF7DBM_URL . 'assets/admin.css', array(), CF7DBM_VERSION);
        wp_enqueue_script('cf7dbm-admin', CF7DBM_URL . 'assets/admin.js', array('jquery'), CF7DBM_VERSION, true);
        wp_localize_script(
            'cf7dbm-admin',
            'cf7dbmAdmin',
            array(
                'confirmDelete' => __('Delete the selected entries?', 'cf7-database-manager'),
                'confirmEntry'  => __('Delete this entry?', 'cf7-database-manager'),
                'ajaxUrl'       => admin_url('admin-ajax.php'),
                'detailsNonce'  => wp_create_nonce('cf7dbm_entry_details'),
                'loadingText'   => __('Loading submission details...', 'cf7-database-manager'),
                'errorText'     => __('Unable to load the submission details. Please refresh and try again.', 'cf7-database-manager'),
            )
        );
    }

    /**
     * Render notices from redirects and dependency checks.
     *
     * @return void
     */
    public function render_notices()
    {
        if (! current_user_can('manage_options')) {
            return;
        }

        if (! $this->storage->is_cf7_active()) {
            echo '<div class="notice notice-warning"><p>' . esc_html__('Contact Form 7 is not active. The plugin UI is available, but submissions cannot be captured until Contact Form 7 is installed and activated.', 'cf7-database-manager') . '</p></div>';
        }

        if (empty($_GET['cf7dbm_notice'])) {
            return;
        }

        $messages = array(
            'settings_saved' => __('Settings saved.', 'cf7-database-manager'),
            'entry_saved'    => __('Entry updated.', 'cf7-database-manager'),
            'entry_deleted'  => __('Entry deleted.', 'cf7-database-manager'),
            'bulk_deleted'   => __('Selected entries deleted.', 'cf7-database-manager'),
            'bulk_updated'   => __('Selected entries updated.', 'cf7-database-manager'),
        );

        $notice = sanitize_key(wp_unslash((string) $_GET['cf7dbm_notice']));

        if (! isset($messages[$notice])) {
            return;
        }

        echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($messages[$notice]) . '</p></div>';
    }

    /**
     * Render dashboard page.
     *
     * @return void
     */
    public function render_dashboard()
    {
        $this->authorize();

        $summary = $this->storage->get_dashboard_summary();

        echo '<div class="wrap cf7dbm-wrap">';
        echo '<h1>' . esc_html__('CF7 Database Dashboard', 'cf7-database-manager') . '</h1>';
        echo '<div class="cf7dbm-cards">';
        $this->render_stat_card(__('Forms', 'cf7-database-manager'), (string) $summary['total_forms']);
        $this->render_stat_card(__('Submissions', 'cf7-database-manager'), (string) $summary['total_submissions']);
        $this->render_stat_card(__('Today\'s Submissions', 'cf7-database-manager'), (string) $summary['today_submissions']);
        $this->render_stat_card(__('Entries Per Page', 'cf7-database-manager'), (string) $this->settings->get('entries_per_page'));
        echo '</div>';

        echo '<div class="cf7dbm-panel">';
        echo '<h2>' . esc_html__('Forms Overview', 'cf7-database-manager') . '</h2>';

        if (empty($summary['per_form'])) {
            echo '<p>' . esc_html__('No forms have been registered yet. Submit a Contact Form 7 form once to start building the database tables automatically.', 'cf7-database-manager') . '</p>';
        } else {
            echo '<table class="widefat striped">';
            echo '<thead><tr><th>' . esc_html__('Form', 'cf7-database-manager') . '</th><th>' . esc_html__('Submissions', 'cf7-database-manager') . '</th><th>' . esc_html__('Latest Entry', 'cf7-database-manager') . '</th><th>' . esc_html__('Action', 'cf7-database-manager') . '</th></tr></thead>';
            echo '<tbody>';

            foreach ($summary['per_form'] as $item) {
                echo '<tr>';
                echo '<td>' . esc_html($item['form_title']) . '</td>';
                echo '<td>' . esc_html((string) $item['total_submissions']) . '</td>';
                echo '<td>' . wp_kses_post($this->render_latest_entry_overview($item['latest_entry'], $item['fields'])) . '</td>';
                echo '<td><a class="button button-secondary" href="' . esc_url($this->get_form_page_url($item['form_id'])) . '">' . esc_html__('Open Entries', 'cf7-database-manager') . '</a></td>';
                echo '</tr>';
            }

            echo '</tbody></table>';
        }

        echo '</div>';
        echo '</div>';
    }

    /**
     * Render settings page.
     *
     * @return void
     */
    public function render_settings()
    {
        $this->authorize();

        $settings = $this->settings->all();

        echo '<div class="wrap cf7dbm-wrap">';
        echo '<h1>' . esc_html__('CF7 Database Settings', 'cf7-database-manager') . '</h1>';
        echo '<form class="cf7dbm-panel cf7dbm-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('cf7dbm_save_settings');
        echo '<input type="hidden" name="action" value="cf7dbm_save_settings" />';
        echo '<label for="cf7dbm_entries_per_page">' . esc_html__('Entries per page', 'cf7-database-manager') . '</label>';
        echo '<input id="cf7dbm_entries_per_page" name="settings[entries_per_page]" type="number" min="5" max="200" value="' . esc_attr((string) $settings['entries_per_page']) . '" />';
        echo '<label for="cf7dbm_default_sort_order">' . esc_html__('Default sort order', 'cf7-database-manager') . '</label>';
        echo '<select id="cf7dbm_default_sort_order" name="settings[default_sort_order]">';
        echo '<option value="DESC"' . selected($settings['default_sort_order'], 'DESC', false) . '>' . esc_html__('Newest first', 'cf7-database-manager') . '</option>';
        echo '<option value="ASC"' . selected($settings['default_sort_order'], 'ASC', false) . '>' . esc_html__('Oldest first', 'cf7-database-manager') . '</option>';
        echo '</select>';
        echo '<label class="cf7dbm-checkbox"><input type="checkbox" name="settings[enable_db_indexing]" value="1"' . checked((int) $settings['enable_db_indexing'], 1, false) . ' /> ' . esc_html__('Enable submitted-at indexing for faster table queries', 'cf7-database-manager') . '</label>';
        submit_button(__('Save Settings', 'cf7-database-manager'));
        echo '</form>';
        echo '</div>';
    }

    /**
     * Render a single form page.
     *
     * @param int $form_id Form ID.
     * @return void
     */
    public function render_form_page($form_id)
    {
        $this->authorize();

        $contact_form = $this->storage->get_contact_form($form_id);
        if ($contact_form) {
            $this->storage->sync_form_schema($contact_form);
        }

        $record = $this->storage->get_form_record($form_id);

        echo '<div class="wrap cf7dbm-wrap">';
        echo '<h1>' . esc_html($record ? $record->form_title : sprintf(__('Form #%d', 'cf7-database-manager'), $form_id)) . '</h1>';

        if (! $record) {
            echo '<div class="cf7dbm-panel"><p>' . esc_html__('No submission data is available for this form yet. Submit the form once to create its table and start collecting entries.', 'cf7-database-manager') . '</p></div>';
            echo '</div>';
            return;
        }

        $search   = isset($_GET['s']) ? sanitize_text_field(wp_unslash((string) $_GET['s'])) : '';
        $orderby  = isset($_GET['orderby']) ? sanitize_key(wp_unslash((string) $_GET['orderby'])) : 'submitted_at';
        $order    = isset($_GET['order']) ? strtoupper(sanitize_key(wp_unslash((string) $_GET['order']))) : (string) $this->settings->get('default_sort_order');
        $page     = isset($_GET['paged']) ? absint(wp_unslash((string) $_GET['paged'])) : 1;
        $results  = $this->storage->get_form_entries($form_id, array('search' => $search, 'orderby' => $orderby, 'order' => $order, 'page' => $page));
        $schema   = $results['schema'];
        $visible  = $this->storage->get_visible_fields($schema);

        echo '<div class="cf7dbm-panel">';
        echo '<div class="cf7dbm-toolbar">';
        echo '<form method="get" class="cf7dbm-inline-form">';
        echo '<input type="hidden" name="page" value="' . esc_attr('cf7db-form-' . $form_id) . '" />';
        echo '<input type="search" name="s" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('Search submissions', 'cf7-database-manager') . '" />';
        submit_button(__('Search', 'cf7-database-manager'), 'secondary', '', false);
        echo '</form>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="cf7dbm-inline-form">';
        wp_nonce_field('cf7dbm_export_csv_' . $form_id);
        echo '<input type="hidden" name="action" value="cf7dbm_export_csv" />';
        echo '<input type="hidden" name="form_id" value="' . esc_attr((string) $form_id) . '" />';
        echo '<input type="hidden" name="search" value="' . esc_attr($search) . '" />';
        echo '<input type="hidden" name="orderby" value="' . esc_attr($orderby) . '" />';
        echo '<input type="hidden" name="order" value="' . esc_attr($order) . '" />';
        submit_button(__('Export CSV', 'cf7-database-manager'), 'button-primary', '', false);
        echo '</form>';
        echo '</div>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('cf7dbm_bulk_action_' . $form_id);
        echo '<input type="hidden" name="action" value="cf7dbm_bulk_action" />';
        echo '<input type="hidden" name="form_id" value="' . esc_attr((string) $form_id) . '" />';

        echo '<div class="cf7dbm-bulk-bar">';
        echo '<select name="bulk_action" class="cf7dbm-bulk-action">';
        echo '<option value="">' . esc_html__('Bulk actions', 'cf7-database-manager') . '</option>';
        echo '<option value="delete">' . esc_html__('Delete selected', 'cf7-database-manager') . '</option>';
        echo '<option value="update">' . esc_html__('Update selected field', 'cf7-database-manager') . '</option>';
        echo '</select>';
        echo '<select name="bulk_field" class="cf7dbm-bulk-field">';
        echo '<option value="">' . esc_html__('Choose field', 'cf7-database-manager') . '</option>';
        foreach ($schema as $field) {
            echo '<option value="' . esc_attr($field['name']) . '">' . esc_html($field['label']) . '</option>';
        }
        echo '</select>';
        echo '<input type="text" name="bulk_value" class="cf7dbm-bulk-value" placeholder="' . esc_attr__('New value', 'cf7-database-manager') . '" />';
        submit_button(__('Apply', 'cf7-database-manager'), 'secondary', '', false);
        echo '</div>';

        echo '<table class="widefat striped cf7dbm-table">';
        echo '<thead><tr>';
        echo '<td class="check-column"><input type="checkbox" class="cf7dbm-check-all" /></td>';
        echo '<th>' . wp_kses_post($this->render_sort_link($form_id, 'id', __('ID', 'cf7-database-manager'), $orderby, $order, $search)) . '</th>';
        echo '<th>' . wp_kses_post($this->render_sort_link($form_id, 'submitted_at', __('Submitted', 'cf7-database-manager'), $orderby, $order, $search)) . '</th>';
        foreach ($visible as $field) {
            echo '<th>' . wp_kses_post($this->render_sort_link($form_id, $field['column'], $field['label'], $orderby, $order, $search)) . '</th>';
        }
        echo '<th>' . esc_html__('Actions', 'cf7-database-manager') . '</th>';
        echo '</tr></thead><tbody>';

        if (empty($results['items'])) {
            echo '<tr><td colspan="' . esc_attr((string) (count($visible) + 4)) . '">' . esc_html__('No submissions found for the current filters.', 'cf7-database-manager') . '</td></tr>';
        } else {
            foreach ($results['items'] as $entry) {
                echo '<tr>';
                echo '<th class="check-column"><input type="checkbox" name="entry_ids[]" value="' . esc_attr((string) $entry['id']) . '" /></th>';
                echo '<td>' . esc_html((string) $entry['id']) . '</td>';
                echo '<td>' . esc_html((string) $entry['submitted_at']) . '</td>';
                foreach ($visible as $field) {
                    echo '<td>' . wp_kses_post($this->render_value_html(isset($entry[$field['column']]) ? $entry[$field['column']] : '', $field, false)) . '</td>';
                }
                echo '<td class="cf7dbm-actions">';
                echo '<button type="button" class="button button-secondary cf7dbm-view-entry" data-form-id="' . esc_attr((string) $form_id) . '" data-entry-id="' . esc_attr((string) $entry['id']) . '">' . esc_html__('View', 'cf7-database-manager') . '</button> ';
                echo '<a class="button button-secondary" href="' . esc_url($this->get_edit_entry_url($form_id, (int) $entry['id'])) . '">' . esc_html__('Edit', 'cf7-database-manager') . '</a> ';
                echo '<a class="button button-link-delete cf7dbm-delete-entry" href="' . esc_url($this->get_delete_entry_url($form_id, (int) $entry['id'])) . '">' . esc_html__('Delete', 'cf7-database-manager') . '</a>';
                echo '</td>';
                echo '</tr>';
            }
        }

        echo '</tbody></table>';
        echo '</form>';

        if ($results['total_pages'] > 1) {
            echo '<div class="tablenav"><div class="tablenav-pages">';
            echo wp_kses_post(
                paginate_links(
                    array(
                        'base'      => add_query_arg(array('paged' => '%#%'), $this->get_form_page_url($form_id, array('s' => $search, 'orderby' => $orderby, 'order' => $order))),
                        'format'    => '',
                        'current'   => max(1, $page),
                        'total'     => max(1, $results['total_pages']),
                        'type'      => 'plain',
                        'prev_text' => '&laquo;',
                        'next_text' => '&raquo;',
                    )
                )
            );
            echo '</div></div>';
        }

        echo '</div>';
        echo '<div class="cf7dbm-modal" hidden><div class="cf7dbm-modal-backdrop"></div><div class="cf7dbm-modal-panel"><button type="button" class="cf7dbm-modal-close">&times;</button><h2>' . esc_html__('Submission Details', 'cf7-database-manager') . '</h2><div class="cf7dbm-modal-body"></div></div></div>';
        echo '</div>';
    }

    /**
     * Render the dedicated entry edit page.
     *
     * @return void
     */
    public function render_edit_entry_page()
    {
        $this->authorize();

        $form_id  = isset($_GET['form_id']) ? absint(wp_unslash((string) $_GET['form_id'])) : 0;
        $entry_id = isset($_GET['entry']) ? absint(wp_unslash((string) $_GET['entry'])) : 0;
        $record   = $this->storage->get_form_record($form_id);
        $entry    = $this->storage->get_entry($form_id, $entry_id);

        echo '<div class="wrap cf7dbm-wrap">';

        if (! $record || ! $entry) {
            echo '<h1>' . esc_html__('Entry Not Found', 'cf7-database-manager') . '</h1>';
            echo '<div class="cf7dbm-panel"><p>' . esc_html__('The requested entry could not be found.', 'cf7-database-manager') . '</p>';
            echo '<p><a class="button button-secondary" href="' . esc_url($this->get_form_page_url($form_id)) . '">' . esc_html__('Back to Entries', 'cf7-database-manager') . '</a></p></div>';
            echo '</div>';
            return;
        }

        echo '<h1>' . sprintf(esc_html__('Edit Entry #%d', 'cf7-database-manager'), $entry_id) . '</h1>';
        echo '<p><a class="button button-secondary" href="' . esc_url($this->get_form_page_url($form_id)) . '">' . esc_html__('Back to Entries', 'cf7-database-manager') . '</a></p>';
        $this->render_edit_entry_panel($form_id, $entry, CF7DBM_Utils::decode_schema($record->fields), $this->get_form_page_url($form_id));
        echo '</div>';
    }

    /**
     * Handle settings save.
     *
     * @return void
     */
    public function handle_save_settings()
    {
        $this->authorize_post('cf7dbm_save_settings');
        $settings = isset($_POST['settings']) ? (array) wp_unslash($_POST['settings']) : array();
        $this->settings->update($settings);
        $this->storage->sync_all_indexes();
        wp_safe_redirect(add_query_arg('cf7dbm_notice', 'settings_saved', admin_url('admin.php?page=cf7db-settings')));
        exit;
    }

    /**
     * Handle single entry delete.
     *
     * @return void
     */
    public function handle_delete_entry()
    {
        $form_id  = isset($_REQUEST['form_id']) ? absint(wp_unslash((string) $_REQUEST['form_id'])) : 0;
        $entry_id = isset($_REQUEST['entry_id']) ? absint(wp_unslash((string) $_REQUEST['entry_id'])) : 0;

        $this->authorize_post('cf7dbm_delete_entry_' . $form_id . '_' . $entry_id);
        $this->storage->delete_entries($form_id, array($entry_id));
        wp_safe_redirect(add_query_arg('cf7dbm_notice', 'entry_deleted', $this->get_form_page_url($form_id)));
        exit;
    }

    /**
     * Handle bulk operations.
     *
     * @return void
     */
    public function handle_bulk_action()
    {
        $form_id     = isset($_POST['form_id']) ? absint(wp_unslash((string) $_POST['form_id'])) : 0;
        $entry_ids   = isset($_POST['entry_ids']) ? (array) wp_unslash($_POST['entry_ids']) : array();
        $bulk_action = isset($_POST['bulk_action']) ? sanitize_key(wp_unslash((string) $_POST['bulk_action'])) : '';

        $this->authorize_post('cf7dbm_bulk_action_' . $form_id);

        if ('delete' === $bulk_action) {
            $this->storage->delete_entries($form_id, $entry_ids);
            wp_safe_redirect(add_query_arg('cf7dbm_notice', 'bulk_deleted', $this->get_form_page_url($form_id)));
            exit;
        }

        if ('update' === $bulk_action) {
            $field = isset($_POST['bulk_field']) ? sanitize_text_field(wp_unslash((string) $_POST['bulk_field'])) : '';
            $value = isset($_POST['bulk_value']) ? wp_unslash($_POST['bulk_value']) : '';
            $this->storage->bulk_update_entries($form_id, $entry_ids, $field, $value);
            wp_safe_redirect(add_query_arg('cf7dbm_notice', 'bulk_updated', $this->get_form_page_url($form_id)));
            exit;
        }

        wp_safe_redirect($this->get_form_page_url($form_id));
        exit;
    }

    /**
     * Handle single entry update.
     *
     * @return void
     */
    public function handle_save_entry()
    {
        $form_id  = isset($_POST['form_id']) ? absint(wp_unslash((string) $_POST['form_id'])) : 0;
        $entry_id = isset($_POST['entry_id']) ? absint(wp_unslash((string) $_POST['entry_id'])) : 0;
        $values   = isset($_POST['entry']) ? (array) wp_unslash($_POST['entry']) : array();
        $redirect = isset($_POST['redirect_url']) ? esc_url_raw(wp_unslash((string) $_POST['redirect_url'])) : '';

        $this->authorize_post('cf7dbm_save_entry_' . $form_id . '_' . $entry_id);
        $this->storage->update_entry($form_id, $entry_id, $values);

        if (! $redirect) {
            $redirect = $this->get_form_page_url($form_id);
        }

        wp_safe_redirect(add_query_arg('cf7dbm_notice', 'entry_saved', $redirect));
        exit;
    }

    /**
     * Handle CSV export.
     *
     * @return void
     */
    public function handle_export_csv()
    {
        $form_id = isset($_POST['form_id']) ? absint(wp_unslash((string) $_POST['form_id'])) : 0;
        $search  = isset($_POST['search']) ? sanitize_text_field(wp_unslash((string) $_POST['search'])) : '';
        $orderby = isset($_POST['orderby']) ? sanitize_key(wp_unslash((string) $_POST['orderby'])) : 'submitted_at';
        $order   = isset($_POST['order']) ? sanitize_key(wp_unslash((string) $_POST['order'])) : 'DESC';

        $this->authorize_post('cf7dbm_export_csv_' . $form_id);

        $export = $this->storage->get_entries_for_export($form_id, $search, $orderby, $order);
        if (empty($export['record'])) {
            wp_die(esc_html__('Form data not found.', 'cf7-database-manager'));
        }

        $filename = sprintf('cf7-form-%d-%s.csv', $form_id, gmdate('Y-m-d-His', current_time('timestamp')));

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=' . $filename);

        $stream = fopen('php://output', 'w');
        $header = array('ID', 'Submitted At');

        foreach ($export['schema'] as $field) {
            $header[] = $field['label'];
        }

        fputcsv($stream, $header);

        foreach ($export['items'] as $entry) {
            $row = array((string) $entry['id'], (string) $entry['submitted_at']);
            foreach ($export['schema'] as $field) {
                $row[] = isset($entry[$field['column']]) ? (string) $entry[$field['column']] : '';
            }
            fputcsv($stream, $row);
        }

        fclose($stream);
        exit;
    }

    /**
     * Load submission details via AJAX for the modal.
     *
     * @return void
     */
    public function handle_get_entry_details()
    {
        $this->authorize();
        check_ajax_referer('cf7dbm_entry_details', 'nonce');

        $form_id  = isset($_POST['form_id']) ? absint(wp_unslash((string) $_POST['form_id'])) : 0;
        $entry_id = isset($_POST['entry_id']) ? absint(wp_unslash((string) $_POST['entry_id'])) : 0;

        if ($form_id < 1 || $entry_id < 1) {
            wp_send_json_error(
                array(
                    'message' => __('Invalid entry request.', 'cf7-database-manager'),
                ),
                400
            );
        }

        $record = $this->storage->get_form_record($form_id);
        $entry  = $this->storage->get_entry($form_id, $entry_id);

        if (! $record || ! $entry) {
            wp_send_json_error(
                array(
                    'message' => __('The requested submission could not be found.', 'cf7-database-manager'),
                ),
                404
            );
        }

        wp_send_json_success(
            array(
                'items' => $this->prepare_entry_details($entry, CF7DBM_Utils::decode_schema($record->fields)),
            )
        );
    }

    /**
     * Render an edit form for a single entry.
     *
     * @param int                           $form_id Form ID.
     * @param array<string,mixed>           $entry Entry data.
     * @param array<int,array<string,mixed>> $schema Field schema.
     * @param string                        $redirect_url Return URL after saving.
     * @return void
     */
    protected function render_edit_entry_panel($form_id, $entry, $schema, $redirect_url = '')
    {
        echo '<div class="cf7dbm-panel">';
        echo '<h2>' . sprintf(esc_html__('Edit Entry #%d', 'cf7-database-manager'), (int) $entry['id']) . '</h2>';
        echo '<form class="cf7dbm-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('cf7dbm_save_entry_' . $form_id . '_' . (int) $entry['id']);
        echo '<input type="hidden" name="action" value="cf7dbm_save_entry" />';
        echo '<input type="hidden" name="form_id" value="' . esc_attr((string) $form_id) . '" />';
        echo '<input type="hidden" name="entry_id" value="' . esc_attr((string) $entry['id']) . '" />';
        echo '<input type="hidden" name="redirect_url" value="' . esc_url($redirect_url) . '" />';

        foreach ($schema as $field) {
            $value = isset($entry[$field['column']]) ? (string) $entry[$field['column']] : '';
            echo '<label for="cf7dbm_field_' . esc_attr($field['column']) . '">' . esc_html($field['label']) . '</label>';

            if ('acceptance' === $field['type']) {
                echo '<select id="cf7dbm_field_' . esc_attr($field['column']) . '" name="entry[' . esc_attr($field['name']) . ']">';
                echo '<option value="Accepted"' . selected($value, 'Accepted', false) . '>' . esc_html__('Accepted', 'cf7-database-manager') . '</option>';
                echo '<option value="Not Accepted"' . selected($value, 'Not Accepted', false) . '>' . esc_html__('Not Accepted', 'cf7-database-manager') . '</option>';
                echo '</select>';
            } else {
                echo '<textarea id="cf7dbm_field_' . esc_attr($field['column']) . '" name="entry[' . esc_attr($field['name']) . ']" rows="3">' . esc_textarea($value) . '</textarea>';
            }
        }

        submit_button(__('Save Entry', 'cf7-database-manager'));
        echo '</form>';
        echo '</div>';
    }

    /**
     * Build detail data for the modal.
     *
     * @param array<string,mixed>        $entry Entry data.
     * @param array<int,array<string,mixed>> $schema Field schema.
     * @return array<int,array<string,string>>
     */
    protected function prepare_entry_details($entry, $schema)
    {
        $details   = array();
        $details[] = array('label' => 'ID', 'value' => (string) $entry['id']);
        $details[] = array('label' => __('Submitted', 'cf7-database-manager'), 'value' => (string) $entry['submitted_at']);

        foreach ($schema as $field) {
            $details[] = array(
                'label' => $field['label'],
                'value' => $this->render_value_html(isset($entry[$field['column']]) ? $entry[$field['column']] : '', $field, true),
            );
        }

        return $details;
    }

    /**
     * Render a sortable heading link.
     *
     * @param int    $form_id Form ID.
     * @param string $column Column name.
     * @param string $label Link label.
     * @param string $current Current column.
     * @param string $order Current order.
     * @param string $search Search term.
     * @return string
     */
    protected function render_sort_link($form_id, $column, $label, $current, $order, $search)
    {
        $next_order = ($current === $column && 'ASC' === $order) ? 'DESC' : 'ASC';
        $url        = $this->get_form_page_url($form_id, array('orderby' => $column, 'order' => $next_order, 's' => $search));

        return '<a href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
    }

    /**
     * Render a stored value for tables and modals.
     *
     * @param string|null          $value Stored value.
     * @param array<string,mixed>  $field Field schema.
     * @param bool                 $full Whether full rendering is requested.
     * @return string
     */
    protected function render_value_html($value, $field, $full)
    {
        if (null === $value || '' === $value) {
            return '<span class="cf7dbm-empty">' . esc_html__('Empty', 'cf7-database-manager') . '</span>';
        }

        if ('file' === $field['type']) {
            $parts = CF7DBM_Utils::split_value_list($value);
            $html  = array();

            foreach ($parts as $url) {
                if (CF7DBM_Utils::is_image_url($url)) {
                    $html[] = '<a href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer"><img class="cf7dbm-thumb" src="' . esc_url($url) . '" alt="" /></a>';
                } else {
                    $html[] = '<a href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer">' . esc_html(wp_basename($url)) . '</a>';
                }
            }

            return implode(' ', $html);
        }

        $output = esc_html((string) $value);

        if (! $full && strlen((string) $value) > 80) {
            $output = esc_html(wp_html_excerpt((string) $value, 80, '...'));
        }

        return nl2br($output);
    }

    /**
     * Render a dashboard metric card.
     *
     * @param string $label Card label.
     * @param string $value Card value.
     * @return void
     */
    protected function render_stat_card($label, $value)
    {
        echo '<div class="cf7dbm-card"><span class="cf7dbm-card-label">' . esc_html($label) . '</span><strong class="cf7dbm-card-value">' . esc_html($value) . '</strong></div>';
    }

    /**
     * Render latest entry text on the dashboard.
     *
     * @param array<string,mixed>|null   $entry Latest entry.
     * @param array<int,array<string,mixed>> $fields Field schema.
     * @return string
     */
    protected function render_latest_entry_overview($entry, $fields)
    {
        if (empty($entry)) {
            return '<span class="cf7dbm-empty">' . esc_html__('No submissions yet', 'cf7-database-manager') . '</span>';
        }

        $parts = array('<strong>' . esc_html((string) $entry['submitted_at']) . '</strong>');
        foreach (array_slice($this->storage->get_visible_fields($fields), 0, 3) as $field) {
            if (! empty($entry[$field['column']])) {
                $parts[] = esc_html($field['label'] . ': ' . wp_html_excerpt((string) $entry[$field['column']], 40, '...'));
            }
        }

        return implode('<br />', $parts);
    }

    /**
     * Get a form page URL.
     *
     * @param int                 $form_id Form ID.
     * @param array<string,mixed> $args Extra args.
     * @return string
     */
    protected function get_form_page_url($form_id, $args = array())
    {
        return add_query_arg($args, admin_url('admin.php?page=cf7db-form-' . absint($form_id)));
    }

    /**
     * Get the dedicated edit entry URL.
     *
     * @param int $form_id Form ID.
     * @param int $entry_id Entry ID.
     * @return string
     */
    protected function get_edit_entry_url($form_id, $entry_id)
    {
        return add_query_arg(
            array(
                'page'    => 'cf7db-entry-edit',
                'form_id' => absint($form_id),
                'entry'   => absint($entry_id),
            ),
            admin_url('admin.php')
        );
    }

    /**
     * Get a nonce-protected delete URL.
     *
     * @param int $form_id Form ID.
     * @param int $entry_id Entry ID.
     * @return string
     */
    protected function get_delete_entry_url($form_id, $entry_id)
    {
        $url = add_query_arg(
            array(
                'action'   => 'cf7dbm_delete_entry',
                'form_id'  => absint($form_id),
                'entry_id' => absint($entry_id),
            ),
            admin_url('admin-post.php')
        );

        return wp_nonce_url($url, 'cf7dbm_delete_entry_' . absint($form_id) . '_' . absint($entry_id));
    }

    /**
     * Ensure the current user can manage the plugin.
     *
     * @return void
     */
    protected function authorize()
    {
        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to access this page.', 'cf7-database-manager'));
        }
    }

    /**
     * Ensure POST actions are valid.
     *
     * @param string $nonce_action Nonce action key.
     * @return void
     */
    protected function authorize_post($nonce_action)
    {
        $this->authorize();
        check_admin_referer($nonce_action);
    }
}
