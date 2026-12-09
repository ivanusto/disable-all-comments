<?php
/**
 * Plugin Name: Disable All Comments
 * Plugin URI: https://yblog.org
 * Description: Completely disable all comment features in WordPress, including REST API, XML-RPC, and feeds. / 完全禁用 WordPress 網站的所有留言功能，包括 REST API、XML-RPC 與 RSS Feed。
 * Version: 1.2.0
 * Author: Ivan Lin
 * Author URI: https://yblog.org
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: disable-all-comments
 * Domain Path: /languages
 * Requires at least: 4.7
 * Requires PHP: 7.0
 * Update URI: https://github.com/ivanusto/disable-all-comments
 */

// Exit if accessed directly.
if (!defined('ABSPATH')) {
    exit;
}

class Disable_All_Comments {

    /**
     * Option holding the plugin settings.
     */
    const OPTION = 'disable_all_comments_settings';

    /**
     * Comment types the block editor uses for editorial notes (WordPress 6.9+)
     * and emoji reactions on notes (WordPress 7.2+).
     */
    const NOTE_TYPES = array('note', 'reaction');

    /**
     * Constructor
     */
    public function __construct() {
        // Disable comments support on init
        add_action('init', array($this, 'disable_comments_support'));

        // Optionally remove block editor notes; late so custom post types are registered
        add_action('init', array($this, 'maybe_disable_notes_support'), 999);
        
        // Close comments and pings
        add_filter('comments_open', '__return_false', 20, 2);
        add_filter('pings_open', '__return_false', 20, 2);
        
        // Hide existing comments
        add_filter('comments_array', '__return_empty_array', 10, 2);
        
        // Remove admin elements
        add_action('admin_menu', array($this, 'remove_comments_menu'));
        add_action('admin_bar_menu', array($this, 'remove_comments_admin_bar'), 999);
        add_action('wp_dashboard_setup', array($this, 'remove_comments_dashboard_widget'));
        
        // Add settings page
        add_action('admin_menu', array($this, 'add_settings_page'));
        add_action('admin_init', array($this, 'register_settings'));
        
        // Block comment post requests
        add_action('init', array($this, 'block_comments_post'));

        // Redirect comment feeds
        add_action('template_redirect', array($this, 'redirect_comment_feeds'));

        // Disable REST API comment endpoints (block editor notes stay available unless turned off)
        add_filter('rest_request_before_callbacks', array($this, 'restrict_comments_rest_requests'), 10, 3);

        // Disable XML-RPC comment methods
        add_filter('xmlrpc_comments_methods', array($this, 'disable_xmlrpc_comments'));

        // Remove pingback headers
        add_filter('wp_headers', array($this, 'filter_wp_headers'));
        add_filter('bloginfo_url', array($this, 'disable_pingback_url'), 10, 2);

        // Remove comments column from admin tables
        add_filter('manage_posts_columns', array($this, 'remove_comments_column'));
        add_filter('manage_pages_columns', array($this, 'remove_comments_column'));
        
        // Hook into custom post types columns
        add_action('admin_init', array($this, 'remove_comments_column_cpt'));

        // Hooks for activation/deactivation
        register_activation_hook(__FILE__, array($this, 'plugin_activation'));
        register_deactivation_hook(__FILE__, array($this, 'plugin_deactivation'));
    }

    /**
     * Disable comment support for all post types
     */
    public function disable_comments_support() {
        $post_types = get_post_types();
        foreach ($post_types as $post_type) {
            if (post_type_supports($post_type, 'comments')) {
                remove_post_type_support($post_type, 'comments');
                remove_post_type_support($post_type, 'trackbacks');
            }
        }
    }
    
    /**
     * Remove comments from admin menu
     */
    public function remove_comments_menu() {
        remove_menu_page('edit-comments.php');
    }
    
    /**
     * Remove comments from admin bar
     */
    public function remove_comments_admin_bar($wp_admin_bar) {
        $wp_admin_bar->remove_node('comments');
    }
    
    /**
     * Remove comments widget from dashboard
     */
    public function remove_comments_dashboard_widget() {
        remove_meta_box('dashboard_recent_comments', 'dashboard', 'normal');
    }
    
    /**
     * Remove comments column from posts and pages
     */
    public function remove_comments_column($columns) {
        if (isset($columns['comments'])) {
            unset($columns['comments']);
        }
        return $columns;
    }

