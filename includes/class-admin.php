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
        add_action('admin_post_cf7dbm_restore_entry', array($this, 'handle_restore_entry'));
        add_action('admin_post_cf7dbm_restore_entry', array($this, 'handle_restore_entry'));
        add_action('admin_post_cf7dbm_delete_permanently', array($this, 'handle_permanent_delete_entry'));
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


    public function handle_restore_entry()
    {
        $form_id  = isset($_REQUEST['form_id']) ? absint($_REQUEST['form_id']) : 0;
        $entry_id = isset($_REQUEST['entry_id']) ? absint($_REQUEST['entry_id']) : 0;

        $this->authorize_post('cf7dbm_restore_entry_' . $form_id . '_' . $entry_id);

        $this->storage->restore_entries($form_id, array($entry_id));

        wp_safe_redirect($this->get_form_page_url($form_id));
        exit;
    }


    public function handle_permanent_delete_entry()
    {
        $form_id  = isset($_REQUEST['form_id']) ? absint($_REQUEST['form_id']) : 0;
        $entry_id = isset($_REQUEST['entry_id']) ? absint($_REQUEST['entry_id']) : 0;

        $this->authorize_post('cf7dbm_delete_permanently_' . $form_id . '_' . $entry_id);

        $this->storage->permanently_delete_entries($form_id, array($entry_id));

        wp_safe_redirect($this->get_form_page_url($form_id, array('status' => 'trash')));
        exit;
    }

    protected function get_restore_entry_url($form_id, $entry_id)
    {
        $url = add_query_arg(
            array(
                'action'   => 'cf7dbm_restore_entry',
                'form_id'  => absint($form_id),
                'entry_id' => absint($entry_id),
            ),
            admin_url('admin-post.php')
        );

        return wp_nonce_url($url, 'cf7dbm_restore_entry_' . $form_id . '_' . $entry_id);
    }
    protected function get_permanent_delete_url($form_id, $entry_id)
    {
        $url = add_query_arg(
            array(
                'action'   => 'cf7dbm_delete_permanently',
                'form_id'  => absint($form_id),
                'entry_id' => absint($entry_id),
            ),
            admin_url('admin-post.php')
        );

        return wp_nonce_url($url, 'cf7dbm_delete_permanently_' . $form_id . '_' . $entry_id);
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
        wp_enqueue_media();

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

        echo '<div class="wrap">';
        echo '<h1 class="wp-heading-inline">' . esc_html__('CF7 Database Dashboard', 'cf7-database-manager') . '</h1>';
        echo '<a href="' . esc_url( admin_url('admin.php?page=wpcf7-new') ) . '" class="page-title-action">' . esc_html__('Create Form', 'cf7-database-manager') . '</a>';
        echo '<hr class="wp-header-end">';
        echo '<h2 class="screen-reader-text">' . esc_html__('CF7 Database Dashboard', 'cf7-database-manager') . 'Filter pages list</h2>';
        echo '<div class="cf7dbm-cards">';
        $this->render_stat_card(__('Forms', 'cf7-database-manager'), (string) $summary['total_forms']);
        $this->render_stat_card(__('Submissions', 'cf7-database-manager'), (string) $summary['total_submissions']);
        $this->render_stat_card(__('Today\'s Submissions', 'cf7-database-manager'), (string) $summary['today_submissions']);
        $this->render_stat_card(__('Entries Per Page', 'cf7-database-manager'), (string) $this->settings->get('entries_per_page'));
        $this->render_stat_card(__('This Month Entries', 'cf7-database-manager'), (string) $summary['this_month']);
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
                $form_id = (int) $item['form_id'];
                echo '<tr>';
                echo '<td>' . esc_html($item['form_title']) . '</td>';
                echo '<td>' . esc_html((string) $item['total_submissions']) . '</td>';
                echo '<td>' . wp_kses_post($this->render_latest_entry_overview($item['latest_entry'], $item['fields'])) . '</td>';
                echo '<td><a class="button button-secondary" href="' . esc_url($this->get_form_page_url($item['form_id'])) . '">' . esc_html__('Open Entries', 'cf7-database-manager') . '</a>&nbsp;<a class="button" href="' . esc_url(admin_url('admin.php?page=wpcf7&post=' . $form_id . '&action=edit')) . '">'. esc_html__('Edit Form', 'cf7-database-manager') . '</a></td>';
                echo '</tr>';
            }

            echo '</tbody></table>';
        }

        echo '</div>';
        echo '</div>';
        // ======================
        // Recent Entries Section
        // ======================

        $limit = (int) $this->settings->get('recent_entries_limit');
        $recent_entries = $this->storage->get_recent_entries($limit);

        echo '<div class="cf7dbm-panel">';
        echo '<h2>' . esc_html__('Recent Entries', 'cf7-database-manager') . '</h2>';

        if (empty($recent_entries)) {
            echo '<p>' . esc_html__('No recent submissions found.', 'cf7-database-manager') . '</p>';
        } else {

            echo '<ul class="cf7dbm-recent-entries">';

            foreach ($recent_entries as $entry) {

                echo '<li>';
                echo sprintf(
                    esc_html__('From "%1$s" on %2$s', 'cf7-database-manager'),
                    esc_html($entry['name']),
                    esc_html($entry['time'])
                );
                echo '</li>';
            }

            echo '</ul>';
        }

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

        echo '<div class="wrap">';
        echo '<h1>' . esc_html__('CF7 Database Settings', 'cf7-database-manager') . '</h1>';
        echo '<form class="cf7dbm-panel cf7dbm-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('cf7dbm_save_settings');
        echo '<input type="hidden" name="action" value="cf7dbm_save_settings" />';
        echo '<label for="cf7dbm_entries_per_page">' . esc_html__('Entries per page', 'cf7-database-manager') . '</label>';
        echo '<input id="cf7dbm_entries_per_page" name="settings[entries_per_page]" type="number" min="5" max="200" value="' . esc_attr((string) $settings['entries_per_page']) . '" />';
        echo '<p class="description">' . esc_html__('Set how many entries to display per page (between 5 and 200).', 'cf7-database-manager') . '</p>';
        echo '<label for="cf7dbm_default_sort_order">' . esc_html__('Default sort order', 'cf7-database-manager') . '</label>';
        echo '<select id="cf7dbm_default_sort_order" name="settings[default_sort_order]">';
        echo '<option value="DESC"' . selected($settings['default_sort_order'], 'DESC', false) . '>' . esc_html__('Newest first', 'cf7-database-manager') . '</option>';
        echo '<option value="ASC"' . selected($settings['default_sort_order'], 'ASC', false) . '>' . esc_html__('Oldest first', 'cf7-database-manager') . '</option>';
        echo '</select>';
        echo '<p class="description">' . esc_html__('Default sorting option', 'cf7-database-manager') . '</p>';
        echo '<label for="cf7dbm_recent_entries_limit">' . esc_html__('Recent entries limit', 'cf7-database-manager') . '</label>';
        echo '<input id="cf7dbm_recent_entries_limit" name="settings[recent_entries_limit]" type="number" min="1" max="50" value="' . esc_attr((string) $settings['recent_entries_limit']) . '" />';
        echo '<p class="description">' . esc_html__('Set how many recent submissions to display.', 'cf7-database-manager') . '</p>';
        echo '<label for="cf7dbm_ignore_fields">' . esc_html__('Ignore Fields (comma separated)', 'cf7-database-manager') . '</label>';
        echo '<textarea id="cf7dbm_ignore_fields" name="settings[ignore_fields]" rows="4" placeholder="page_title, page_slug, custom_tag">' . esc_textarea($settings['ignore_fields']) . '</textarea>';
        echo '<p class="description">' . esc_html__('Enter field names separated by comma or new line. These fields will be ignored during storage.', 'cf7-database-manager') . '</p>';
        echo '<label class="cf7dbm-checkbox"><input type="checkbox" name="settings[enable_db_indexing]" value="1"' . checked((int) $settings['enable_db_indexing'], 1, false) . ' /> ' . esc_html__('Enable submitted-at indexing for faster table queries', 'cf7-database-manager') . '</label>';
        
        echo '<label class="cf7dbm-checkbox"><input type="checkbox" name="settings[enable_editing]" value="1"' . checked((int) $settings['enable_editing'], 1, false) . ' />' . esc_html__('Enable editing for records', 'cf7-database-manager') . '</label>';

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

        echo '<div class="wrap">';
        echo '<h1 class="wp-heading-inline">' . esc_html($record ? $record->form_title : sprintf(__('Form #%d', 'cf7-database-manager'), $form_id)) . '</h1>';
        echo '<a href="' . esc_url( admin_url('admin.php?page=wpcf7&post=' . $form_id . '&action=edit') ) . '" class="page-title-action">Edit Form</a>';
        echo '<hr class="wp-header-end">';
        echo '<h2 class="screen-reader-text">Filter pages list</h2>';

        // if (! $record) {
        //     echo '<div class="cf7dbm-panel"><p>' . esc_html__('No submission data is available for this form yet. Submit the form once to create its table and start collecting entries.', 'cf7-database-manager') . '</p></div>';
        //     echo '</div>';
        //     return;
        // }

        $search = isset($_GET['s']) ? sanitize_text_field(wp_unslash((string) $_GET['s'])) : '';
        $orderby  = isset($_GET['orderby']) ? sanitize_key(wp_unslash((string) $_GET['orderby'])) : 'submitted_at';
        $order    = isset($_GET['order']) ? strtoupper(sanitize_key(wp_unslash((string) $_GET['order']))) : (string) $this->settings->get('default_sort_order');
        $page     = isset($_GET['paged']) ? absint(wp_unslash((string) $_GET['paged'])) : 1;
        $current_status = isset($_GET['status']) ? sanitize_key(wp_unslash($_GET['status'])) : 'active';
        $results  = $this->storage->get_form_entries($form_id, array(
            'search' => $search,
            'orderby' => $orderby,
            'order' => $order,
            'page' => $page,
            'status' => $current_status, // ADD THIS
        ));
        $schema   = $results['schema'];
        $visible  = $this->storage->get_visible_fields($schema);

        // echo '<div class="cf7dbm-panel">';


        $counts = $this->storage->get_entry_counts($form_id);
        $current_status = isset($_GET['status']) ? sanitize_key($_GET['status']) : 'active';

        $selected_month = isset($_GET['m']) ? sanitize_text_field($_GET['m']) : '0';
        $months = $this->storage->get_available_months($form_id);

        $query_args = array('status'  => 'active','s' => $search, 'orderby' => $orderby, 'order'   => $order,);
        $all_url = $this->get_form_page_url($form_id, $query_args);
        $trash_url = $this->get_form_page_url($form_id, ['status' => 'trash']);
        $editing_enabled = (int) $this->settings->get('enable_editing');

        echo '<ul class="subsubsub">';

        // ALL
        echo '<li class="all">';
        echo '<a href="' . esc_url($all_url) . '" class="' . ($current_status === 'active' ? 'current' : '') . '" ' . ($current_status === 'active' ? 'aria-current="page"' : '') . '>';
        echo esc_html__('All', 'cf7-database-manager') . ' <span class="count">(' . (int) $counts['active'] . ')</span>';
        echo '</a>';
        if ((int) $counts['trash'] > 0) {

            echo ' |</li>';

            // ACTIVE
            echo '<li class="active">';
            echo '<a href="' . esc_url($this->get_form_page_url($form_id, ['status'=>'active'])) . '" class="' . ($current_status === 'active' ? 'current' : '') . '" ' . ($current_status === 'active' ? 'aria-current="page"' : '') . '>';
            echo 'Active <span class="count">(' . (int) $counts['active'] . ')</span>';
            echo '</a> |</li>';

            // TRASH
            echo '<li class="trash">';
            echo '<a href="' . esc_url($this->get_form_page_url($form_id, ['status'=>'trash'])) . '" class="' . ($current_status === 'trash' ? 'current' : '') . '" ' . ($current_status === 'trash' ? 'aria-current="page"' : '') . '>';
            echo 'Trash <span class="count">(' . (int) $counts['trash'] . ')</span>';
            echo '</a></li>';

        } else {
            echo '</li>'; // close ALL only
        }
        echo '</ul>';

        echo '<div class="cf7dbm-toolbar">';
        echo '<form method="get" class="cf7dbm-inline-form">';
        echo '<input type="hidden" name="page" value="' . esc_attr('cf7db-form-' . $form_id) . '" />';
        echo '<input type="search" name="s" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('Search submissions', 'cf7-database-manager') . '" />';
        submit_button(__('Search', 'cf7-database-manager'), 'secondary', '', false);
        echo '</form>';

        echo '<form method="post" enctype="multipart/form-data" action="' . esc_url(admin_url('admin-post.php')) . '" class="cf7dbm-inline-form">';
        wp_nonce_field('cf7dbm_export_csv_' . $form_id);
        echo '<input type="hidden" name="action" value="cf7dbm_export_csv" />';
        echo '<input type="hidden" name="form_id" value="' . esc_attr((string) $form_id) . '" />';
        echo '<input type="hidden" name="search" value="' . esc_attr($search) . '" />';
        echo '<input type="hidden" name="orderby" value="' . esc_attr($orderby) . '" />';
        echo '<input type="hidden" name="order" value="' . esc_attr($order) . '" />';
        submit_button(__('Export CSV', 'cf7-database-manager'), 'button-primary', '', false);
        echo '</form>';
        echo '</div>';

        echo '<form method="post" enctype="multipart/form-data" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('cf7dbm_bulk_action_' . $form_id);
        echo '<input type="hidden" name="action" value="cf7dbm_bulk_action" />';
        echo '<input type="hidden" name="form_id" value="' . esc_attr((string) $form_id) . '" />';
        
        echo '<input type="hidden" name="bulk_field" />';
        echo '<input type="hidden" name="bulk_value" />';

        
        echo '<select name="bulk_action" class="cf7dbm-bulk-action">';
        echo '<option value="">' . esc_html__('Bulk actions', 'cf7-database-manager') . '</option>';
        if ($current_status === 'trash') {
            echo '<option value="restore">' . esc_html__('Restore', 'cf7-database-manager') . '</option>';
            echo '<option value="delete_permanently">' . esc_html__('Delete Permanently', 'cf7-database-manager') . '</option>';
        } else {
            if ($editing_enabled) echo '<option value="update">' . esc_html__('Edit Selected', 'cf7-database-manager') . '</option>';
            echo '<option value="delete">' . esc_html__('Move to Trash', 'cf7-database-manager') . '</option>';
            echo '<option value="export">' . esc_html__('Export Selected', 'cf7-database-manager') . '</option>';
        }
        echo '</select>';
        submit_button(__('Apply', 'cf7-database-manager'), 'secondary', '', false);



        echo '<div class="alignleft actions">';
        echo '<label for="filter-by-date" class="screen-reader-text">Filter by date</label>';
        echo '<select name="m" id="filter-by-date">';
        echo '<option value="0"' . selected($selected_month, '0', false) . '>All dates</option>';
        foreach ($months as $month) {
            echo '<option value="' . esc_attr($month->ym) . '" ' . selected($selected_month, $month->ym, false) . '>';
            echo esc_html($month->label);
            echo '</option>';
        }
        echo '</select>';
        echo '<input type="submit" class="button" value="Filter">';
        echo '</div>';

        $total_items  = (int) $results['total_items'];
        $total_pages  = max(1, (int) $results['total_pages']);
        $current_page = max(1, (int) $page);

        $current_status = isset($_GET['status']) 
            ? sanitize_text_field($_GET['status']) 
            : 'active';

        $base_args = array_filter(array(
            's'       => (string) $search,
            'orderby' => (string) $orderby,
            'order'   => (string) $order,
            'status'  => (string) $current_status,
        ), function ($v) {
            return $v !== '';
        });

        $base_url = $this->get_form_page_url($form_id, $base_args);

        $first_url = add_query_arg('paged', 1, $base_url);
        $prev_url  = add_query_arg('paged', max(1, $current_page - 1), $base_url);
        $next_url  = add_query_arg('paged', min($total_pages, $current_page + 1), $base_url);
        $last_url  = add_query_arg('paged', $total_pages, $base_url);

        echo '<div class="tablenav-pages">';
        echo '<span class="displaying-num">' . esc_html($total_items . ' items') . '</span>';
        echo '<span class="pagination-links">';
        if ($current_page > 1) {
            echo '<a class="first-page button" href="' . esc_url($first_url) . '">';
            echo '<span class="screen-reader-text">First page</span><span aria-hidden="true">«</span></a>';
        } else {
            echo '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">«</span>';
        }
        if ($current_page > 1) {
            echo '<a class="prev-page button" href="' . esc_url($prev_url) . '">';
            echo '<span class="screen-reader-text">Previous page</span><span aria-hidden="true">‹</span></a>';
        } else {
            echo '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">‹</span>';
        }
        echo '<span class="paging-input">';
        echo '<label for="current-page-selector" class="screen-reader-text">Current Page</label>';
        echo '<input class="current-page" id="current-page-selector" type="text" name="paged" value="' . esc_attr($current_page) . '" size="1" aria-describedby="table-paging" />';
        echo '<span class="tablenav-paging-text"> of <span class="total-pages">' . esc_html($total_pages) . '</span></span>';
        echo '</span>';
        if ($current_page < $total_pages) {
            echo '<a class="next-page button" href="' . esc_url($next_url) . '">';
            echo '<span class="screen-reader-text">Next page</span><span aria-hidden="true">›</span></a>';
        } else {
            echo '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">›</span>';
        }
        if ($current_page < $total_pages) {
            echo '<a class="last-page button" href="' . esc_url($last_url) . '">';
            echo '<span class="screen-reader-text">Last page</span><span aria-hidden="true">»</span></a>';
        } else {
            echo '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">»</span>';
        }
        echo '</span>';
        echo '</div>';


        echo '<table class="widefat striped cf7dbm-table">';
        echo '<thead><tr>';
        echo '<td class="check-column"><input type="checkbox" class="cf7dbm-check-all" /></td>';
        echo $this->render_sort_link($form_id, 'id', 'ID', $orderby, $order, $search, $current_status);
        echo $this->render_sort_link($form_id, 'submitted_at', 'Submitted', $orderby, $order, $search, $current_status);

        foreach ($visible as $field) {
            echo $this->render_sort_link($form_id, $field['column'], $field['label'], $orderby, $order, $search, $current_status);
        }
        echo '<th>' . esc_html__('Actions', 'cf7-database-manager') . '</th>';
        echo '</tr></thead><tbody>';

        echo '
        <tr class="cf7dbm-bulk-edit-row" style="display:none;">
        <td colspan="' . (count($visible) + 4) . '">

        <fieldset class="inline-edit-col-left">
            <div class="inline-edit-col">

                <h4>Bulk Edit</h4>

                <div class="cf7dbm-selected-items"></div>

            </div>
        </fieldset>

        <fieldset class="inline-edit-col-right">
            <div class="inline-edit-col">

                <label>
                    <span class="title">Field</span>
                    <select class="cf7dbm-bulk-field">
                        <option value="">— No Change —</option>';
                        
        foreach ($schema as $field) {
            echo '<option value="' . esc_attr($field['name']) . '">' . esc_html($field['label']) . '</option>';
        }

        echo '</select>
                </label>

                <label>
                    <span class="title">Value</span>
                    <input type="text" class="cf7dbm-bulk-value" />
                </label>

            </div>
        </fieldset>

        <p class="submit inline-edit-save">
            <button type="button" class="button button-primary cf7dbm-bulk-update">Update</button>
            <button type="button" class="button cf7dbm-bulk-cancel">Cancel</button>
        </p>

        </td>
        </tr>';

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
                if ($editing_enabled) {
                    echo '<a class="button button-secondary" href="' . esc_url($this->get_edit_entry_url($form_id, (int) $entry['id'])) . '">'. esc_html__('Edit', 'cf7-database-manager') . '</a> ';
                }
                if ($current_status === 'trash') {
                    echo '<a class="button button-secondary" href="' . esc_url($this->get_restore_entry_url($form_id, (int)$entry['id'])) . '">Restore</a> ';
                    echo '<a class="button button-link-delete cf7dbm-delete-permanent" href="' . esc_url($this->get_permanent_delete_url($form_id, (int)$entry['id'])) . '">Delete Permanently</a>';
                } else {
                    echo '<a class="button button-link-delete cf7dbm-delete-entry" href="' . esc_url($this->get_delete_entry_url($form_id, (int)$entry['id'])) . '">Trash</a>';
                }
                echo '</td>';
                echo '</tr>';
            }
        }

        echo '</tbody>';
        echo '<tfoot><tr>';
        echo '<td class="check-column"><input type="checkbox" class="cf7dbm-check-all" /></td>';
        echo $this->render_sort_link($form_id, 'id', 'ID', $orderby, $order, $search, $current_status);
        echo $this->render_sort_link($form_id, 'submitted_at', 'Submitted', $orderby, $order, $search, $current_status);

        foreach ($visible as $field) {
            echo $this->render_sort_link($form_id, $field['column'], $field['label'], $orderby, $order, $search, $current_status);
        }
        echo '<th>' . esc_html__('Actions', 'cf7-database-manager') . '</th>';
        echo '</tr></tfoot>';
        echo '</table>';
        echo '</form>';

        echo '<div class="tablenav bottom">';
        echo '<div class="alignleft actions bulkactions">';
        echo '<label for="bulk-action-selector-bottom" class="screen-reader-text">Select bulk action</label>';
                echo '<select name="bulk_action" class="cf7dbm-bulk-action">';
                echo '<option value="">' . esc_html__('Bulk actions', 'cf7-database-manager') . '</option>';
                if ($current_status === 'trash') {
                    echo '<option value="restore">' . esc_html__('Restore', 'cf7-database-manager') . '</option>';
                    echo '<option value="delete_permanently">' . esc_html__('Delete Permanently', 'cf7-database-manager') . '</option>';
                } else {
                    if ($editing_enabled) echo '<option value="update">' . esc_html__('Edit Selected', 'cf7-database-manager') . '</option>';
                    echo '<option value="delete">' . esc_html__('Move to Trash', 'cf7-database-manager') . '</option>';
                    echo '<option value="export">' . esc_html__('Export Selected', 'cf7-database-manager') . '</option>';
                }
                echo '</select>';
                submit_button(__('Apply', 'cf7-database-manager'), 'secondary', '', false);
        echo '</div>';
        echo '<div class="alignleft actions">';
        echo '</div>';

                if ($results['total_pages'] > 1) {
                    $total_items  = (int) $results['total_items'];
                    $total_pages  = max(1, (int) $results['total_pages']);
                    $current_page = max(1, (int) $page);

                    $base_args = array_filter(array(
                        's'       => (string) $search,
                        'orderby' => (string) $orderby,
                        'order'   => (string) $order,
                        'status'  => (string) $current_status,
                    ), function ($v) {
                        return $v !== '';
                    });

                    $base_url = $this->get_form_page_url($form_id, $base_args);

                    $first_url = add_query_arg('paged', 1, $base_url);
                    $prev_url  = add_query_arg('paged', max(1, $current_page - 1), $base_url);
                    $next_url  = add_query_arg('paged', min($total_pages, $current_page + 1), $base_url);
                    $last_url  = add_query_arg('paged', $total_pages, $base_url);

                    echo '<div class="tablenav-pages">';

                    // Items count
                    echo '<span class="displaying-num">' . esc_html($total_items . ' items') . '</span>';

                    // Pagination wrapper
                    echo '<span class="pagination-links">';

                    // FIRST «
                    if ($current_page > 1) {
                        echo '<a class="first-page button" href="' . esc_url($first_url) . '">';
                        echo '<span class="screen-reader-text">First page</span>';
                        echo '<span aria-hidden="true">«</span>';
                        echo '</a>';
                    } else {
                        echo '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">«</span>';
                    }

                    // PREV ‹
                    if ($current_page > 1) {
                        echo '<a class="prev-page button" href="' . esc_url($prev_url) . '">';
                        echo '<span class="screen-reader-text">Previous page</span>';
                        echo '<span aria-hidden="true">‹</span>';
                        echo '</a>';
                    } else {
                        echo '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">‹</span>';
                    }

                    // CURRENT PAGE (exact WP structure)
                    echo '<span class="screen-reader-text">Current Page</span>';
                    echo '<span class="paging-input">';
                    echo '<span class="tablenav-paging-text">';
                    echo sprintf(
                        '%1$d of <span class="total-pages">%2$d</span>',
                        $current_page,
                        $total_pages
                    );
                    echo '</span></span>';

                    // NEXT ›
                    if ($current_page < $total_pages) {
                        echo '<a class="next-page button" href="' . esc_url($next_url) . '">';
                        echo '<span class="screen-reader-text">Next page</span>';
                        echo '<span aria-hidden="true">›</span>';
                        echo '</a>';
                    } else {
                        echo '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">›</span>';
                    }

                    // LAST »
                    if ($current_page < $total_pages) {
                        echo '<a class="last-page button" href="' . esc_url($last_url) . '">';
                        echo '<span class="screen-reader-text">Last page</span>';
                        echo '<span aria-hidden="true">»</span>';
                        echo '</a>';
                    } else {
                        echo '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">»</span>';
                    }

                    echo '</span>'; // .pagination-links
                    echo '</div>'; // .tablenav-pages
                }
        echo '<br class="clear">';
        echo '</div>';
        // echo '</div>';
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

        echo '<div class="wrap">';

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
        $form_id   = isset($_POST['form_id']) ? absint(wp_unslash((string) $_POST['form_id'])) : 0;

        $entry_ids = isset($_POST['entry_ids']) 
            ? array_map('absint', (array) wp_unslash($_POST['entry_ids'])) 
            : array();

        $bulk_action = isset($_POST['bulk_action']) 
            ? sanitize_key(wp_unslash((string) $_POST['bulk_action'])) 
            : '';

        $this->authorize_post('cf7dbm_bulk_action_' . $form_id);

        if (empty($entry_ids) || empty($bulk_action)) {
            wp_safe_redirect((string) $this->get_form_page_url($form_id));
            exit;
        }

        // MOVE TO TRASH
        if ($bulk_action === 'delete') {
            $this->storage->delete_entries($form_id, $entry_ids);
        }

        // RESTORE
        elseif ($bulk_action === 'restore') {
            $this->storage->restore_entries($form_id, $entry_ids);
        }

        // DELETE PERMANENTLY
        elseif ($bulk_action === 'delete_permanently') {
            $this->storage->permanently_delete_entries($form_id, $entry_ids);
        }

        // EXPORT
        elseif ($bulk_action === 'export') {
            $this->handle_export_selected($form_id, $entry_ids);
            exit;
        }

        // UPDATE
        elseif ($bulk_action === 'update') {
            $field = isset($_POST['bulk_field']) ? sanitize_text_field(wp_unslash((string) $_POST['bulk_field'])) : '';
            $value = isset($_POST['bulk_value']) ? wp_unslash($_POST['bulk_value']) : '';

            $this->storage->bulk_update_entries($form_id, $entry_ids, $field, $value);
        }

        // SAFE REDIRECT
        $redirect_url = (string) $this->get_form_page_url($form_id);

        wp_safe_redirect($redirect_url);
        exit;
    }

    /**
     * Handle single entry update.
     *
     * @return void
     */
    public function handle_save_entry()
    {
        $form_id  = isset($_POST['form_id']) ? absint($_POST['form_id']) : 0;
        $entry_id = isset($_POST['entry_id']) ? absint($_POST['entry_id']) : 0;

        $values   = isset($_POST['entry']) ? (array) $_POST['entry'] : array();
        $redirect = isset($_POST['redirect_url']) ? esc_url_raw($_POST['redirect_url']) : '';

        $this->authorize_post('cf7dbm_save_entry_' . $form_id . '_' . $entry_id);

        // =========================
        // 🔥 NORMALIZE VALUES (Media Library Mode)
        // =========================
        foreach ($values as $key => $val) {

            // Convert arrays to string
            if (is_array($val)) {
                $val = implode(', ', array_map('strval', $val));
            }

            // Prevent NULL issues (PHP 8+)
            if ($val === null) {
                $val = '';
            }

            // Clean extra commas/spaces
            $val = trim(preg_replace('/\s*,\s*/', ', ', (string) $val));

            $values[$key] = $val;
        }

        // =========================
        // SAVE ENTRY
        // =========================
        $this->storage->update_entry($form_id, $entry_id, $values);

        if (!$redirect) {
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
        echo '<h2>' . sprintf(esc_html__('qwe Edit Entry #%d', 'cf7-database-manager'), (int) $entry['id']) . '</h2>';
        echo '<form class="cf7dbm-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('cf7dbm_save_entry_' . $form_id . '_' . (int) $entry['id']);
        echo '<input type="hidden" name="action" value="cf7dbm_save_entry" />';
        echo '<input type="hidden" name="form_id" value="' . esc_attr((string) $form_id) . '" />';
        echo '<input type="hidden" name="entry_id" value="' . esc_attr((string) $entry['id']) . '" />';
        echo '<input type="hidden" name="redirect_url" value="' . esc_url($redirect_url) . '" />';

        foreach ($schema as $field) {
            $skip_fields = ['full_number', 'user-mobile-country-code'];
            if (in_array(strtolower($field['name']), $skip_fields, true)) {
                continue;
            }
            $value = isset($entry[$field['column']]) ? (string) $entry[$field['column']] : '';
            echo '<label for="cf7dbm_field_' . esc_attr($field['column']) . '">' . esc_html($field['label']) . '</label>';

            if ('acceptance' === $field['type']) {
                echo '<select id="cf7dbm_field_' . esc_attr($field['column']) . '" name="entry[' . esc_attr($field['name']) . ']">';
                echo '<option value="Accepted"' . selected($value, 'Accepted', false) . '>' . esc_html__('Accepted', 'cf7-database-manager') . '</option>';
                echo '<option value="Not Accepted"' . selected($value, 'Not Accepted', false) . '>' . esc_html__('Not Accepted', 'cf7-database-manager') . '</option>';
                echo '</select>';
            } elseif ('file' === $field['type']) {
                echo '<div class="cf7dbm-media-field">';
                echo '<div class="cf7dbm-file-preview">';
                if (!empty($value)) {
                    $files = CF7DBM_Utils::split_value_list($value);
                    foreach ($files as $file) {
                        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
                        if (CF7DBM_Utils::is_image_url($file)) $thumb = esc_url($file);
                        elseif (in_array($ext, ['pdf'])) $thumb = 'https://placehold.co/100x100?text=PDF';
                        elseif (in_array($ext, ['mp4','webm','mov'])) $thumb = 'https://placehold.co/100x100?text=VIDEO';
                        elseif (in_array($ext, ['mp3','wav'])) $thumb = 'https://placehold.co/100x100?text=AUDIO';
                        else $thumb = 'https://placehold.co/100x100?text=FILE';
                        echo '<div class="cf7dbm-file-item">';
                        echo '<img src="' . esc_url($thumb) . '" /><br/><a href="' . esc_url($file) . '" target="_blank">' . esc_html(basename($file)) . '</a><br/><br/>';
                        echo '</div>';
                    }
                }
                echo '</div>';
                echo '<input type="hidden" class="cf7dbm-media-input" name="entry[' . esc_attr($field['name']) . ']" value="' . esc_attr($value) . '" />';
                echo '<button type="button" class="button cf7dbm-media-upload">Select from Media Library</button>';
                echo '</div>';
            } elseif ('textarea' === $field['type']) {
                echo '<textarea id="cf7dbm_field_' . esc_attr($field['column']) . '" name="entry[' . esc_attr($field['name']) . ']" rows="5">' . esc_textarea($value) . '</textarea>';
            } else {
                echo '<input type="text" id="cf7dbm_field_' . esc_attr($field['column']) . '" name="entry[' . esc_attr($field['name']) . ']" value="' . esc_attr($value) . '" />';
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
            if (in_array($field['name'], array('full_number'), true)) {
                continue;
            }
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
    protected function render_sort_link($form_id, $column, $label, $current, $order, $search, $status = '')
    {
        $is_current = ($current === $column);

        $next_order = ($is_current && $order === 'ASC') ? 'DESC' : 'ASC';

        $url = $this->get_form_page_url($form_id, array(
            'orderby' => $column,
            'order'   => $next_order,
            's'       => $search,
            'status'  => $status,
        ));

        // WP-style classes
        $classes = 'manage-column sortable';

        if ($is_current) {
            $classes .= ' sorted ' . strtolower($order);
        } else {
            $classes .= ' desc';
        }

        return sprintf(
            '<th class="%1$s">
                <a href="%2$s">
                    <span>%3$s</span>
                    <span class="sorting-indicators">
                        <span class="sorting-indicator asc" aria-hidden="true"></span>
                        <span class="sorting-indicator desc" aria-hidden="true"></span>
                    </span>
                </a>
            </th>',
            esc_attr($classes),
            esc_url($url),
            esc_html($label)
        );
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
        $base_url = admin_url('admin.php?page=cf7db-form-' . absint($form_id));

        // 🔥 Ensure args is array
        if (!is_array($args)) {
            $args = array();
        }

        // 🔥 Remove null values
        $args = array_filter($args, function ($value) {
            return $value !== null && $value !== '';
        });

        // 🔥 Cast everything to string (VERY IMPORTANT)
        $safe_args = array();
        foreach ($args as $key => $value) {
            $safe_args[$key] = (string) $value;
        }

        return (string) add_query_arg($safe_args, $base_url);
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
    
    /**
     * Export selected entries as a CSV file.
     *
     * @param int   $form_id   Form ID.
     * @param int[] $entry_ids Entry IDs to export.
     * @return void
     */
    protected function handle_export_selected($form_id, $entry_ids)
    {
        $export = $this->storage->get_entries_for_export($form_id);

        if (empty($export['record'])) {
            wp_die(__('Form data not found.', 'cf7-database-manager'));
        }

        $filename = 'cf7-selected-' . $form_id . '-' . date('Y-m-d-His') . '.csv';

        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename=' . $filename);

        $stream = fopen('php://output', 'w');

        $header = ['ID', 'Submitted At'];

        foreach ($export['schema'] as $field) {
            $header[] = $field['label'];
        }

        fputcsv($stream, $header);

        foreach ($export['items'] as $entry) {

            if (!in_array($entry['id'], $entry_ids)) continue;

            $row = [$entry['id'], $entry['submitted_at']];

            foreach ($export['schema'] as $field) {
                $row[] = $entry[$field['column']] ?? '';
            }

            fputcsv($stream, $row);
        }

        fclose($stream);
    }
}
