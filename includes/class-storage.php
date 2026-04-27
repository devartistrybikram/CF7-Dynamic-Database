<?php
/**
 * Storage and query service.
 *
 * @package CF7DatabaseManager
 */

if (! defined('ABSPATH')) {
    exit;
}

class CF7DBM_Storage
{
    /**
     * Fixed columns available in every submissions table.
     *
     * @var string[]
     */
    protected $fixed_columns = array('id', 'submitted_at');

    /**
     * Settings service.
     *
     * @var CF7DBM_Settings
     */
    protected $settings;

    /**
     * Constructor.
     *
     * @param CF7DBM_Settings $settings Settings service.
     */
    public function __construct($settings)
    {
        $this->settings = $settings;
    }

    /**
     * Register WordPress hooks.
     *
     * @return void
     */
    public function register_hooks()
    {
        add_action('wpcf7_before_send_mail', array($this, 'capture_submission'), 10, 3);
        add_action('before_delete_post', array($this, 'handle_deleted_form_post'));
    }

    /**
     * Install registry table.
     *
     * @return void
     */
    public function install()
    {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset_collate = $wpdb->get_charset_collate();
        $table_name      = $this->get_registry_table_name();
        $sql             = "CREATE TABLE {$table_name} (
            form_id BIGINT(20) UNSIGNED NOT NULL,
            form_title VARCHAR(255) NOT NULL,
            table_name VARCHAR(64) NOT NULL,
            fields LONGTEXT NOT NULL,
            total_submissions BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
            last_submission_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (form_id),
            KEY table_name (table_name),
            KEY last_submission_at (last_submission_at)
        ) {$charset_collate};";