    /**
     * Remove comments column from custom post types
     */
    public function remove_comments_column_cpt() {
        $post_types = get_post_types(array('public' => true), 'names');
        foreach ($post_types as $post_type) {
            add_filter("manage_edit-{$post_type}_columns", array($this, 'remove_comments_column'));
        }
    }
    
    /**
     * Block direct access to wp-comments-post.php
     */
    public function block_comments_post() {
        global $pagenow;
        $request_uri = isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '';
        if ($pagenow === 'wp-comments-post.php' || strpos($request_uri, 'wp-comments-post.php') !== false) {
            wp_die(
                esc_html__('Comments are closed on this site.', 'disable-all-comments'),
                esc_html__('Comments Disabled', 'disable-all-comments'),
                array('response' => 403)
            );
        }
    }

    /**
     * Redirect comment feeds to homepage
     */
    public function redirect_comment_feeds() {
        if (is_comment_feed()) {
            wp_safe_redirect(home_url('/'), 301);
            exit;
        }
    }

    /**
     * Whether block editor notes and reactions are turned off as well.
     */
    public function notes_disabled() {
        $settings = get_option(self::OPTION, array());
        return is_array($settings) && !empty($settings['disable_notes']);
    }

    /**
     * Remove the "notes" sub-feature of editor support from every post type,
     * so the block editor hides the Notes panel instead of failing to load it.
     */
    public function maybe_disable_notes_support() {
        if (!$this->notes_disabled()) {
            return;
        }

        foreach (get_post_types() as $post_type) {
            $supports = get_all_post_type_supports($post_type);
            if (!isset($supports['editor']) || !is_array($supports['editor'])) {
                continue;
            }

            $has_notes = false;
            $args      = array();
            foreach ($supports['editor'] as $item) {
                if (is_array($item) && array_key_exists('notes', $item)) {
                    $has_notes = true;
                    unset($item['notes']);
                }
                if (!is_array($item) || !empty($item)) {
                    $args[] = $item;
                }
            }

            if (!$has_notes) {
                continue;
            }

            remove_post_type_support($post_type, 'editor');
            if (empty($args)) {
                add_post_type_support($post_type, 'editor');
            } else {
                add_post_type_support($post_type, 'editor', ...$args);
            }
        }
    }

    /**
     * Refuse REST requests for comments.
     *
     * The /wp/v2/comments routes stay registered because the block editor
     * stores notes (WordPress 6.9+) and their emoji reactions (7.2+) there as
     * comments of type "note" and "reaction". Requests for those types are
     * passed through to core, which allows them only for users who can edit
     * the post. Every other comment request gets the same 404 an unregistered
     * route returns. With notes turned off in the settings, all of them do.
     *
     * @param WP_REST_Response|WP_HTTP_Response|WP_Error|mixed $response Result to send to the client.
     * @param array                                            $handler  Route handler used for the request.
     * @param WP_REST_Request                                  $request  Request used to generate the response.
     * @return mixed The unchanged response, or a WP_Error for a refused request.
     */
    public function restrict_comments_rest_requests($response, $handler, $request) {
        if (!($request instanceof WP_REST_Request)) {
            return $response;
        }

        $route = (string) $request->get_route();
        if (!preg_match('#^/wp/v2/comments(?:/(\d+))?/?$#', $route, $matches)) {
            return $response;
        }

        if (!$this->notes_disabled()) {
            if (!empty($matches[1])) {
                $comment = get_comment((int) $matches[1]);
                $type    = $comment ? $comment->comment_type : '';
            } else {
                $type = $request->get_param('type');
            }

            if (is_string($type) && in_array($type, self::NOTE_TYPES, true)) {
                return $response;
            }
        }

        return new WP_Error(
            'rest_no_route',
            __('No route was found matching the URL and request method.', 'disable-all-comments'),
            array('status' => 404)
        );
    }

    /**
     * Disable comment XML-RPC methods
     */
    public function disable_xmlrpc_comments($methods) {
        $comment_methods = array(
            'wp.newComment',
            'wp.getComment',
            'wp.getComments',
            'wp.getCommentStatusList',
            'wp.getCommentCount',
            'wp.editComment',
            'wp.deleteComment'
        );
        foreach ($comment_methods as $method) {
            if (isset($methods[$method])) {
                unset($methods[$method]);
            }
        }
        return $methods;
    }

    /**
     * Filter out X-Pingback headers
     */
    public function filter_wp_headers($headers) {
        if (isset($headers['X-Pingback'])) {
            unset($headers['X-Pingback']);
        }
        return $headers;
    }

    /**
     * Disable pingback url
     */
    public function disable_pingback_url($output, $show) {
        if ($show === 'pingback_url') {
            return '';
        }
        return $output;
    }
    
