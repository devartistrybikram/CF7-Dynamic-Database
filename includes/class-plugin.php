<?php
/**
 * Plugin bootstrap.
 *
 * @package CF7DatabaseManager
 */

if (! defined('ABSPATH')) {
    exit;
}

class CF7DBM_Plugin
{
    /**
     * Singleton instance.
     *
     * @var CF7DBM_Plugin|null
     */
    protected static $instance = null;

    /**
     * Settings service.
     *
     * @var CF7DBM_Settings
     */
    protected $settings;

    /**
     * Storage service.
     *
     * @var CF7DBM_Storage
     */
    protected $storage;

    /**
     * Admin service.
     *
     * @var CF7DBM_Admin
     */
    protected $admin;

    /**
     * Get singleton instance.
     *
     * @return CF7DBM_Plugin
     */
    public static function instance()
    {
        if (null === static::$instance) {
            static::$instance = new static();
        }

        return static::$instance;
    }

    /**
     * Constructor.
     */
    protected function __construct()
    {
        $this->settings = new CF7DBM_Settings();
        $this->storage  = new CF7DBM_Storage($this->settings);
        $this->admin    = new CF7DBM_Admin($this->storage, $this->settings);

        add_action('plugins_loaded', array($this, 'boot'));
    }

    /**
     * Activation callback.
     *
     * @return void
     */
    public static function activate()
    {
        $settings = new CF7DBM_Settings();
        $storage  = new CF7DBM_Storage($settings);

        $settings->ensure_defaults();
        $storage->install();
    }

    /**
     * Boot plugin services.
     *
     * @return void
     */
    public function boot()
    {
        load_plugin_textdomain('cf7-database-manager', false, dirname(plugin_basename(CF7DBM_FILE)) . '/languages');

        $this->settings->register_hooks();
        $this->storage->register_hooks();
        $this->admin->register_hooks();
    }
}
