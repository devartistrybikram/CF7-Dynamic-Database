<?php
/**
 * Uninstall cleanup.
 *
 * @package CF7DatabaseManager
 */

if (! defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

global $wpdb;

$registry_table = $wpdb->prefix . 'cf7dbm_forms';
$records        = $wpdb->get_results("SELECT table_name FROM {$registry_table}");

if ($records) {
    foreach ($records as $record) {
        $table_name = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $record->table_name);
        if ($table_name) {
            $wpdb->query("DROP TABLE IF EXISTS {$table_name}");
        }
    }
}

$wpdb->query("DROP TABLE IF EXISTS {$registry_table}");
delete_option('cf7dbm_settings');