    /**
     * Add Settings Page
     */
    public function add_settings_page() {
        add_options_page(
            __('Comments Settings', 'disable-all-comments'),
            __('Disable Comments', 'disable-all-comments'),
            'manage_options',
            'disable-all-comments',
            array($this, 'render_settings_page')
        );
    }
    
    /**
     * Register the plugin settings
     */
    public function register_settings() {
        register_setting(
            'disable_all_comments',
            self::OPTION,
            array(
                'type'              => 'array',
                'sanitize_callback' => array($this, 'sanitize_settings'),
                'default'           => array('disable_notes' => false),
            )
        );
    }

    /**
     * Sanitize the plugin settings
     *
     * @param mixed $input Submitted settings.
     * @return array Sanitized settings.
     */
    public function sanitize_settings($input) {
        return array(
            'disable_notes' => is_array($input) && !empty($input['disable_notes']),
        );
    }

    /**
     * Render Settings Page
     */
    public function render_settings_page() {
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Disable Comments Settings', 'disable-all-comments'); ?></h1>
            <div class="notice notice-success">
                <p><?php esc_html_e('All comment features have been successfully disabled.', 'disable-all-comments'); ?></p>
            </div>
            <div class="card" style="max-width: 800px; margin-top: 20px;">
                <h2><?php esc_html_e('Active Enforcements', 'disable-all-comments'); ?></h2>
                <p><?php esc_html_e('This plugin enforces the following settings globally:', 'disable-all-comments'); ?></p>
                <ul style="list-style-type: disc; margin-left: 20px; line-height: 1.6;">
                    <li><strong><?php esc_html_e('Comment Support:', 'disable-all-comments'); ?></strong> <?php esc_html_e('Disabled for all post types (posts, pages, and custom post types).', 'disable-all-comments'); ?></li>
                    <li><strong><?php esc_html_e('Existing Comments:', 'disable-all-comments'); ?></strong> <?php esc_html_e('Hidden from displaying on front-end templates.', 'disable-all-comments'); ?></li>
                    <li><strong><?php esc_html_e('Spam Prevention:', 'disable-all-comments'); ?></strong> <?php esc_html_e('Direct HTTP POST requests to wp-comments-post.php are blocked (403 Forbidden).', 'disable-all-comments'); ?></li>
                    <li><strong><?php esc_html_e('API Access:', 'disable-all-comments'); ?></strong> <?php esc_html_e('REST API comment requests are refused and comment XML-RPC methods are disabled. Block editor notes and their reactions stay available to users who can edit the post, unless turned off below.', 'disable-all-comments'); ?></li>
                    <li><strong><?php esc_html_e('Feeds & Pingbacks:', 'disable-all-comments'); ?></strong> <?php esc_html_e('Comment RSS feeds are redirected to homepage. Pingback headers and links are removed.', 'disable-all-comments'); ?></li>
                    <li><strong><?php esc_html_e('Dashboard Clean-up:', 'disable-all-comments'); ?></strong> <?php esc_html_e('Comments menu, admin bar node, recent comments widget, and comments table columns are hidden.', 'disable-all-comments'); ?></li>
                </ul>
            </div>
            <form method="post" action="options.php" class="card" style="max-width: 800px; margin-top: 20px;">
                <h2><?php esc_html_e('Block Editor Notes', 'disable-all-comments'); ?></h2>
                <?php settings_fields('disable_all_comments'); ?>
                <p>
                    <label>
                        <input type="checkbox" name="<?php echo esc_attr(self::OPTION); ?>[disable_notes]" value="1" <?php checked($this->notes_disabled()); ?> />
                        <?php esc_html_e('Also disable block editor notes and their reactions', 'disable-all-comments'); ?>
                    </label>
                </p>
                <p class="description"><?php esc_html_e('Notes are editorial remarks left on blocks while editing. They are never shown to visitors and are stored as comments of type "note" (reactions as "reaction"). When this is checked, the Notes panel is removed from the editor and the REST API refuses them like other comments.', 'disable-all-comments'); ?></p>
                <?php submit_button(); ?>
            </form>
        </div>
        <?php
    }
    
    /**
     * Plugin activation hook
     */
    public function plugin_activation() {
        add_option('disable_all_comments_activated', true);
    }
    
    /**
     * Plugin deactivation hook
     */
    public function plugin_deactivation() {
        delete_option('disable_all_comments_activated');
    }
}

// Initialize the plugin.
new Disable_All_Comments();
