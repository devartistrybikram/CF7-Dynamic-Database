<?php
/**
 * Utility helpers.
 *
 * @package CF7DatabaseManager
 */

if (! defined('ABSPATH')) {
    exit;
}

class CF7DBM_Utils
{
    /**
     * Convert a field name into a safe SQL identifier fragment.
     *
     * @param string $value Raw field name.
     * @return string
     */
    public static function sanitize_identifier($value)
    {
        $value = strtolower((string) $value);
        $value = preg_replace('/[^a-z0-9_]+/', '_', $value);
        $value = trim((string) $value, '_');

        if ('' === $value) {
            $value = 'field';
        }

        if (is_numeric(substr($value, 0, 1))) {
            $value = 'f_' . $value;
        }

        return substr($value, 0, 48);
    }

    /**
     * Human friendly column label.
     *
     * @param string $value Raw key.
     * @return string
     */
    public static function humanize_label($value)
    {
        $value = preg_replace('/[_-]+/', ' ', (string) $value);
        $value = preg_replace('/\s+/', ' ', (string) $value);

        return ucwords(trim((string) $value));
    }

    /**
     * Normalize submitted values into a readable storage format.
     *
     * @param mixed               $value Raw value.
     * @param array<string,mixed> $field Field schema.
     * @return string|null
     */
    public static function normalize_submission_value($value, $field)
    {
        $type = isset($field['type']) ? (string) $field['type'] : 'text';

        if ('acceptance' === $type) {
            return self::normalize_acceptance($value);
        }

        if ('file' === $type) {
            return self::normalize_file_value($value);
        }

        if (is_array($value)) {
            $clean = array();
            foreach ($value as $item) {
                if (is_scalar($item)) {
                    $clean[] = sanitize_text_field((string) $item);
                }
            }

            return implode(', ', array_filter($clean, 'strlen'));
        }

        if (null === $value || '' === $value) {
            return null;
        }

        return sanitize_textarea_field((string) $value);
    }

    /**
     * Normalize file storage.
     *
     * @param mixed $value Raw value.
     * @return string|null
     */
    public static function normalize_file_value($value)
    {
        $items = is_array($value) ? $value : array($value);
        $urls  = array();

        foreach ($items as $item) {
            if (! is_string($item) || '' === $item) {
                continue;
            }

            $url = self::file_path_to_url($item);
            if ($url) {
                $urls[] = esc_url_raw($url);
            }
        }

        return empty($urls) ? null : implode(', ', array_unique($urls));
    }

    /**
     * Normalize acceptance fields.
     *
     * @param mixed $value Raw value.
     * @return string
     */
    public static function normalize_acceptance($value)
    {
        if (is_array($value)) {
            $value = reset($value);
        }

        if (in_array($value, array(true, 1, '1', 'yes', 'on', 'accept', 'accepted'), true)) {
            return 'Accepted';
        }

        return 'Not Accepted';
    }

    /**
     * Convert a local uploads path to a URL when possible.
     *
     * @param string $path File path or URL.
     * @return string|null
     */
    public static function file_path_to_url($path)
    {
        if (filter_var($path, FILTER_VALIDATE_URL)) {
            return $path;
        }

        $uploads = wp_get_upload_dir();

        if (! empty($uploads['basedir']) && 0 === strpos(wp_normalize_path($path), wp_normalize_path($uploads['basedir']))) {
            return str_replace(wp_normalize_path($uploads['basedir']), trailingslashit($uploads['baseurl']), wp_normalize_path($path));
        }

        return null;
    }

    /**
     * Determine whether a stored value looks like an image.
     *
     * @param string $value URL.
     * @return bool
     */
    public static function is_image_url($value)
    {
        $path      = wp_parse_url((string) $value, PHP_URL_PATH);
        $extension = strtolower((string) pathinfo((string) $path, PATHINFO_EXTENSION));

        return in_array($extension, array('jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'svg'), true);
    }

    /**
     * Decode a JSON schema payload.
     *
     * @param string $payload JSON payload.
     * @return array<int,array<string,mixed>>
     */
    public static function decode_schema($payload)
    {
        $decoded = json_decode((string) $payload, true);

        return is_array($decoded) ? array_values($decoded) : array();
    }

    /**
     * List all file URLs contained in a stored field value.
     *
     * @param string|null $value Stored value.
     * @return string[]
     */
    public static function split_value_list($value)
    {
        $parts = array_filter(array_map('trim', explode(',', (string) $value)));

        return array_values(array_unique(array_map('esc_url_raw', $parts)));
    }
}