        dbDelta($sql);
    }

    /**
     * Registry table name.
     *
     * @return string
     */
    public function get_registry_table_name()
    {
        global $wpdb;

        return $wpdb->prefix . 'cf7dbm_forms';
    }

    /**
     * Submissions table name for a form.
     *
     * @param int $form_id Form ID.
     * @return string
     */
    public function get_form_table_name($form_id)
    {
        global $wpdb;

        return $wpdb->prefix . 'cf7dbm_form_' . absint($form_id);
    }

    /**
     * Whether Contact Form 7 is active.
     *
     * @return bool
     */
    public function is_cf7_active()
    {
        return class_exists('WPCF7_ContactForm');
    }

    /**
     * Capture a CF7 submission.
     *
     * @param object      $contact_form CF7 form.
     * @param bool        $abort Abort flag.
     * @param object|null $submission Submission object.
     * @return void
     */
    public function capture_submission($contact_form, &$abort = false, $submission = null)
    {
        if (! $this->is_cf7_active() || ! is_object($contact_form)) {
            return;
        }

        if (! $submission && class_exists('WPCF7_Submission')) {
            $submission = WPCF7_Submission::get_instance();
        }

        if (! $submission || ! method_exists($submission, 'get_posted_data')) {
            return;
        }

        $posted_data    = (array) $submission->get_posted_data();
        $uploaded_files = method_exists($submission, 'uploaded_files') ? (array) $submission->uploaded_files() : array();
        $schema         = $this->sync_form_schema($contact_form, $posted_data);

        if (empty($schema['fields'])) {
            return;
        }

        $row = array(
            'submitted_at' => current_time('mysql'),
            'status'       => 'active', // REQUIRED
        );
        $formats        = array('%s');

        foreach ($schema['fields'] as $field) {
            $field_name = $field['name'];
            $column     = $field['column'];
            $raw_value  = isset($posted_data[$field_name]) ? $posted_data[$field_name] : null;

            if ('file' === $field['type'] && isset($uploaded_files[$field_name])) {
                $raw_value = $this->persist_uploaded_files($uploaded_files[$field_name], $schema['form_id'], $field_name);
            }

            $row[$column] = CF7DBM_Utils::normalize_submission_value($raw_value, $field);
            $formats[]    = '%s';
        }

        global $wpdb;

        $wpdb->insert($schema['table_name'], $row, $formats);

        if ($wpdb->insert_id) {
            $this->refresh_form_totals($schema['form_id']);
        }
    }

    /**
     * Synchronize schema for a form.
     *
     * @param object|int         $form Form object or form ID.
     * @param array<string,mixed> $posted_data Posted values received from the submission.
     * @return array<string,mixed>
     */
    public function sync_form_schema($form, $posted_data = array())
    {
        $contact_form = is_object($form) ? $form : $this->get_contact_form($form);

        if (! $contact_form || ! method_exists($contact_form, 'id')) {
            return array(
                'form_id'    => absint($form),
                'table_name' => $this->get_form_table_name($form),
                'fields'     => array(),
            );
        }

        $form_id    = absint($contact_form->id());
        $table_name = $this->get_form_table_name($form_id);
        $record     = $this->get_form_record($form_id);
        $fields     = $this->extract_form_fields($contact_form);
        $fields     = $this->merge_posted_fields($fields, $record ? CF7DBM_Utils::decode_schema($record->fields) : array(), $posted_data);

        $this->ensure_submissions_table($table_name);
        $this->sync_table_columns($table_name, $record ? CF7DBM_Utils::decode_schema($record->fields) : array(), $fields);
        $this->maybe_toggle_indexes($table_name);
        $this->upsert_form_record($form_id, $this->get_form_title($contact_form), $table_name, $fields);

        return array(
            'form_id'    => $form_id,
            'table_name' => $table_name,
            'fields'     => $fields,
        );
    }

    /**
     * Get a form registry row.
     *
     * @param int $form_id Form ID.
     * @return object|null
     */
    public function get_form_record($form_id)
    {
        global $wpdb;

        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->get_registry_table_name()} WHERE form_id = %d", absint($form_id)));
    }

    /**
     * Get all registered forms.
     *
     * @return array<int,object>
     */
    public function get_registered_forms()
    {
        global $wpdb;

        return (array) $wpdb->get_results("SELECT * FROM {$this->get_registry_table_name()} ORDER BY form_title ASC");
    }

    /**
     * Get forms used by the admin menu.
     *
     * @return array<int,array<string,mixed>>
     */
    public function get_menu_forms()
    {
        $forms = array();

        $this->prune_deleted_form_storage();

        foreach ($this->get_registered_forms() as $record) {
            $forms[(int) $record->form_id] = array(
                'id'    => (int) $record->form_id,
                'title' => $record->form_title,
            );
        }

        if ($this->is_cf7_active()) {
            $contact_forms = WPCF7_ContactForm::find(array('posts_per_page' => -1));

            foreach ((array) $contact_forms as $contact_form) {
                $forms[(int) $contact_form->id()] = array(
                    'id'    => (int) $contact_form->id(),
                    'title' => $this->get_form_title($contact_form),
                );
            }
        }

        uasort(
            $forms,
            static function ($left, $right) {
                return strcasecmp($left['title'], $right['title']);
            }
        );

        return array_values($forms);
    }

    /**
     * Get dashboard summary values.
     *
     * @return array<string,mixed>
     */
    public function get_dashboard_summary()
    {
        global $wpdb;

        $this->prune_deleted_form_storage();

        if ($this->is_cf7_active()) {
            $contact_forms = WPCF7_ContactForm::find(array('posts_per_page' => -1));

            foreach ((array) $contact_forms as $contact_form) {
                $this->sync_form_schema($contact_form);
            }
        }

        $forms             = $this->get_registered_forms();
        $total_entries     = 0;
        $today_entries     = 0;
        $per_form          = array();
        $today_date        = current_time('Y-m-d');
        $month_start = date('Y-m-01 00:00:00', current_time('timestamp'));
        $month_end   = date('Y-m-t 23:59:59', current_time('timestamp'));
        $month_entries = 0;

        foreach ($forms as $form) {
            $total_entries += (int) $form->total_submissions;
            $today_entries += (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$form->table_name} WHERE DATE(submitted_at) = %s", $today_date));
            $latest_entry   = $wpdb->get_row("SELECT * FROM {$form->table_name} ORDER BY submitted_at DESC, id DESC LIMIT 1", ARRAY_A);
            $month_entries += (int) $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM {$form->table_name} WHERE submitted_at BETWEEN %s AND %s",
                    $month_start,
                    $month_end
                )
            );
            $per_form[] = array(
                'form_id'           => (int) $form->form_id,
                'form_title'        => $form->form_title,
                'total_submissions' => (int) $form->total_submissions,
                'latest_entry'      => $latest_entry,
                'fields'            => CF7DBM_Utils::decode_schema($form->fields),
            );
        }

        return array(
            'total_forms'       => count($forms),
            'total_submissions' => $total_entries,
            'today_submissions' => $today_entries,
            'this_month'        => $month_entries,
            'per_form'          => $per_form,
        );
    }

    /**
     * Get paginated entries for a form.
     *
     * @param int                 $form_id Form ID.
     * @param array<string,mixed> $args Query args.
     * @return array<string,mixed>
     */
    public function get_form_entries($form_id, $args = array())
    {
        global $wpdb;

        $record = $this->get_form_record($form_id);
        if (! $record) {
            return array(
                'items'       => array(),
                'total_items' => 0,
                'total_pages' => 0,
                'schema'      => array()
            );
        }

        $schema          = CF7DBM_Utils::decode_schema($record->fields);
        $search          = isset($args['search']) ? sanitize_text_field((string) $args['search']) : '';
        $page            = max(1, absint(isset($args['page']) ? $args['page'] : 1));
        $per_page        = max(1, absint(isset($args['per_page']) ? $args['per_page'] : $this->settings->get('entries_per_page')));
        $allowed_columns = array('id', 'submitted_at');

        // ✅ STATUS FILTER (FIXED)
        $status = isset($args['status']) ? sanitize_key($args['status']) : 'all';

        if (!in_array($status, ['all', 'active', 'trash'], true)) {
            $status = 'all';
        }

        $where = '1=1';

        if ($status === 'active') {
            $where .= " AND (status = 'active' OR status IS NULL)";
        } elseif ($status === 'trash') {
            $where .= " AND status = 'trash'";
        }
        // if 'all' → no filter

        $search_params = array();

        // Allowed columns
        foreach ($schema as $field) {
            $allowed_columns[] = $field['column'];
        }

        // Sorting
        $orderby = isset($args['orderby']) && in_array($args['orderby'], $allowed_columns, true)
            ? $args['orderby']
            : 'submitted_at';

        $order = (isset($args['order']) && 'ASC' === strtoupper((string) $args['order'])) ? 'ASC' : 'DESC';

        // 🔍 SEARCH
        if ('' !== $search) {
            $like_parts = array();

            foreach ($allowed_columns as $column) {
                $like_parts[]    = "`{$column}` LIKE %s";
                $search_params[] = '%' . $wpdb->esc_like($search) . '%';
            }

            $where .= ' AND (' . implode(' OR ', $like_parts) . ')';
        }

        // COUNT QUERY
        $count_sql = "SELECT COUNT(*) FROM {$record->table_name} WHERE {$where}";
        $count_value = $search_params
            ? $wpdb->get_var($wpdb->prepare($count_sql, $search_params))
            : $wpdb->get_var($count_sql);

        // DATA QUERY
        $data_sql = "SELECT * FROM {$record->table_name} 
                    WHERE {$where} 
                    ORDER BY `{$orderby}` {$order}, id {$order} 
                    LIMIT %d OFFSET %d";

        $data_params = array_merge($search_params, array($per_page, ($page - 1) * $per_page));

        return array(
            'items'       => (array) $wpdb->get_results($wpdb->prepare($data_sql, $data_params), ARRAY_A),
            'total_items' => (int) $count_value,
            'total_pages' => (int) ceil(((int) $count_value) / $per_page),
            'schema'      => $schema,
            'record'      => $record,
        );
    }

    /**
     * Get all filtered entries for CSV export.
     *
     * @param int    $form_id Form ID.
     * @param string $search Search term.
     * @param string $orderby Order by column.
     * @param string $order Sort direction.
     * @return array{items: array<int,array<string,mixed>>, schema: array<int,array<string,mixed>>, record: object|null}
     */
    public function get_entries_for_export($form_id, $search = '', $orderby = 'submitted_at', $order = 'DESC')
    {
        global $wpdb;

        $record = $this->get_form_record($form_id);
        if (! $record) {
            return array('items' => array(), 'schema' => array(), 'record' => null);
        }

        $schema          = CF7DBM_Utils::decode_schema($record->fields);
        $allowed_columns = array('id', 'submitted_at');
        $search          = sanitize_text_field((string) $search);
        $where           = '1=1';
        $params          = array();

        foreach ($schema as $field) {
            $allowed_columns[] = $field['column'];
        }

        if (! in_array($orderby, $allowed_columns, true)) {
            $orderby = 'submitted_at';
        }

        $order = 'ASC' === strtoupper((string) $order) ? 'ASC' : 'DESC';

        if ('' !== $search) {
            $like_parts = array();

            foreach ($allowed_columns as $column) {
                $like_parts[] = "`{$column}` LIKE %s";
                $params[]     = '%' . $wpdb->esc_like($search) . '%';
            }

            $where .= ' AND (' . implode(' OR ', $like_parts) . ')';
        }

        $sql   = "SELECT * FROM {$record->table_name} WHERE {$where} ORDER BY `{$orderby}` {$order}, id {$order}";
        $items = $params ? $wpdb->get_results($wpdb->prepare($sql, $params), ARRAY_A) : $wpdb->get_results($sql, ARRAY_A);

        return array(
            'items'  => (array) $items,
            'schema' => $schema,
            'record' => $record,
        );
    }

    /**
     * Get a single entry.
     *
     * @param int $form_id Form ID.
     * @param int $entry_id Entry ID.
     * @return array<string,mixed>|null
     */
    public function get_entry($form_id, $entry_id)
    {
        global $wpdb;

        $record = $this->get_form_record($form_id);
        if (! $record) {
            return null;
        }

        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$record->table_name} WHERE id = %d", absint($entry_id)), ARRAY_A);
    }

    /**
     * Update a single entry.
     *
     * @param int                 $form_id Form ID.
     * @param int                 $entry_id Entry ID.
     * @param array<string,mixed> $values Raw values.
     * @return bool
     */
    public function update_entry($form_id, $entry_id, $values)
    {
        global $wpdb;
        $record = $this->get_form_record($form_id);
        if (!$record) {
            return false;
        }
        $schema = CF7DBM_Utils::decode_schema($record->fields);
        $data   = [];
        foreach ($schema as $field) {
            if (!array_key_exists($field['name'], $values)) {
                continue;
            }
            $raw = $values[$field['name']];
            if (is_array($raw)) {
                $raw = implode(', ', array_map('strval', $raw));
            }
            if ($raw === null) {
                $raw = '';
            }
            $data[$field['column']] = CF7DBM_Utils::normalize_submission_value($raw, $field);
        }
        if (empty($data)) {
            return false;
        }
        $set_parts = [];
        $params    = [];
        foreach ($data as $column => $value) {
            $set_parts[] = "`{$column}` = %s";
            $params[]    = $value;
        }
        $params[] = absint($entry_id);
        $sql = "UPDATE {$record->table_name} 
                SET " . implode(', ', $set_parts) . " 
                WHERE id = %d";

        $result = $wpdb->query($wpdb->prepare($sql, $params));
        return ($result !== false);
    }

    /**
     * Bulk update a field across selected entries.
     *
     * @param int   $form_id Form ID.
     * @param int[] $entry_ids Entry IDs.
     * @param string $field_name Field name.
     * @param mixed  $value New value.
     * @return bool
     */
    public function bulk_update_entries($form_id, $entry_ids, $field_name, $value)
    {
        global $wpdb;

        $record = $this->get_form_record($form_id);
        if (! $record) {
            return false;
        }

        $entry_ids = array_values(array_unique(array_filter(array_map('absint', (array) $entry_ids))));
        if (empty($entry_ids)) {
            return false;
        }

        $schema = CF7DBM_Utils::decode_schema($record->fields);
        $target = null;

        foreach ($schema as $field) {
            if ($field['name'] === $field_name) {
                $target = $field;
                break;
            }
        }

        if (! $target) {
            return false;
        }

        $value   = CF7DBM_Utils::normalize_submission_value($value, $target);
        $holders = implode(', ', array_fill(0, count($entry_ids), '%d'));
        $sql     = "UPDATE {$record->table_name} SET `{$target['column']}` = %s WHERE id IN ({$holders})";
        $params  = array_merge(array($value), $entry_ids);

        return false !== $wpdb->query($wpdb->prepare($sql, $params));
    }

    /**
     * Delete entries.
     *
     * @param int   $form_id Form ID.
     * @param int[] $entry_ids Entry IDs.
     * @return int
     */
    public function delete_entries($form_id, $entry_ids)
    {
        global $wpdb;

        $record = $this->get_form_record($form_id);
        if (! $record) {
            return 0;
        }

        $entry_ids = array_values(array_unique(array_filter(array_map('absint', (array) $entry_ids))));
        if (empty($entry_ids)) {
            return 0;
        }

        $holders = implode(', ', array_fill(0, count($entry_ids), '%d'));

        $updated = (int) $wpdb->query($wpdb->prepare("UPDATE {$record->table_name} SET status = 'trash' WHERE id IN ({$holders})",$entry_ids));

        $this->refresh_form_totals($form_id);

        return $updated;
    }

    /**
     * Restore entries from trash.
     *
     * @param int   $form_id Form ID.
     * @param int[] $entry_ids Entry IDs.
     * @return int Number of rows updated.
     */
    public function restore_entries($form_id, $entry_ids)
    {
        global $wpdb;

        $record = $this->get_form_record($form_id);
        if (!$record) return 0;

        $entry_ids = array_map('absint', $entry_ids);
        $holders = implode(', ', array_fill(0, count($entry_ids), '%d'));

        return $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$record->table_name} SET status='active' WHERE id IN ({$holders})",
                $entry_ids
            )
        );
    }

    /**
     * Permanently delete entries.
     *
     * @param int   $form_id Form ID.
     * @param int[] $entry_ids Entry IDs.
     * @return int Number of rows deleted.
     */
    public function permanently_delete_entries($form_id, $entry_ids)
    {
        global $wpdb;

        $record = $this->get_form_record($form_id);
        if (!$record) return 0;

        $entry_ids = array_map('absint', $entry_ids);
        $holders = implode(', ', array_fill(0, count($entry_ids), '%d'));

        return $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$record->table_name} WHERE id IN ({$holders})",
                $entry_ids
            )
        );
    }

    /**
     * Get entry counts for a specific form.
     *
     * @param int $form_id Form ID.
     * @return array Associative array with counts: all, active, and trash.
     */
    public function get_entry_counts($form_id)
    {
        global $wpdb;

        $record = $this->get_form_record($form_id);
        if (!$record) return [];

        return array(
            'all'    => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$record->table_name}"),
            'active' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$record->table_name} WHERE status='active'"),
            'trash'  => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$record->table_name} WHERE status='trash'")
        );
    }

    /**
     * Get available months for a specific form's submissions.
     *
     * @param int $form_id Form ID.
     * @return array List of months (year-month and label).
     */
    public function get_available_months($form_id)
    {
        global $wpdb;

        $record = $this->get_form_record($form_id);
        if (! $record) {
            return array();
        }

        return (array) $wpdb->get_results(
            "SELECT DISTINCT DATE_FORMAT(submitted_at, '%Y%m') AS ym,
                    DATE_FORMAT(submitted_at, '%M %Y') AS label
            FROM {$record->table_name}
            ORDER BY ym DESC"
        );
    }

    /**
     * Remove a form table and registry record when the CF7 form is deleted.
     *
     * @param int $post_id Post ID being deleted.
     * @return void
     */
    public function handle_deleted_form_post($post_id)
    {
        if ('wpcf7_contact_form' !== get_post_type($post_id)) {
            return;
        }

        $this->delete_form_storage($post_id);
    }

    /**
     * Refresh stored form totals.
     *
     * @param int $form_id Form ID.
     * @return void
     */
    public function refresh_form_totals($form_id)
    {
        global $wpdb;

        $record = $this->get_form_record($form_id);
        if (! $record) {
            return;
        }

        $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$record->table_name}");
        $last  = $wpdb->get_var("SELECT submitted_at FROM {$record->table_name} ORDER BY submitted_at DESC, id DESC LIMIT 1");

        $wpdb->update(
            $this->get_registry_table_name(),
            array(
                'total_submissions'  => $count,
                'last_submission_at' => $last,
                'updated_at'         => current_time('mysql'),
            ),
            array('form_id' => absint($form_id)),
            array('%d', '%s', '%s'),
            array('%d')
        );
    }

    /**
     * Remove orphaned storage when forms no longer exist in Contact Form 7.
     *
     * @return void
     */
    public function prune_deleted_form_storage()
    {
        if (! $this->is_cf7_active()) {
            return;
        }

        $active_form_ids = array();
        $contact_forms   = WPCF7_ContactForm::find(array('posts_per_page' => -1));

        foreach ((array) $contact_forms as $contact_form) {
            $active_form_ids[] = (int) $contact_form->id();
        }

        foreach ($this->get_registered_forms() as $record) {
            if (! in_array((int) $record->form_id, $active_form_ids, true)) {
                $this->delete_form_storage((int) $record->form_id);
            }
        }
    }

    /**
     * Drop the stored table and registry row for a form.
     *
     * @param int $form_id Form ID.
     * @return void
     */
    public function delete_form_storage($form_id)
    {
        global $wpdb;

        $record = $this->get_form_record($form_id);

        if (! $record) {
            return;
        }

        $table_name = preg_replace('/[^A-Za-z0-9_]/', '', (string) $record->table_name);

        if ($table_name) {
            $wpdb->query("DROP TABLE IF EXISTS {$table_name}");
        }

        $wpdb->delete(
            $this->get_registry_table_name(),
            array('form_id' => absint($form_id)),
            array('%d')
        );
    }

    /**
     * Copy temporary CF7 uploads into a persistent plugin uploads directory.
     *
     * @param string|string[] $files Uploaded file path(s).
     * @param int             $form_id Form ID.
     * @param string          $field_name Field name.
     * @return string[]
     */
    protected function persist_uploaded_files($files, $form_id, $field_name)
    {
        $files        = is_array($files) ? $files : array($files);
        $uploads      = wp_get_upload_dir();
        $field_slug   = CF7DBM_Utils::sanitize_identifier($field_name);
        $target_dir   = trailingslashit($uploads['basedir']) . 'cf7-database-manager/' . absint($form_id) . '/' . $field_slug . '/';
        $target_url   = trailingslashit($uploads['baseurl']) . 'cf7-database-manager/' . absint($form_id) . '/' . $field_slug . '/';
        $stored_files = array();

        if (empty($uploads['error'])) {
            wp_mkdir_p($target_dir);
        }

        foreach ($files as $file_path) {
            if (! is_string($file_path) || '' === $file_path || ! file_exists($file_path)) {
                continue;
            }

            $filename = wp_unique_filename($target_dir, sanitize_file_name(wp_basename($file_path)));
            $target   = $target_dir . $filename;

            if (is_readable($file_path) && copy($file_path, $target)) {
                $stored_files[] = esc_url_raw($target_url . $filename);
            }
        }

        return $stored_files;
    }

    /**
     * Re-apply the index setting to all registered tables.
     *
     * @return void
     */
    public function sync_all_indexes()
    {
        foreach ($this->get_registered_forms() as $record) {
            $this->maybe_toggle_indexes($record->table_name);
        }
    }

    /**
     * Ensure the submissions table exists.
     *
     * @param string $table_name Table name.
     * @return void
     */
    protected function ensure_submissions_table($table_name)
    {
        global $wpdb;

        $charset_collate = $wpdb->get_charset_collate();
        $wpdb->query("CREATE TABLE IF NOT EXISTS {$table_name} (id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,submitted_at DATETIME NOT NULL,status VARCHAR(20) DEFAULT 'active',PRIMARY KEY (id)) {$charset_collate}");
    }

    /**
     * Synchronize dynamic columns against the current form definition.
     *
     * @param string                     $table_name Table name.
     * @param array<int,array<string,mixed>> $old_fields Old field schema.
     * @param array<int,array<string,mixed>> $new_fields New field schema.
     * @return void
     */
    protected function sync_table_columns($table_name, $old_fields, $new_fields)
    {
        global $wpdb;

        $existing_columns = $this->get_table_columns($table_name);
        if (!in_array('status', $existing_columns, true)) {
            $wpdb->query("ALTER TABLE {$table_name} ADD COLUMN status VARCHAR(20) DEFAULT 'active'");
        }
        $old_map          = array();
        $new_map          = array();

        foreach ($old_fields as $field) {
            $old_map[$field['column']] = $field;
        }

        foreach ($new_fields as $field) {
            $new_map[$field['column']] = $field;

            if (! in_array($field['column'], $existing_columns, true)) {
                $wpdb->query("ALTER TABLE {$table_name} ADD COLUMN `{$field['column']}` LONGTEXT NULL");
            }
        }

        foreach ($old_map as $column => $field) {
            if (! isset($new_map[$column]) && ! in_array($column, $this->fixed_columns, true) && in_array($column, $existing_columns, true)) {
                $wpdb->query("ALTER TABLE {$table_name} DROP COLUMN `{$column}`");
            }
        }
        // 🔥 Fix old data (NULL → active)
        $wpdb->query("UPDATE {$table_name} SET status='active' WHERE status IS NULL");
        // 🔥 Ensure status column exists
        $existing_columns = $this->get_table_columns($table_name);

        if (!in_array('status', $existing_columns, true)) {
            global $wpdb;
            $wpdb->query("ALTER TABLE {$table_name} ADD COLUMN status VARCHAR(20) DEFAULT 'active'");
        }

        // 🔥 Fix old data (NULL → active)
        global $wpdb;
        $wpdb->query("UPDATE {$table_name} SET status='active' WHERE status IS NULL");
    }

    /**
     * Toggle submitted_at indexing.
     *
     * @param string $table_name Table name.
     * @return void
     */
    protected function maybe_toggle_indexes($table_name)
    {
        global $wpdb;

        $enabled   = (int) $this->settings->get('enable_db_indexing');
        $index_row = $wpdb->get_row($wpdb->prepare("SHOW INDEX FROM {$table_name} WHERE Key_name = %s", 'submitted_at_idx'));

        if ($enabled && ! $index_row) {
            $wpdb->query("ALTER TABLE {$table_name} ADD INDEX submitted_at_idx (submitted_at)");
        }

        if (! $enabled && $index_row) {
            $wpdb->query("ALTER TABLE {$table_name} DROP INDEX submitted_at_idx");
        }
    }

    /**
     * Upsert a registry row for a form.
     *
     * @param int                        $form_id Form ID.
     * @param string                     $form_title Form title.
     * @param string                     $table_name Table name.
     * @param array<int,array<string,mixed>> $fields Current field schema.
     * @return void
     */
    protected function upsert_form_record($form_id, $form_title, $table_name, $fields)
    {
        global $wpdb;

        $existing = $this->get_form_record($form_id);
        $now      = current_time('mysql');

        $wpdb->replace(
            $this->get_registry_table_name(),
            array(
                'form_id'            => $form_id,
                'form_title'         => sanitize_text_field($form_title),
                'table_name'         => $table_name,
                'fields'             => wp_json_encode(array_values($fields)),
                'total_submissions'  => $existing ? (int) $existing->total_submissions : 0,
                'last_submission_at' => $existing ? $existing->last_submission_at : null,
                'created_at'         => $existing ? $existing->created_at : $now,
                'updated_at'         => $now,
            ),
            array('%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s')
        );
    }

    /**
     * Extract field definitions from a CF7 form.
     *
     * @param object $contact_form Form object.
     * @return array<int,array<string,mixed>>
     */
    protected function extract_form_fields($contact_form)
    {
        $fields       = array();
        $used_columns = array();
        $form_tags    = method_exists($contact_form, 'scan_form_tags') ? (array) $contact_form->scan_form_tags() : array();

        foreach ($form_tags as $tag) {
            $name = isset($tag->name) ? (string) $tag->name : '';
            $type = isset($tag->basetype) ? (string) $tag->basetype : '';

            if ('' === $name || '' === $type || in_array($type, array('submit', 'quiz', 'captchar'), true)) {
                continue;
            }

            $base_column = CF7DBM_Utils::sanitize_identifier($name);
            $column      = $base_column;
            $suffix      = 2;

            while (in_array($column, $used_columns, true) || in_array($column, $this->fixed_columns, true)) {
                $column = substr($base_column, 0, 42) . '_' . $suffix;
                ++$suffix;
            }

            $used_columns[] = $column;
            $fields[]       = array(
                'name'   => $name,
                'column' => $column,
                'label'  => CF7DBM_Utils::humanize_label($name),
                'type'   => $type,
            );
        }

        return $fields;
    }

    /**
     * Merge dynamically posted fields that are not native CF7 tags.
     *
     * @param array<int,array<string,mixed>> $fields Existing tag-derived schema.
     * @param array<int,array<string,mixed>> $stored_fields Previously stored schema.
     * @param array<string,mixed>            $posted_data Current posted values.
     * @return array<int,array<string,mixed>>
     */
    protected function merge_posted_fields($fields, $stored_fields, $posted_data)
    {
        $field_names  = array();
        $field_map    = array();
        $used_columns = array();

        foreach ($fields as $field) {
            $field_names[$field['name']] = true;
            $field_map[$field['name']]   = $field;
            $used_columns[]              = $field['column'];
        }

        foreach ($stored_fields as $stored_field) {
            if (
                ! empty($stored_field['source']) &&
                'posted' === $stored_field['source'] &&
                ! isset($field_names[$stored_field['name']])
            ) {
                $fields[]                         = $stored_field;
                $field_names[$stored_field['name']] = true;
                $field_map[$stored_field['name']] = $stored_field;
                $used_columns[]                  = $stored_field['column'];
            }
        }

        foreach ($posted_data as $field_name => $value) {
            $field_name = is_string($field_name) ? $field_name : '';

            if ('' === $field_name || isset($field_names[$field_name]) || $this->is_ignored_posted_field($field_name)) {
                continue;
            }

            $column = CF7DBM_Utils::sanitize_identifier($field_name);
            $suffix = 2;

            while (in_array($column, $used_columns, true) || in_array($column, $this->fixed_columns, true)) {
                $column = substr(CF7DBM_Utils::sanitize_identifier($field_name), 0, 42) . '_' . $suffix;
                ++$suffix;
            }

            $field = array(
                'name'   => $field_name,
                'column' => $column,
                'label'  => CF7DBM_Utils::humanize_label($field_name),
                'type'   => $this->guess_posted_field_type($value),
                'source' => 'posted',
            );

            $fields[]               = $field;
            $field_names[$field_name] = true;
            $field_map[$field_name] = $field;
            $used_columns[]         = $column;
        }

        return $fields;
    }

    /**
     * Ignore internal CF7 transport keys that should never be stored as fields.
     *
     * @param string $field_name Posted field name.
     * @return bool
     */
    protected function is_ignored_posted_field($field_name)
    {
        // Default system fields (DO NOT REMOVE)
        $ignored_fields = array(
            '_wpcf7',
            '_wpcf7_version',
            '_wpcf7_locale',
            '_wpcf7_unit_tag',
            '_wpcf7_container_post',
            '_wpcf7cf_hidden_group_fields',
            '_wpcf7cf_hidden_groups',
            '_wpcf7cf_visible_groups',
            '_wpcf7cf_repeaters',
            '_wpnonce',
            '_wp_http_referer',
            'g-recaptcha-response',
        );

        // 🔥 Add user-defined ignored fields
        $custom = (string) $this->settings->get('ignore_fields');

        if (!empty($custom)) {
            $custom_fields = array_filter(array_map('trim', explode(',', $custom)));
            $custom_fields = array_map('sanitize_key', $custom_fields);

            $ignored_fields = array_merge($ignored_fields, $custom_fields);
        }

        return in_array(sanitize_key($field_name), $ignored_fields, true);
    }

    /**
     * Guess the field type for dynamically posted values.
     *
     * @param mixed $value Posted value.
     * @return string
     */
    protected function guess_posted_field_type($value)
    {
        if (is_array($value)) {
            return 'checkbox';
        }

        return 'hidden';
    }

    /**
     * Get all columns for a table.
     *
     * @param string $table_name Table name.
     * @return string[]
     */
    protected function get_table_columns($table_name)
    {
        global $wpdb;

        return array_map('strval', (array) $wpdb->get_col("SHOW COLUMNS FROM {$table_name}"));
    }

    /**
     * Get a CF7 form instance.
     *
     * @param int $form_id Form ID.
     * @return object|null
     */
    public function get_contact_form($form_id)
    {
        if (! $this->is_cf7_active()) {
            return null;
        }

        return WPCF7_ContactForm::get_instance(absint($form_id));
    }

    /**
     * Get the title for a CF7 form.
     *
     * @param object $contact_form Form object.
     * @return string
     */
    public function get_form_title($contact_form)
    {
        if (method_exists($contact_form, 'title')) {
            return (string) $contact_form->title();
        }

        if (method_exists($contact_form, 'prop')) {
            return (string) $contact_form->prop('title');
        }

        return sprintf('Form #%d', absint($contact_form->id()));
    }

    /**
     * Get visible table columns.
     *
     * @param array<int,array<string,mixed>> $schema Field schema.
     * @return array<int,array<string,mixed>>
     */
    public function get_visible_fields($schema)
    {
        $preferred = array();

        foreach ($schema as $field) {
            if (in_array($field['type'], array('text', 'email', 'tel', 'number', 'textarea', 'select', 'radio', 'checkbox', 'acceptance', 'file'), true)) {
                $preferred[] = $field;
            }
        }

        if (empty($preferred)) {
            $preferred = $schema;
        }

        return array_slice($preferred, 0, 5);
    }
    /**
     * Get recent entries across all registered forms.
     *
     * @param int $limit Number of entries to return.
     * @return array List of recent entries with name and submission time.
     */
    public function get_recent_entries($limit = 10)
    {
        global $wpdb;

        $entries = [];

        foreach ($this->get_registered_forms() as $form) {

            $rows = $wpdb->get_results(
                "SELECT * FROM {$form->table_name} ORDER BY submitted_at DESC LIMIT " . intval($limit),
                ARRAY_A
            );

            if (!$rows) continue;

            $schema = CF7DBM_Utils::decode_schema($form->fields);

            foreach ($rows as $row) {

                // Try to detect "name" field
                $name = 'Unknown';

                foreach ($schema as $field) {
                    if (in_array($field['type'], ['text', 'name'], true) || strpos((string) $field['name'], 'name') !== false) {
                        if (!empty($row[$field['column']])) {
                            $name = $row[$field['column']];
                            break;
                        }
                    }
                }

                $entries[] = [
                    'name' => $name,
                    'time' => $row['submitted_at']
                ];
            }
        }

        // Sort globally (important)
        usort($entries, function ($a, $b) {
            return strtotime($b['time']) - strtotime($a['time']);
        });

        return array_slice($entries, 0, $limit);
    }
}
