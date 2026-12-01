<?php
/**
 * Build/version integrity verification for the installed MetisBot plugin.
 *
 * The runtime version, plugin header version and persisted DB checkpoint must
 * agree. A release manifest additionally pins every distributed file by
 * SHA-256 and rejects missing, changed, or unexpected files.
 *
 * PHP 7.4 compatible.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class MetisBot_AI_Build_Integrity
{
    const MANIFEST_FILE = 'metisbot-ai-manifest.json';
    const DB_VERSION_OPTION = 'metisbot_ai_db_version';
    const MAX_CHANGED_FILES = 20;

    public static function current($runtime_version)
    {
        $plugin_file = defined('METISBOT_AI_CONNECTOR_FILE') ? METISBOT_AI_CONNECTOR_FILE : dirname(__DIR__) . '/metisbot-ai.php';
        $plugin_dir = defined('METISBOT_AI_CONNECTOR_DIR') ? METISBOT_AI_CONNECTOR_DIR : dirname(__DIR__) . '/';
        $stored_db_version = class_exists('MetisBot_AI_Storage') ? MetisBot_AI_Storage::get_config(MetisBot_AI_Storage::PLUGIN_DB_VERSION_KEY, '') : '';
        $db_version = is_scalar($stored_db_version) ? trim((string) $stored_db_version) : '';

        return self::evaluate($plugin_file, $plugin_dir, $runtime_version, $db_version);
    }

    public static function evaluate($plugin_file, $plugin_dir, $runtime_version, $db_version)
    {
        $plugin_file = is_scalar($plugin_file) ? (string) $plugin_file : '';
        $plugin_dir = is_scalar($plugin_dir) ? trim((string) $plugin_dir) : '';
        $plugin_dir = $plugin_dir !== '' ? rtrim(str_replace('\\', '/', $plugin_dir), '/') . '/' : '';
        $runtime_version = is_scalar($runtime_version) ? trim((string) $runtime_version) : '';
        $db_version = is_scalar($db_version) ? trim((string) $db_version) : '';
        $file_version = self::read_plugin_version($plugin_file);
        $manifest_path = $plugin_dir !== '' ? $plugin_dir . self::MANIFEST_FILE : '';
        $manifest_version = '';
        $changed_files = array();
        $files_match = false;
        $manifest_ok = false;

        $manifest = self::read_manifest($manifest_path);
        if (is_array($manifest)) {
            $manifest_version = isset($manifest['version']) && is_scalar($manifest['version']) ? trim((string) $manifest['version']) : '';
            $algorithm = isset($manifest['algorithm']) && is_scalar($manifest['algorithm']) ? strtolower(trim((string) $manifest['algorithm'])) : '';
            $files = isset($manifest['files']) && is_array($manifest['files']) ? $manifest['files'] : null;

            if ($algorithm === 'sha256' && is_array($files)) {
                $manifest_ok = true;
                $files_match = true;
                $expected_paths = array();

                foreach ($files as $relative => $expected_hash) {
                    $relative = self::normalize_relative_path($relative);
                    $expected_hash = is_scalar($expected_hash) ? strtolower(trim((string) $expected_hash)) : '';
                    if ($relative === '' || !preg_match('/^[a-f0-9]{64}$/', $expected_hash)) {
                        $manifest_ok = false;
                        $files_match = false;
                        self::append_changed($changed_files, $relative !== '' ? $relative : 'manifest-entry');
                        continue;
                    }

                    $expected_paths[$relative] = true;
                    $file = $plugin_dir . $relative;
                    if (!self::is_safe_file_inside($file, $plugin_dir)) {
                        $files_match = false;
                        self::append_changed($changed_files, $relative);
                        continue;
                    }

                    $actual_hash = hash_file('sha256', $file);
                    if (!is_string($actual_hash) || !hash_equals($expected_hash, strtolower($actual_hash))) {
                        $files_match = false;
                        self::append_changed($changed_files, $relative);
                    }
                }

                foreach (self::list_distribution_files($plugin_dir) as $relative) {
                    if (!isset($expected_paths[$relative])) {
                        $files_match = false;
                        self::append_changed($changed_files, $relative);
                    }
                }
            }
        }

        if ($manifest_version === '' || $manifest_version !== $runtime_version) {
            $files_match = false;
            self::append_changed($changed_files, 'manifest-version');
        }

        if (!$manifest_ok) {
            $files_match = false;
            self::append_changed($changed_files, self::MANIFEST_FILE);
        }

        $versions_match = $runtime_version !== ''
            && $runtime_version === $file_version
            && $runtime_version === $db_version;

        return array(
            'runtimeVersion' => $runtime_version !== '' ? $runtime_version : '—',
            'fileVersion' => $file_version !== '' ? $file_version : '—',
            'databaseVersion' => $db_version !== '' ? $db_version : '—',
            'manifestVersion' => $manifest_version !== '' ? $manifest_version : '—',
            'versionsMatch' => $versions_match,
            'filesMatch' => $files_match,
            'allMatch' => $versions_match && $files_match,
            'changedFiles' => array_values(array_unique($changed_files)),
        );
    }

    public static function read_plugin_version($plugin_file)
    {
        if (!is_scalar($plugin_file)) {
            return '';
        }
        $plugin_file = (string) $plugin_file;
        if (!is_file($plugin_file) || !is_readable($plugin_file)) {
            return '';
        }

        if (function_exists('get_file_data')) {
            $data = get_file_data($plugin_file, array('Version' => 'Version'), 'plugin');
            if (is_array($data) && isset($data['Version']) && is_scalar($data['Version'])) {
                return trim((string) $data['Version']);
            }
        }

        $header = is_readable($plugin_file) ? file_get_contents($plugin_file, false, null, 0, 8192) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local plugin header read; get_file_data() is unavailable this early.
        if (!is_string($header)) {
            return '';
        }
        $header = str_replace("\r", "\n", $header);
        if (preg_match('/^[ \t\/*#@]*Version:\s*(.+)$/mi', $header, $matches)) {
            return trim((string) $matches[1]);
        }
        return '';
    }

    private static function read_manifest($manifest_path)
    {
        if (!is_scalar($manifest_path) || trim((string) $manifest_path) === '') {
            return null;
        }
        $manifest_path = (string) $manifest_path;
        if (!is_file($manifest_path) || !is_readable($manifest_path)) {
            return null;
        }
        $json = file_get_contents($manifest_path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        if (!is_string($json) || $json === '') {
            return null;
        }
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : null;
    }

    private static function normalize_relative_path($relative)
    {
        if (!is_scalar($relative)) {
            return '';
        }
        $relative = str_replace('\\', '/', trim((string) $relative));
        $relative = ltrim($relative, '/');
        if ($relative === '' || strpos($relative, "\0") !== false || preg_match('~(^|/)\.\.(/|$)~', $relative)) {
            return '';
        }
        if (preg_match('~^[A-Za-z]:/~', $relative)) {
            return '';
        }
        return $relative;
    }

    private static function is_safe_file_inside($file, $plugin_dir)
    {
        if (!is_scalar($file) || !is_scalar($plugin_dir) || is_link($file) || !is_file($file) || !is_readable($file)) {
            return false;
        }
        $real_dir = realpath($plugin_dir);
        $real_file = realpath($file);
        if ($real_dir === false || $real_file === false) {
            return false;
        }
        $real_dir = rtrim(str_replace('\\', '/', $real_dir), '/') . '/';
        $real_file = str_replace('\\', '/', $real_file);
        return strpos($real_file, $real_dir) === 0;
    }

    private static function list_distribution_files($plugin_dir)
    {
        $result = array();
        if (!is_scalar($plugin_dir) || trim((string) $plugin_dir) === '' || !is_dir($plugin_dir)) {
            return $result;
        }
        $plugin_dir = (string) $plugin_dir;
        $root_real = realpath($plugin_dir);
        if ($root_real === false) {
            return $result;
        }
        $root_real = rtrim(str_replace('\\', '/', $root_real), '/') . '/';

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($plugin_dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($iterator as $info) {
            if ($info->isLink()) {
                $path = str_replace('\\', '/', $info->getPathname());
                if (strpos($path, $root_real) === 0) {
                    $relative = substr($path, strlen($root_real));
                    if ($relative !== '' && $relative !== self::MANIFEST_FILE) {
                        $result[] = $relative;
                    }
                }
                continue;
            }
            if (!$info->isFile()) {
                continue;
            }
            $real = $info->getRealPath();
            if ($real === false) {
                continue;
            }
            $real = str_replace('\\', '/', $real);
            if (strpos($real, $root_real) !== 0) {
                continue;
            }
            $relative = substr($real, strlen($root_real));
            if ($relative === self::MANIFEST_FILE || strpos($relative, 'tests/') === 0) {
                continue;
            }
            $result[] = $relative;
        }
        sort($result, SORT_STRING);
        return $result;
    }

    private static function append_changed(&$changed_files, $relative)
    {
        $relative = is_scalar($relative) ? trim((string) $relative) : '';
        if ($relative === '') {
            $relative = 'unknown';
        }
        if (count($changed_files) < self::MAX_CHANGED_FILES) {
            $changed_files[] = $relative;
        }
    }
}
