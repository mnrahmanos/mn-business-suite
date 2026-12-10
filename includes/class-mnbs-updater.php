<?php
if (!defined('ABSPATH')) exit;
/** GitHub Releases updater using WordPress' native plugin update workflow. */
class MNBS_Updater {
    const CACHE_KEY = 'mnbs_github_release_v1';
    const API_VERSION = '2022-11-28';
    public static function instance() { static $i = null; if ($i === null) $i = new self(); return $i; }
    private function __construct() {
        add_filter('pre_set_site_transient_update_plugins', array($this, 'inject_update'));
        add_filter('site_transient_update_plugins', array($this, 'inject_update'));
        add_filter('plugins_api', array($this, 'plugin_information'), 20, 3);
        add_action('admin_post_mnbs_check_plugin_update', array($this, 'check_now'));
    }
    public static function repository_url() { $url = trim((string) get_option('mnbs_update_repository_url', '')); return $url !== '' ? $url : 'https://github.com/mnrahmanos/mn-business-suite'; }
    private function repository_parts() {
        $url = self::repository_url();
        if (!$url) return false;
        $parts = wp_parse_url($url);
        if (empty($parts['host']) || strtolower($parts['host']) !== 'github.com' || empty($parts['path'])) return false;
        $segments = array_values(array_filter(explode('/', trim($parts['path'], '/'))));
        if (count($segments) !== 2) return false;
        $owner = sanitize_user($segments[0], true);
        $repo = preg_replace('/[^A-Za-z0-9._-]/', '', $segments[1]);
        if (!$owner || !$repo) return false;
        return array($owner, $repo);
    }
    private function latest_release($force = false) {
        if (!$force) {
            $cached = get_transient(self::CACHE_KEY);
            if (is_array($cached) && !empty($cached['checked'])) return $cached;
        }
        $repo = $this->repository_parts();
        if (!$repo) return new WP_Error('mnbs_update_repo', __('Enter a valid public GitHub repository URL in Security & Backup settings.', 'mn-business-suite'));
        $api = 'https://api.github.com/repos/' . rawurlencode($repo[0]) . '/' . rawurlencode($repo[1]) . '/releases/latest';
        $response = wp_remote_get($api, array(
            'timeout' => 15,
            'redirection' => 3,
            'headers' => array('Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => self::API_VERSION, 'User-Agent' => 'MN-Business-Suite-WordPress-Updater')
        ));
        if (is_wp_error($response)) return $response;
        $code = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if ($code !== 200 || !is_array($body)) {
            $message = is_array($body) && !empty($body['message']) ? sanitize_text_field($body['message']) : __('GitHub release could not be retrieved.', 'mn-business-suite');
            return new WP_Error('mnbs_update_http', $message, array('status' => $code));
        }
        $asset_url = '';
        $asset_name = 'mn-business-suite.zip';
        if (!empty($body['assets']) && is_array($body['assets'])) {
            // Prefer the stable updater filename; also accept versioned MN Business Suite ZIP assets.
            foreach ($body['assets'] as $asset) {
                if (empty($asset['name']) || empty($asset['browser_download_url'])) continue;
                $name = (string) $asset['name'];
                $is_standard = ($name === $asset_name);
                $is_versioned_mnbs = (bool) preg_match('/^MN-Business-Suite-.*\.zip$/i', $name);
                if ($is_standard || $is_versioned_mnbs) {
                    $asset_url = esc_url_raw($asset['browser_download_url']);
                    break;
                }
            }
        }
        $release = array(
            'checked' => time(),
            'version' => isset($body['tag_name']) ? ltrim(sanitize_text_field($body['tag_name']), "vV") : '',
            'name' => isset($body['name']) ? sanitize_text_field($body['name']) : '',
            'html_url' => isset($body['html_url']) ? esc_url_raw($body['html_url']) : '',
            'package' => $asset_url,
            'body' => isset($body['body']) ? wp_kses_post($body['body']) : '',
            'published_at' => isset($body['published_at']) ? sanitize_text_field($body['published_at']) : ''
        );
        if (!$release['version'] || !$release['package']) {
            return new WP_Error('mnbs_update_asset', sprintf(__('Latest GitHub Release must have a version tag and a compatible MN Business Suite ZIP asset.', 'mn-business-suite')));
        }
        set_transient(self::CACHE_KEY, $release, 6 * HOUR_IN_SECONDS);
        return $release;
    }
    public function inject_update($transient) {
        if (!is_object($transient) || !$this->repository_parts()) return $transient;
        if (!isset($transient->response) || !is_array($transient->response)) $transient->response = array();
        if (!isset($transient->no_update) || !is_array($transient->no_update)) $transient->no_update = array();
        $release = $this->latest_release();
        if (is_wp_error($release)) return $transient;
        $plugin_file = plugin_basename(MNBS_FILE);
        if (version_compare($release['version'], MNBS_VERSION, '>')) {
            $item = new stdClass();
            $item->slug = dirname($plugin_file);
            $item->plugin = $plugin_file;
            $item->new_version = $release['version'];
            $item->url = $release['html_url'];
            $item->package = $release['package'];
            $item->tested = '';
            $item->requires = '6.2';
            $item->requires_php = '7.4';
            $transient->response[$plugin_file] = $item;
        } else {
            if (isset($transient->response[$plugin_file])) unset($transient->response[$plugin_file]);
            $transient->no_update[$plugin_file] = (object) array('slug' => dirname($plugin_file), 'plugin' => $plugin_file, 'new_version' => MNBS_VERSION, 'url' => $release['html_url'], 'package' => '');
        }
        return $transient;
    }
    public function plugin_information($result, $action, $args) {
        if ($action !== 'plugin_information' || empty($args->slug) || $args->slug !== 'mn-business-suite') return $result;
        $release = $this->latest_release();
        if (is_wp_error($release)) return $result;
        return (object) array(
            'name' => 'MN Business Suite',
            'slug' => 'mn-business-suite',
            'version' => $release['version'],
            'author' => '<a href="' . esc_url(home_url('/')) . '">MN Business Suite</a>',
            'homepage' => $release['html_url'],
            'requires' => '6.2',
            'requires_php' => '7.4',
            'download_link' => $release['package'],
            'sections' => array('description' => __('Universal business management plugin for WooCommerce.', 'mn-business-suite'), 'changelog' => $release['body'])
        );
    }
    public function check_now() {
        if (!current_user_can('update_plugins')) wp_die(esc_html__('You are not allowed to check plugin updates.', 'mn-business-suite'), 403);
        check_admin_referer('mnbs_check_plugin_update');
        delete_transient(self::CACHE_KEY);
        delete_site_transient('update_plugins');
        $release = $this->latest_release(true);
        $args = array('page' => 'mnbs-security', 'update_checked' => '1');
        if (is_wp_error($release)) $args['update_error'] = rawurlencode($release->get_error_message());
        else $args['update_version'] = rawurlencode($release['version']);
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit;
    }
}
