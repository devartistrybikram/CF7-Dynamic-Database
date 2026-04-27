<?php
/**
 * Settings service.
 *
 * @package CF7DatabaseManager
 */

if (! defined('ABSPATH')) {
    exit;
}

class CF7DBM_Settings
{
    /**
     * Settings option key.
     */
    const OPTION_KEY = 'cf7dbm_settings';

    /**
     * Register hooks.
     *
     * @return void
     */
    public function register_hooks()
    {
        $this->ensure_defaults();
    }

    /**
     * Ensure defaults exist.
     *
     * @return void
     */
    public function ensure_defaults()
    {
        if (false === get_option(self::OPTION_KEY, false)) {
            add_option(self::OPTION_KEY, $this->get_defaults());
        }
    }

    /**
     * Default settings.
     *
     * @return array<string,mixed>
     */
    public function get_defaults()
    {
        return array(
            'entries_per_page'   => 20,
            'default_sort_order' => 'DESC',
            'enable_db_indexing' => 1,
            'ignore_fields'      => '',
            'recent_entries_limit' => 10,
            'enable_editing'       => 1,
        );
    }

    /**
     * Get all settings.
     *
     * @return array<string,mixed>
     */
    public function all()
    {
        return wp_parse_args((array) get_option(self::OPTION_KEY, array()), $this->get_defaults());
    }

    /**
     * Get a setting value.
     *
     * @param string $key Setting key.
     * @return mixed
     */
    public function get($key)
    {
        $settings = $this->all();

        return isset($settings[$key]) ? $settings[$key] : null;
    }

    /**
     * Sanitize settings.
     *
     * @param array<string,mixed> $settings Raw input.
     * @return array<string,mixed>
     */
    public function sanitize($settings)
    {
        $defaults = $this->get_defaults();
        $ignore_fields = isset($settings['ignore_fields']) ? (string) $settings['ignore_fields'] : '';
        $ignore_fields = preg_split('/[\s,]+/', $ignore_fields);
        $ignore_fields = array_filter(array_map('sanitize_key', $ignore_fields));
        $ignore_fields = array_unique($ignore_fields);

        return array(
            'entries_per_page'   => max(5, min(200, absint($settings['entries_per_page'] ?? $defaults['entries_per_page']))),
            'default_sort_order' => ('ASC' === strtoupper((string) ($settings['default_sort_order'] ?? $defaults['default_sort_order']))) ? 'ASC' : 'DESC',
            'enable_db_indexing' => empty($settings['enable_db_indexing']) ? 0 : 1,
            'ignore_fields'      => implode(',', $ignore_fields), // store as string
            'recent_entries_limit' => max(1, min(50, absint($settings['recent_entries_limit'] ?? $defaults['recent_entries_limit']))),
            'enable_editing' => empty($settings['enable_editing']) ? 0 : 1,
        );
    }

    /**
     * Update settings.
     *
     * @param array<string,mixed> $settings Raw settings.
     * @return array<string,mixed>
     */
    public function update($settings)
    {
        $sanitized = $this->sanitize($settings);
        update_option(self::OPTION_KEY, $sanitized);

        return $sanitized;
    }
}
