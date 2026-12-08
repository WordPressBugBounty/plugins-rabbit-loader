<?php

if (!defined('ABSPATH')) {
    exit;
}

final class RL6_Admin
{
    const PAGE = 'rabbitloader';
    const NONCE = 'rl6_admin';

    const NOTICE_TEXT = [
        'grace' => 'Your RabbitLoader payment is overdue. Image delivery continues for now; please update your billing to avoid suspension.',
        'suspended' => 'Your RabbitLoader account is suspended. Images are served from your own server and new uploads are paused. Update your billing to restore service.',
        'free_plan' => 'This site is on the RabbitLoader Free plan.',
		'image_limit' => 'Image limit reached. Existing optimized images stay on the CDN; new images stay on your server. Upgrade to optimize more.',
        'storage_limit' => 'This site has reached its RabbitLoader storage limit. New images are not being uploaded to the CDN.',
        'pageview_limit' => 'This site has reached its RabbitLoader pageview limit for this period. Images are served from your own server until the period resets or you upgrade.',
        'quota_exhausted' => 'RabbitLoader quota is exhausted for this site. Images are served from your own server.',
    ];

    /** Notice codes the Overview alert bar already covers (not repeated as WP notices on our page). */
    const ALERT_CODES = ['suspended', 'image_limit', 'storage_limit', 'pageview_limit', 'quota_exhausted'];

    /** key => [section, label, help] */
    const TOGGLES = [
        'cdn' => ['images', 'Image CDN', 'Upload images automatically and serve them from the RabbitLoader CDN in WebP/AVIF. Homepage first.'],
        'lazy' => ['images', 'Lazy-load images', 'Images below the fold load as the visitor scrolls. The main (hero) image is never lazy.'],
        'dims' => ['images', 'Add image width and height', 'Stops the page jumping while images load (better CLS score).'],
        'preload' => ['images', 'Preload the main image', 'Prioritize a measured LCP image when available; avoid speculative logo preloads.'],
        'cssbg' => ['images', 'Background images in CSS files', 'Serves background images from theme and page-builder CSS (e.g. Elementor) through the CDN.'],
        'iframes' => ['media', 'Lazy-load videos and iframes', 'YouTube and other embeds load when scrolled into view. The first embed on a page loads normally.'],
        'fonts' => ['media', 'Show text while Google Fonts load', 'Text appears straight away in a fallback font (font-display: swap).'],
        'preconnect' => ['media', 'Connect early to the CDN and font servers', 'Saves the first connection time on every page (preconnect).'],
        'page_cache' => ['media', 'Public page disk cache', 'Cache explicitly approved public pages for two minutes.'],
        'browser_cache' => ['media', 'Browser cache for generated assets', 'Immutable caching for generated assets on approved Apache hosts.'],
        'js_minify' => ['media', 'Minify JavaScript', 'Automatically minify eligible classic scripts when analyzed; original scripts remain the fallback.'],
        'css_minify' => ['media', 'Minify CSS', 'Create smaller copies of supported local stylesheets.'],
        'font_preload' => ['media', 'Preload approved fonts', 'Preload up to two explicitly selected WOFF2 fonts.'],
        'html_minify' => ['media', 'Minify HTML', 'Reduce HTML markup size while preserving text and scripts.'],
        'defer_js' => ['media', 'Defer JavaScript (experimental)', 'WordPress 6.3+ only. Defer eligible local footer scripts using native dependency handling.'],
        'js_delay' => ['media', 'Delay JavaScript', 'Delay independently validated scripts until interaction or timeout.'],
        'js_combine' => ['media', 'Combine JavaScript', 'Combine compatible scripts after validation.'],
        'js_async' => ['media', 'Async JavaScript', 'Load independently validated scripts asynchronously.'],
        'js_preload' => ['media', 'Preload JavaScript', 'Prioritize selected validated script downloads.'],
        'css_combine' => ['media', 'Combine CSS', 'Combine adjacent compatible stylesheets after validation.'],
        'critical_css' => ['media', 'Critical CSS', 'Automatically publish CSS that passes desktop and mobile safety validation.'],
        'async_css' => ['media', 'Asynchronous CSS', 'Load validated styles asynchronously after critical CSS is available.'],
        'wpextras' => ['media', 'Remove WordPress emoji and embed scripts', 'Two small scripts most sites don\'t need.'],
    ];

    const API_TOGGLES = [
        'html_minify' => 'html-minify',
        'css_minify' => 'css-minify',
        'font_preload' => 'font-preload',
        'page_cache' => 'page-cache',
        'browser_cache' => 'browser-cache',
        'js_minify' => 'js-minify',
    ];

    const TABS = ['overview', 'pages', 'settings'];

    /**
     * Overview optimization grid, in display order: key => [name, one-line description, icon].
     * Keys without a TOGGLES entry are "Coming soon" cards.
     */
    const OPT_CARDS = [
        'cdn' => ['Image CDN', 'WebP and AVIF from the edge', 'globe'],
        'lazy' => ['Lazy load', 'Images load as visitors scroll', 'download'],
        'dims' => ['Image sizes', 'No layout shift while loading', 'frame'],
        'preload' => ['Preload main image', 'Measured priority when available', 'bolt'],
        'iframes' => ['Videos and iframes', 'Embeds load on scroll', 'video'],
        'fonts' => ['Fonts', 'Text shows instantly', 'type'],
        'cssbg' => ['CSS backgrounds', 'Theme and builder images via CDN', 'palette'],
        'page_cache' => ['Public page disk cache', 'Cache explicitly approved public pages for two minutes.', 'code'],
        'browser_cache' => ['Browser cache for generated assets', 'Immutable caching for generated assets on approved Apache hosts.', 'code'],
        'js_minify' => ['Minify JavaScript', 'Automatically minify eligible classic scripts when analyzed; original scripts remain the fallback.', 'code'],
        'css_minify' => ['CSS minification', 'Reduce supported CSS file sizes', 'code'],
        'font_preload' => ['Font preloading', 'Preload explicitly selected fonts', 'type'],
        'html_minify' => ['HTML minification', 'Reduce HTML markup size', 'code'],
        'defer_js' => ['Defer JavaScript', 'Scripts run after content', 'code'],
        'js_delay' => ['Delay JavaScript', 'Delay validated independent scripts', 'code'],
        'js_combine' => ['Combine JavaScript', 'Merge compatible scripts', 'code'],
        'js_async' => ['Async JavaScript', 'Load validated independent scripts asynchronously', 'code'],
        'js_preload' => ['Preload JavaScript', 'Prioritize selected script downloads', 'code'],
        'css_combine' => ['Combine CSS', 'Merge compatible stylesheets', 'brush'],
        'critical_css' => ['Critical CSS', 'Top of the page appears instantly', 'brush'],
        'async_css' => ['Asynchronous CSS', 'Validated styles load without blocking rendering', 'brush'],
    ];

    /** Inline stroke icons (24px viewBox), drawn at 18px. */
    const ICONS = [
        'page_ok' => '<path d="M14 3v4a1 1 0 0 0 1 1h4"/><path d="M17 21H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h7l5 5v11a2 2 0 0 1-2 2z"/><path d="m9 15 2 2 4-4"/>',
        'progress' => '<path d="M12 3a9 9 0 1 0 9 9"/>',
        'image' => '<rect x="3" y="4" width="18" height="16" rx="3"/><circle cx="9" cy="10" r="2"/><path d="m21 16-5-5-9 9"/>',
        'eye' => '<path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
        'globe' => '<circle cx="12" cy="12" r="9"/><path d="M3.6 9h16.8M3.6 15h16.8M12 3a15 15 0 0 1 0 18M12 3a15 15 0 0 0 0 18"/>',
        'download' => '<path d="M12 4v12M7 11l5 5 5-5M5 20h14"/>',
        'frame' => '<path d="M4 8V4h4M20 8V4h-4M4 16v4h4M20 16v4h-4"/>',
        'bolt' => '<path d="M13 3 4 14h7l-1 7 9-11h-7z"/>',
        'video' => '<rect x="3" y="5" width="18" height="14" rx="3"/><path d="m10 9 5 3-5 3z"/>',
        'type' => '<path d="M4 20 10 4l6 16M6.5 14h7M17 20h4"/>',
        'palette' => '<path d="M12 21a9 9 0 1 1 9-9c0 2-1.5 3-3 3h-2a2 2 0 0 0-1 3.7A1.5 1.5 0 0 1 12 21z"/><circle cx="7.5" cy="11" r="1"/><circle cx="12" cy="7.5" r="1"/><circle cx="16.5" cy="11" r="1"/>',
        'code' => '<path d="m8 8-4 4 4 4M16 8l4 4-4 4M14 4l-4 16"/>',
        'code_square' => '<rect x="3" y="3" width="18" height="18" rx="3"/><path d="m9 9-3 3 3 3M15 9l3 3-3 3"/>',
        'document' => '<path d="M14 3v5h5M6 3h8l5 5v13H6zM9 13h6M9 17h6"/>',
        'database' => '<ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v6c0 1.7 3.6 3 8 3s8-1.3 8-3V5M4 11v6c0 1.7 3.6 3 8 3s8-1.3 8-3v-6"/>',
        'brush' => '<path d="M3 21v-4a4 4 0 1 1 4 4H3zM21 3A16 16 0 0 0 8.4 13.6M21 3a16 16 0 0 1-10.6 12.6"/>',
        'external' => '<path d="M14 4h6v6M20 4l-9 9M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5"/>',
        'refresh' => '<path d="M20 11A8 8 0 0 0 5.6 6.6L4 8M4 4v4h4M4 13a8 8 0 0 0 14.4 4.4L20 16M20 20v-4h-4"/>',
        'warning' => '<path d="M12 9v4M12 17h.01M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/>',
    ];

    /** Reason codes (rl-api and sync) in plain words, for the activity log. */
    const REASON_TEXT = [
        'type_not_allowed' => 'file type not allowed',
        'file_too_large' => 'file is larger than the plan allows',
        'url_owned_elsewhere' => 'image belongs to another site',
        'checksum_mismatch' => 'file changed during upload',
        'image_limit' => 'image limit',
        'storage_limit' => 'storage limit',
        'plan_no_uploads' => 'plan has no uploads',
        'account_suspended' => 'account suspended',
        'pageview_limit' => 'pageview limit',
        'quota_exhausted' => 'quota exhausted',
        'token_invalid' => 'connection expired',
        'network' => 'network error',
    ];

    public static function init()
    {
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('admin_init', [__CLASS__, 'register_settings']);
        add_action('admin_notices', [__CLASS__, 'notices']);
        add_action('admin_post_rl6_sync_now', [__CLASS__, 'action_sync_now']);
        add_action('wp_ajax_rl6_sync_step', [__CLASS__, 'ajax_sync_step']);
        add_action('wp_ajax_rl6_toggle_pref', [__CLASS__, 'ajax_toggle_pref']);
        add_action('admin_post_rl6_browser_cache_probe', [__CLASS__, 'browser_cache_probe']);
        add_action('wp_ajax_rl6_toggle_page_pref', [__CLASS__, 'ajax_toggle_page_pref']);
        add_action('admin_post_rl6_refresh', [__CLASS__, 'action_refresh']);
        add_action('admin_post_rl6_disconnect', [__CLASS__, 'action_disconnect']);
		add_action('admin_post_rl6_pause', [__CLASS__, 'action_pause']);
		add_action('admin_post_rl6_purge', [__CLASS__, 'action_purge']);
		add_action('admin_post_rl6_page_pause', [__CLASS__, 'action_page_pause']);
		add_action('admin_post_rl6_page_purge', [__CLASS__, 'action_page_purge']);
		add_action('add_meta_boxes', [__CLASS__, 'add_pause_meta_box']);
		add_action('save_post', [__CLASS__, 'save_pause_meta_box']);
        add_action('wp_ajax_rl6_connection_start', [__CLASS__, 'ajax_connection_start']);
        add_action('wp_ajax_rl6_connection_save', [__CLASS__, 'ajax_save_keys']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue']);
    }

    public static function menu()
    {
        add_menu_page('RabbitLoader', 'RabbitLoader', 'manage_options', self::PAGE, [__CLASS__, 'render'], 'data:image/svg+xml;base64,' . base64_encode(str_replace('#0076CE', '#a7aaad', file_get_contents(RL6_DIR . 'admin/mark.svg'))), 20);
    }

    public static function register_settings()
    {
        register_setting('rl6_settings_group', RL6_Settings::PREF_OPTION, [
            'type' => 'array',
            'sanitize_callback' => function ($input) {
                $input = is_array($input) ? $input : [];
                $out = RL6_Settings::prefs(); // Exclusions must not reset optimization preferences.
                foreach (array_keys(self::TOGGLES) as $k) {
                    if (array_key_exists($k, $input)) $out[$k] = empty($input[$k]) ? 0 : 1;
                }
                foreach (['excl_pages', 'excl_images'] as $k) {
                    $v = isset($input[$k]) ? (string) $input[$k] : '';
                    $lines = array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $v)));
                    $out[$k] = implode("\n", array_slice(array_map('sanitize_text_field', $lines), 0, 100));
                }
                return $out;
            },
        ]);
    }

    public static function enqueue($hook)
    {
        if ($hook !== 'toplevel_page_' . self::PAGE) {
            return;
        }
        wp_enqueue_style('rl6-admin', RL6_URL . 'admin/admin.css', [], self::asset_ver('admin/admin.css'));
        $connected = RL6_Settings::is_connected();
        if ($connected) {
            // Sync now loop, optimization switches and the activity "Show all" toggle.
            wp_enqueue_script('rl6-sync', RL6_URL . 'admin/sync.js', [], self::asset_ver('admin/sync.js'), false);
            wp_localize_script('rl6-sync', 'RL6Sync', [
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'nonce' => wp_create_nonce('rl6_sync_step'),
                'toggleNonce' => wp_create_nonce('rl6_toggle_pref'),
                'pageToggleNonce' => wp_create_nonce('rl6_toggle_page_pref'),
            ]);
        }
        // Also load for connected sites: an administrator may choose another account
        // without first disconnecting or deleting the site's optimization data.
        wp_enqueue_script('rl5-connect', RL6_URL . 'admin/connect.js', [], self::asset_ver('admin/connect.js'), false);
        wp_localize_script('rl5-connect', 'RL5Config', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('rl-ajax-nonce'),
            'homeUrl' => home_url(),
            'dashboardUrl' => admin_url('admin.php?page=' . self::PAGE),
            'connectBaseUrl' => RL6_Settings::console_connect_url(),
        ]);
    }

    /** Content version survives ZIP extraction timestamps and intermediary caches. */
    private static function asset_ver($rel)
    {
        $hash = @hash_file('sha256', RL6_DIR . $rel);
        return RL6_VERSION . '.' . ($hash ? substr($hash, 0, 12) : '0');
    }

    public static function notices()
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        if (get_option(RL6_API::RECONNECT_NOTICE, false)) {
            echo '<div class="notice notice-error"><p><strong>' . esc_html__('Reconnect RabbitLoader', 'rabbitloader') . '</strong> ';
            if (self::on_own_page()) { self::connect_button(__('Reconnect RabbitLoader', 'rabbitloader'), 'button button-primary'); }
            else { echo '<a class="button button-primary" href="' . esc_url(admin_url('admin.php?page=' . self::PAGE)) . '">' . esc_html__('Reconnect RabbitLoader', 'rabbitloader') . '</a>'; }
            echo '</p></div>';
            return;
        }
        if (!RL6_Settings::is_connected()) { return; }
        $own = self::on_own_page();
        $status = RL6_Status::get();
        if (self::token_invalid()) {
            if ($own) {
                return; // the Overview alert bar shows it with a Reconnect button
            }
            printf(
                '<div class="notice notice-error"><p>%s <a href="%s">%s</a></p></div>',
                esc_html__('RabbitLoader could not verify this site\'s connection.', 'rabbitloader'),
                esc_url(admin_url('admin.php?page=' . self::PAGE)),
                esc_html__('Open RabbitLoader', 'rabbitloader')
            );
            return;
        }
        $notices = isset($status['notices']) && is_array($status['notices']) ? $status['notices'] : [];
        foreach ($notices as $n) {
            $code = isset($n['code']) ? (string) $n['code'] : '';
            if (!isset(self::NOTICE_TEXT[$code])) {
                continue;
            }
            if ($code === 'free_plan' && !$own) {
                continue; // informational: only on the RabbitLoader page
            }
            if ($own && in_array($code, self::ALERT_CODES, true)) {
                continue; // shown in the Overview alert bar
            }
            $level = isset($n['level']) ? (string) $n['level'] : 'info';
            $class = $level === 'error' ? 'notice-error' : ($level === 'warning' ? 'notice-warning' : 'notice-info');
            printf('<div class="notice %s"><p><strong>RabbitLoader:</strong> %s</p></div>', esc_attr($class), esc_html(self::NOTICE_TEXT[$code]));
        }
    }

    private static function on_own_page()
    {
        return isset($_GET['page']) && $_GET['page'] === self::PAGE; // phpcs:ignore WordPress.Security.NonceVerification
    }

    private static function token_invalid()
    {
        if (!RL6_Settings::is_connected()) {
            return false;
        }
        $s = RL6_Status::get();
        return in_array('token_invalid', (array) ($s['reasons'] ?? []), true);
    }

    private static function current_tab()
    {
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'overview'; // phpcs:ignore WordPress.Security.NonceVerification
        if (in_array($tab, ['optimizations','exclusions'], true)) $tab = 'settings';
        return in_array($tab, self::TABS, true) ? $tab : 'overview';
    }

    private static function query_arg($key)
    {
        return isset($_GET[$key]) ? sanitize_text_field(wp_unslash($_GET[$key])) : ''; // phpcs:ignore WordPress.Security.NonceVerification
    }

    private static function tab_url($tab, array $args = [])
    {
        return add_query_arg(array_merge(['page' => self::PAGE, 'tab' => $tab], $args), admin_url('admin.php'));
    }

    private static function dash_url($path = 'dashboard')
    {
        return 'https://dashboard.rabbitloader.com/' . rawurlencode(RL6_Settings::did()) . '/' . $path;
    }

    /** Billing route on the production dashboard. */
    private static function billing_url()
    {
        return self::dash_url('billing');
    }

    /** Pageview usage is shown on the dashboard overview. */
    private static function usage_url()
    {
        return self::dash_url('dashboard');
    }

    /** An inline stroke icon. Markup is a constant from ICONS, so it is printed as is. */
    private static function icon($name, $size = 18)
    {
        if (!isset(self::ICONS[$name])) {
            return '';
        }
        return '<svg width="' . (int) $size . '" height="' . (int) $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . self::ICONS[$name] . '</svg>';
    }

    // ------------------------------------------------------------------ page frame

    public static function render()
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $connected = RL6_Settings::is_connected();
        $tab = self::current_tab();

        echo '<div class="wrap rl6">';
        self::render_topbar($connected ? $tab : '');

        if (isset($_GET['rl6_msg'])) { // phpcs:ignore WordPress.Security.NonceVerification
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html(sanitize_text_field(wp_unslash($_GET['rl6_msg']))) . '</p></div>'; // phpcs:ignore
        }

        if (!$connected) {
            self::render_connect_card();
            echo '</div>';
            return;
        }

        switch ($tab) {
            case 'pages':
                self::render_pages(self::query_arg('filter'));
                break;
            case 'settings':
                self::render_settings();
                break;
            default:
                self::render_overview();
        }
        echo '</div>';
    }

    /** Shared compact header on all connected tabs. */
    private static function render_topbar($active)
    {
        echo '<div class="rl6-topbar rl6-topbar--merged">';
        printf(
            '<h1 class="rl6-brand"><img src="%s" alt="" width="32" height="32"><span>RabbitLoader</span></h1>',
            esc_url(RL6_URL . 'admin/mark.svg')
        );
        if ($active !== '') {
            self::render_header_identity();
            $labels = [
                'overview' => __('Overview', 'rabbitloader'),
                'pages' => __('Pages', 'rabbitloader'),
                'settings' => __('Settings', 'rabbitloader'),
            ];
            echo '<nav class="rl6-tabs" aria-label="' . esc_attr__('RabbitLoader sections', 'rabbitloader') . '">';
            foreach ($labels as $tab => $label) {
                $is = $tab === $active;
                printf(
                    '<a class="rl6-tab%s" href="%s"%s>%s</a>',
                    $is ? ' is-active' : '',
                    esc_url(self::tab_url($tab)),
                    $is ? ' aria-current="page"' : '',
                    esc_html($label)
                );
            }
            echo '</nav>';
            self::render_header_actions();
        }
        echo '</div>';
        echo '<hr class="wp-header-end">';
    }

    /** Not-connected screen: one centred sign-in card. connect.js binds the .rl6-connect-trigger button. */
    private static function render_connect_card()
    {
        echo '<section class="rl6-card rl6-connect-card" aria-labelledby="rl6-h-connect">';
        printf('<img class="rl6-connect-card__logo" src="%s" alt="" width="56" height="56">', esc_url(RL6_URL . 'admin/mark.svg'));
        echo '<h2 id="rl6-h-connect" class="rl6-connect-card__title">' . esc_html__('Connect RabbitLoader', 'rabbitloader') . '</h2>';
        echo '<p class="rl6-connect-card__text">' . esc_html__('Sign in to your RabbitLoader account to start optimizing this site.', 'rabbitloader') . '</p>';
        echo '<ul class="rl6-connect-card__points">';
        foreach ([
            __('Images served from the CDN in WebP and AVIF', 'rabbitloader'),
            __('Lazy loading for images and embeds', 'rabbitloader'),
            __('Text shows straight away while fonts load', 'rabbitloader'),
        ] as $point) {
            echo '<li>' . esc_html($point) . '</li>';
        }
        echo '</ul>';
        self::connect_button(__('Connect RabbitLoader', 'rabbitloader'), 'rl6-btn rl6-btn--primary rl6-connect-card__button');
        echo '<p id="rl5-connect-status" class="rl6-status-msg rl6-connect-card__status" aria-live="polite"></p>';
        echo '<p class="rl6-label">' . esc_html__('Sign-in happens in a separate RabbitLoader window.', 'rabbitloader') . '</p>';
        echo '</section>';
    }

    /** Native V3 connection (new account, reconnect, or switch account). */
    private static function connect_button($label, $class)
    {
        echo '<button type="button" class="' . esc_attr($class) . ' rl6-connect-trigger">' . esc_html($label) . '</button>';
    }

    // ------------------------------------------------------------------ overview

    private static function render_overview()
    {
        $s = RL6_Status::get();
        $n = self::overview_numbers();

        self::render_alerts(self::alerts($s));
        if (self::token_invalid()) {
            echo '<p id="rl5-connect-status" class="rl6-status-msg" aria-live="polite"></p>';
        }
        self::render_stats($n);
        echo '<div class="rl6-overview-main">';
        // Left column: homepage performance (AJAX-replaced as a whole by
        // performance-panel.js), then site-wide controls and maintenance actions.
        echo '<div class="rl6-overview-performance">';
        RL6_Performance::overview_ui();
        self::render_opt_grid($s);
        self::render_maintenance_actions($s);
        echo '</div><div class="rl6-overview-side">';
        self::render_plan_card($s, $n);
        self::render_technical_details($s, $n);
        echo '</div></div>';
        self::render_pages_preview();
        self::render_image_summary($s, $n);
    }

    /** Account usage is supplied by the existing authenticated status endpoint. */
    private static function render_plan_card($s, $n)
    {
        echo '<section class="rl6-card rl6-pane rl6-plan-card"><div class="rl6-head"><h2 class="rl6-h2">' . esc_html__('Current plan', 'rabbitloader') . '</h2></div>';
        echo '<p class="rl6-plan-name">' . esc_html($s['plan'] ?? __('Plan unavailable', 'rabbitloader')) . '</p>';
        $items = [
            [__('Pageviews', 'rabbitloader'), 'pageviews_used', 'pageviews_limit', false],
            [__('Image quota', 'rabbitloader'), 'images_used', 'images_limit', false],
            [__('CDN storage', 'rabbitloader'), 'bytes_used', 'bytes_limit', true],
        ];
        foreach ($items as $item) {
            list($label, $used_key, $limit_key, $bytes) = $item;
            $used = isset($s[$used_key]) && is_numeric($s[$used_key]) ? max(0, (float) $s[$used_key]) : null;
            $limit = isset($s[$limit_key]) && is_numeric($s[$limit_key]) ? max(0, (float) $s[$limit_key]) : null;
            $used_text = $used === null ? '—' : ($bytes ? size_format($used, 1) : number_format_i18n($used));
            $limit_text = $limit === null ? (($limit_key === 'pageviews_limit' && array_key_exists($limit_key, $s)) ? __('Unlimited', 'rabbitloader') : '—') : ($bytes ? size_format($limit, 1) : number_format_i18n($limit));
            $pct = $used !== null && $limit !== null && $limit > 0 ? min(100, 100 * $used / $limit) : null;
            echo '<div class="rl6-plan-usage"><div class="rl6-plan-label"><span>' . esc_html($label) . '</span><strong>' . esc_html($used_text . ' / ' . $limit_text) . '</strong></div>';
            if ($pct !== null) {
                echo '<div class="rl6-plan-track" role="progressbar" aria-label="' . esc_attr($label) . '" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . esc_attr(round($pct, 1)) . '"><span style="width:' . esc_attr($pct) . '%"></span></div>';
            }
            echo '</div>';
        }
        echo '<a class="rl6-btn rl6-btn--outline rl6-plan-upgrade" href="' . esc_url(self::billing_url()) . '" target="_blank" rel="noopener">' . esc_html__('Upgrade your plan', 'rabbitloader') . ' &rarr;</a>';
        echo '<p class="rl6-label rl6-plan-note">' . esc_html(sprintf(__('%s images confirmed locally on CDN', 'rabbitloader'), $n['cdn'])) . '</p></section>';
    }

    /** Compact maintenance row below the site-wide controls. Same forms, nonces and confirmations as before. */
    private static function render_maintenance_actions($status)
    {
        $paused = !empty($status['paused']);
        echo '<section class="rl6-card rl6-maint" aria-labelledby="rl6-h-maint">';
        echo '<div class="rl6-maint__text"><h2 id="rl6-h-maint" class="rl6-maint__title">' . esc_html__('Maintenance', 'rabbitloader') . '</h2>';
        echo '<p class="rl6-label rl6-mode-description"><span class="rl6-dot rl6-dot--' . ($paused ? 'neutral' : 'ok') . '" aria-hidden="true"></span> ' . esc_html($paused ? __('Optimization is paused. Stored images are retained.', 'rabbitloader') : __('Optimization is active for public visitors.', 'rabbitloader')) . '</p></div>';
        echo '<div class="rl6-maint__actions">';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="rl6-inline"><input type="hidden" name="action" value="rl6_pause"><input type="hidden" name="paused" value="' . ($paused ? '0' : '1') . '">';
        wp_nonce_field('rl6_pause');
        echo '<button class="rl6-btn rl6-btn--outline">' . esc_html($paused ? __('Resume optimization', 'rabbitloader') : __('Pause optimization', 'rabbitloader')) . '</button></form> ';
        self::action_button('rl6_purge', __('Purge optimization cache', 'rabbitloader'), 'rl6-btn rl6-btn--danger-quiet', __('Purge cached optimization files?', 'rabbitloader'));
        echo '</div></section>';
    }

    /** Browser cache probe result (read only), or null when never measured. */
    private static function browser_cache_diagnostic()
    {
        return class_exists('RL6_Browser_Cache') && method_exists('RL6_Browser_Cache', 'diagnostics') ? RL6_Browser_Cache::diagnostics() : null;
    }

    /** One-line browser cache verification text, built from the same fields as before. */
    private static function browser_cache_text($diagnostic)
    {
        if (!$diagnostic) {
            return __('Browser cache policy not yet measured.', 'rabbitloader');
        }
        $message = ucfirst(str_replace('_', ' ', $diagnostic['status']));
        if (isset($diagnostic['effective'])) $message .= ' · public max-age ' . (int) $diagnostic['effective']['max_age'] . ' seconds' . ($diagnostic['effective']['immutable'] ? ', immutable' : '');
        if (isset($diagnostic['reason'])) $message .= ' · ' . str_replace('_', ' ', $diagnostic['reason']);
        return $message . ' · ' . wp_date('M j, Y H:i', $diagnostic['checked_at']);
    }

    /** Plain words for RL6_Optimization_Delivery::sync_report() bundle states. None of them means live delivery is confirmed. */
    const BUNDLE_STATE_TEXT = [
        'installed_not_live_verified' => 'Installed · live delivery not verified',
        'unavailable' => 'Not published',
        'unknown' => 'Not reported',
        'locally_cleared' => 'Cleared locally',
        'awaiting_reanalysis_after_site_change' => 'Awaiting re-analysis after site change',
        'temporarily_unavailable' => 'Temporarily unavailable',
        'missing_plan' => 'No installed plan',
        'receipt_mismatch_or_local_plan' => 'Receipt mismatch or local plan',
        'revision_mismatch' => 'Revision mismatch',
        'record_not_allowed' => 'Installed plan not permitted',
        'expired' => 'Expired',
    ];

    /**
     * Customer label for CSS or JS delivery: [Ready|Awaiting analysis|Analysis in progress|Disabled|Paused|Verification pending, note].
     * "Ready" requires delivery evidence (an observed emission on the homepage); an installed plan alone
     * is only "Verification pending". CSS has no public delivery evidence here, so it never reports Ready.
     */
    private static function delivery_customer_status($kind, $s, $config, $report)
    {
        if (!empty($s['paused'])) return [__('Paused', 'rabbitloader'), ''];
        if (!is_array($config)) return [__('Verification pending', 'rabbitloader'), __('Optimization settings not synced yet', 'rabbitloader')];
        $features = $kind === 'js' ? RL6_Optimization_Delivery::JS_FEATURES : array_values(array_diff(RL6_Optimization_Delivery::FEATURES, RL6_Optimization_Delivery::JS_FEATURES));
        $enabled = array_values(array_filter($features, function ($f) use ($config) { return !empty($config['desired'][$f]); }));
        if (!$enabled) return [__('Disabled', 'rabbitloader'), ''];
        $b = is_array($report) ? ($report['bundles'][$kind] ?? null) : null;
        $state = is_array($b) ? (string) ($b['state'] ?? 'unknown') : 'unknown';
        if ($state === 'installed_not_live_verified') {
            if ($kind === 'js') {
                foreach ($enabled as $f) {
                    if (RL6_Optimization_Delivery::js_status_label($f) === 'Applied (last observed)') return [__('Ready', 'rabbitloader'), __('Delivery observed on the homepage', 'rabbitloader')];
                }
            }
            return [__('Verification pending', 'rabbitloader'), __('Plan installed; delivery not yet observed', 'rabbitloader')];
        }
        if (in_array($state, ['receipt_mismatch_or_local_plan', 'record_not_allowed'], true)) {
            return [__('Verification pending', 'rabbitloader'), ''];
        }
        // No usable plan yet. A fresh-analysis request that the poller has already
        // picked up (polled, not complete) is in progress; otherwise it is waiting.
        $polling = false;
        foreach ((array) (is_array($report) ? ($report['document_drift'] ?? []) : []) as $row) {
            if (is_array($row) && empty($row['complete']) && (int) ($row['polled_at'] ?? 0) > 0) { $polling = true; break; }
        }
        $note = $state === 'awaiting_reanalysis_after_site_change' ? __('Site code change detected', 'rabbitloader') : '';
        return [$polling ? __('Analysis in progress', 'rabbitloader') : __('Awaiting analysis', 'rabbitloader'), $note];
    }

    /** Customer label for browser caching, from the status flag and the last probe result. */
    private static function browser_cache_customer_status($s, $diagnostic)
    {
        if (!array_key_exists('browser_cache', $s)) return [__('Disabled', 'rabbitloader'), __('Not available for this site', 'rabbitloader')];
        if (empty($s['browser_cache'])) return [__('Disabled', 'rabbitloader'), ''];
        if (!empty($s['paused'])) return [__('Paused', 'rabbitloader'), ''];
        $status = is_array($diagnostic) ? $diagnostic['status'] : null;
        if ($status === 'verified') return [__('Ready', 'rabbitloader'), wp_date('M j, Y H:i', $diagnostic['checked_at'])];
        if ($status === null || in_array($status, ['pending_probe', 'status_unverified', 'probe_failed'], true)) return [__('Verification pending', 'rabbitloader'), ''];
        // disabled, unsupported_server, foreign_rules, host_managed, uploads_unavailable, excluded_or_unsupported
        return [__('Disabled', 'rabbitloader'), $status === 'disabled' ? '' : __('Existing host policy kept', 'rabbitloader')];
    }

    /**
     * Right column under Current plan: concise, structured diagnostics with expandable detail.
     * Read only. Copy text excludes tokens, connection hashes and account identifiers.
     */
    private static function render_technical_details($s, $n)
    {
        $ok = !self::token_invalid();
        $hb = class_exists('RL6_Heartbeat') ? RL6_Heartbeat::last() : null;
        $hb_text = $hb
            ? sprintf($hb['ok'] ? __('Heartbeat OK %s ago', 'rabbitloader') : __('Heartbeat failed %s ago', 'rabbitloader'), human_time_diff($hb['ts']))
            : __('No heartbeat yet', 'rabbitloader');
        $policy_rev = class_exists('RL6_Optimization_Policy') ? RL6_Optimization_Policy::remote_revision() : null;
        $config = class_exists('RL6_Optimization_Delivery') ? RL6_Optimization_Delivery::config() : null;
        $report = null;
        if (class_exists('RL6_Optimization_Delivery')) {
            try { $report = RL6_Optimization_Delivery::sync_report($s, true); } catch (\Throwable $e) { $report = null; }
        }
        $diagnostic = self::browser_cache_diagnostic();
        $cache_available = array_key_exists('browser_cache', $s);
        $cache_text = !$cache_available ? __('Not available for this site', 'rabbitloader') : (empty($s['browser_cache']) ? __('Off', 'rabbitloader') . ' · ' . self::browser_cache_text($diagnostic) : self::browser_cache_text($diagnostic));
        $static_counts = null;
        if (class_exists('RL6_Static_CDN') && !empty($s['static_cdn_base'])) {
            $static_counts = RL6_Static_CDN::receipt_summary($s, '/');
        }
        $static_text = $static_counts === null
            ? __('Not configured', 'rabbitloader')
            : sprintf('%d JS · %d CSS · %d generated JS', (int) $static_counts['original'], (int) $static_counts['css'], (int) ($static_counts['minify'] + $static_counts['combine']));

        $bundle_value = function ($kind) use ($report) {
            $b = is_array($report) ? ($report['bundles'][$kind] ?? null) : null;
            if (!is_array($b)) return [__('Not reported', 'rabbitloader'), ''];
            $rev = is_int($b['published_revision'] ?? null) ? 'r' . $b['published_revision'] : '—';
            if (is_int($b['receipt_revision'] ?? null) && ($b['receipt_revision'] !== ($b['published_revision'] ?? null))) $rev .= ' · receipt r' . $b['receipt_revision'];
            $state = (string) ($b['state'] ?? 'unknown');
            return [$rev, self::BUNDLE_STATE_TEXT[$state] ?? str_replace('_', ' ', $state)];
        };
        $css = $bundle_value('css');
        $js = $bundle_value('js');
        $css_status = self::delivery_customer_status('css', $s, $config, $report);
        $js_status = self::delivery_customer_status('js', $s, $config, $report);
        $cache_status = self::browser_cache_customer_status($s, $diagnostic);

        // Customer-facing summary. [label, value, note, data-rl6-num key]
        $rows = [
            [__('Plugin version', 'rabbitloader'), RL6_VERSION, '', ''],
            [__('Connection', 'rabbitloader'), $ok ? __('Verified', 'rabbitloader') : __('Disconnected', 'rabbitloader'), $ok ? '' : __('Reconnect to keep optimizing', 'rabbitloader'), ''],
            [__('CSS optimization', 'rabbitloader'), $css_status[0], $css_status[1], ''],
            [__('JavaScript optimization', 'rabbitloader'), $js_status[0], $js_status[1], ''],
            [__('Browser caching', 'rabbitloader'), $cache_status[0], $cache_status[1], ''],
            [__('Last sync', 'rabbitloader'), $n['last_synced'], '', 'last_synced'],
        ];
        // Internal values, shown only inside Advanced diagnostics.
        $internal = [
            [__('Policy revision', 'rabbitloader'), $policy_rev === null ? __('Not synced', 'rabbitloader') : 'r' . $policy_rev],
            [__('Delivery config revision', 'rabbitloader'), is_array($config) ? 'r' . (int) $config['revision'] : __('Not available', 'rabbitloader')],
            [__('CSS bundle revision', 'rabbitloader'), $css[0] . ($css[1] !== '' ? ' · ' . $css[1] : '')],
            [__('JS bundle revision', 'rabbitloader'), $js[0] . ($js[1] !== '' ? ' · ' . $js[1] : '')],
            [__('Heartbeat', 'rabbitloader'), $hb_text],
            [__('Static CDN receipts', 'rabbitloader'), $static_text . ($static_counts === null ? '' : ' (homepage · verified receipts, not confirmed delivery)')],
        ];

        $copy = [
            'RabbitLoader diagnostics',
            'Generated: ' . wp_date('Y-m-d H:i:s T'),
            'Site: ' . (string) wp_parse_url(home_url(), PHP_URL_HOST),
            'WordPress: ' . get_bloginfo('version') . ' · PHP: ' . PHP_VERSION,
            'Optimization: ' . (empty($s['paused']) ? 'active' : 'paused'),
        ];
        foreach ($rows as $r) {
            $copy[] = $r[0] . ': ' . $r[1] . ($r[2] !== '' ? ' (' . $r[2] . ')' : '');
        }
        $copy[] = '';
        $copy[] = '[Revisions and connection]';
        foreach ($internal as $r) {
            $copy[] = $r[0] . ': ' . $r[1];
        }

        echo '<section class="rl6-card rl6-pane rl6-tech" aria-labelledby="rl6-h-tech">';
        echo '<div class="rl6-head"><h2 id="rl6-h-tech" class="rl6-h2">' . esc_html__('Technical details', 'rabbitloader') . '</h2></div>';
        echo '<dl class="rl6-tech__list">';
        foreach ($rows as $r) {
            echo '<div class="rl6-tech__row"><dt>' . esc_html($r[0]) . '</dt><dd><span' . ($r[3] !== '' ? ' data-rl6-num="' . esc_attr($r[3]) . '"' : '') . '>' . esc_html($r[1]) . '</span>';
            if ($r[2] !== '') echo '<small>' . esc_html($r[2]) . '</small>';
            echo '</dd></div>';
        }
        echo '</dl>';

        // ---- advanced details: every per-page diagnostic previously shown in Optimization controls.
        echo '<details class="rl6-tech__more"><summary>' . esc_html__('Advanced diagnostics', 'rabbitloader') . '</summary><div class="rl6-tech__body">';

        echo '<h3>' . esc_html__('Revisions and connection', 'rabbitloader') . '</h3><ul class="rl6-tech__lines">';
        foreach ($internal as $r) echo '<li>' . esc_html($r[0] . ': ' . $r[1]) . '</li>';
        echo '</ul>';

        echo '<h3>' . esc_html__('Optimization bundles', 'rabbitloader') . '</h3>';
        $copy[] = '';
        $copy[] = '[Optimization bundles]';
        if (is_array($report)) {
            $lines = [
                'Page cache status verified: ' . (!empty($report['verified_status']) ? 'yes' : 'no'),
            ];
            foreach (['css' => 'CSS', 'js' => 'JS'] as $kind => $label) {
                $b = $report['bundles'][$kind] ?? null;
                if (!is_array($b)) continue;
                $exp = is_int($b['expires_at'] ?? null) ? wp_date('M j, Y H:i', $b['expires_at']) : '—';
                $lines[] = $label . ' · state ' . str_replace('_', ' ', (string) ($b['state'] ?? 'unknown'))
                    . ' · published ' . (is_int($b['published_revision'] ?? null) ? 'r' . $b['published_revision'] : '—')
                    . ' · receipt ' . (is_int($b['receipt_revision'] ?? null) ? 'r' . $b['receipt_revision'] : '—')
                    . ' (' . str_replace('_', ' ', (string) ($b['receipt_state'] ?? 'none')) . ')'
                    . ' · plan ' . (!empty($b['plan_present']) ? 'present' : 'absent')
                    . ' · receipt matches ' . (!empty($b['receipt_matches']) ? 'yes' : 'no')
                    . ' · record allowed ' . (!empty($b['allowed_record']) ? 'yes' : 'no')
                    . ' · expires ' . $exp;
                $pages = array_map('strval', (array) ($b['pages'] ?? []));
                if ($pages) $lines[] = $label . ' plan pages: ' . implode(', ', array_slice($pages, 0, 20)) . (count($pages) > 20 ? ' …' : '');
            }
            $drift = (array) ($report['document_drift'] ?? []);
            if ($drift) {
                $complete = 0;
                foreach ($drift as $d) { if (is_array($d) && !empty($d['complete'])) $complete++; }
                $lines[] = sprintf('Document change observations: %d page(s), %d complete', count($drift), $complete);
            }
            if (is_array($config)) {
                $on = array_keys(array_filter((array) $config['desired']));
                $lines[] = 'Requested delivery features: ' . ($on ? implode(', ', $on) : 'none');
            }
            echo '<ul class="rl6-tech__lines">';
            foreach ($lines as $line) { echo '<li>' . esc_html($line) . '</li>'; $copy[] = $line; }
            echo '</ul>';
        } else {
            echo '<p class="rl6-label">' . esc_html__('Bundle report unavailable.', 'rabbitloader') . '</p>';
            $copy[] = 'Bundle report unavailable.';
        }

        echo '<h3>' . esc_html__('Cache policies', 'rabbitloader') . '</h3><ul class="rl6-tech__lines">';
        $copy[] = '';
        $copy[] = '[Cache policies]';
        $cache_lines = ['Browser caching (generated CSS/JS): ' . $cache_text];
        if ($cache_available) $cache_lines[] = 'Existing host policy is preserved if automatic configuration cannot be verified. Reload to see the latest probe.';
        if (class_exists('RL6_CSS_Delivery') && method_exists('RL6_CSS_Delivery', 'retention_status')) {
            $ret = RL6_CSS_Delivery::retention_status();
            $cache_lines[] = 'Generated asset retention: ' . str_replace('_', ' ', (string) $ret['policy']) . ' · ' . str_replace('_', ' ', (string) $ret['state'])
                . ($ret['files'] !== null ? ' · ' . (int) $ret['files'] . ' / ' . (int) $ret['limit'] . ' files, ' . size_format((int) $ret['bytes'], 1) : '');
        }
        foreach ($cache_lines as $line) { echo '<li>' . esc_html($line) . '</li>'; $copy[] = $line; }
        echo '</ul>';

        echo '<h3>' . esc_html__('Static asset CDN', 'rabbitloader') . '</h3><ul class="rl6-tech__lines">';
        $copy[] = '';
        $copy[] = '[Static asset CDN]';
        $cdn_lines = [];
        if ($static_counts !== null) {
            $cdn_lines[] = 'Static CDN homepage receipts: ' . (int) $static_counts['original'] . ' original JS, ' . (int) $static_counts['css'] . ' CSS, ' . (int) ($static_counts['minify'] + $static_counts['combine']) . ' generated JS (verified, not necessarily delivered).';
        }
        if (class_exists('RL6_Static_CDN') && class_exists('RL6_Analysis')) {
            $diag = get_option(RL6_Analysis::DIAGNOSTICS, []);
            if (is_array($diag) && ($diag['did'] ?? null) === RL6_Settings::did()) {
                foreach ((array) ($diag['rows'] ?? []) as $path => $row) {
                    $reason = $row['static_cdn'] ?? '';
                    if (!is_string($reason) || !preg_match('/^[a-z0-9_]{1,80}$/D', $reason)) continue;
                    $cdn_lines[] = 'Static asset CDN · ' . $path . ' · ' . str_replace('_', ' ', $reason) . ' · ' . wp_date('M j, Y H:i', (int) ($diag['updated_at'] ?? 0));
                    $d = $row['static_cdn_details'] ?? null;
                    if (is_array($d)) $cdn_lines[] = 'CSS CDN · ' . (!empty($d['css_enabled']) ? 'enabled' : 'disabled or denied') . ' · ' . (int) ($d['css_report'] ?? 0) . ' reported, ' . (int) ($d['css_local'] ?? 0) . ' local matches, ' . (int) ($d['css_due'] ?? 0) . ' due, ' . (int) ($d['css_attempted'] ?? 0) . ' attempted, ' . (int) ($d['css_published'] ?? 0) . ' published, ' . (int) ($d['css_cooldown'] ?? 0) . ' cooling down · ' . str_replace('_', ' ', (string) ($d['css_last_result'] ?? ''));
                }
            }
        }
        if (!$cdn_lines) $cdn_lines[] = 'No static asset CDN observations yet.';
        foreach ($cdn_lines as $line) { echo '<li>' . esc_html($line) . '</li>'; $copy[] = $line; }
        echo '</ul>';
        echo '</div></details>';

        echo '<p class="rl6-label rl6-tech__note">' . esc_html__('Receipts and installed plans confirm storage only; they are not proof of live delivery.', 'rabbitloader') . '</p>';
        echo '<div class="rl6-tech__actions"><button type="button" class="rl6-btn rl6-btn--outline" data-rl6-copy-diag hidden>' . esc_html__('Copy diagnostics', 'rabbitloader') . '</button><span id="rl6-diag-msg" class="rl6-status-msg" role="status" aria-live="polite"></span></div>';
        echo '<textarea id="rl6-diag-text" class="rl6-diag-text" readonly hidden aria-hidden="true" tabindex="-1">' . esc_textarea(implode("\n", $copy)) . '</textarea>';
        echo '</section>';
    }

    /** Website identity and sync state in the shared header. */
    private static function render_header_identity()
    {
        $c = RL6_Settings::conn();
        $domain = !empty($c['domain']) ? (string) $c['domain'] : (string) wp_parse_url(home_url(), PHP_URL_HOST);
        $ok = !self::token_invalid();
        $last = get_option(RL6_Sync::LAST_RUN);
        $ts = is_array($last) && !empty($last['ts']) ? (int) $last['ts'] : 0;
        $last_synced = $ts ? sprintf(__('%s ago', 'rabbitloader'), human_time_diff($ts)) : __('never', 'rabbitloader');
        echo '<div class="rl6-site__info rl6-header-identity">';
        echo '<p class="rl6-site__domain">' . esc_html($domain) . '</p>';
        $bits = [
            '<span class="rl6-dot rl6-dot--' . ($ok ? 'ok' : 'danger') . '" aria-hidden="true"></span>' . ($ok ? esc_html__('Connected', 'rabbitloader') : esc_html__('Connection expired', 'rabbitloader')),
            esc_html__('Synced', 'rabbitloader') . ' <span data-rl6-num="last_synced">' . esc_html($last_synced) . '</span>',
        ];
        $paused = RL6_Status::paused();
        $bits[] = '<span class="rl6-run-state rl6-run-state--' . ($paused ? 'paused' : 'active') . '">' . ($paused ? esc_html__('Optimization paused', 'rabbitloader') : esc_html__('Optimization active', 'rabbitloader')) . '</span>';
        echo '<p class="rl6-site__status">' . implode(' <span class="rl6-sep" aria-hidden="true">·</span> ', $bits) . '</p>';
        echo '<p id="rl6-sync-progress" class="rl6-status-msg" aria-live="polite"></p></div>';
    }

    private static function render_header_actions()
    {
        echo '<div class="rl6-site__actions">';
        printf(
            '<a class="rl6-btn rl6-btn--outline" href="%s" target="_blank" rel="noopener">%s%s<span class="screen-reader-text"> %s</span></a>',
            esc_url(self::dash_url()),
            esc_html__('Open dashboard', 'rabbitloader'),
            self::icon('external', 14),
            esc_html__('(opens in a new tab)', 'rabbitloader')
        );
        // Plain form post without JS (admin-post rl6_sync_now); sync.js turns it into the live AJAX loop.
        printf(
            '<form method="post" action="%s" id="rl6-sync-form" class="rl6-inline"><input type="hidden" name="action" value="rl6_sync_now">%s<button type="submit" class="rl6-btn rl6-btn--primary" id="rl6-sync-all">%s<span class="rl6-btn__label">%s</span></button></form>',
            esc_url(admin_url('admin-post.php')),
            wp_nonce_field('rl6_sync_now', '_wpnonce', true, false),
            self::icon('refresh', 15),
            esc_html__('Sync now', 'rabbitloader')
        );
        echo '</div>';
    }

    /** Section 3: one entry per problem, most serious first. */
    private static function alerts($s)
    {
        $reasons = (array) ($s['reasons'] ?? []);
        $state = isset($s['account_state']) ? (string) $s['account_state'] : '';
        $out = [];

        if (in_array('token_invalid', $reasons, true)) {
            $out[] = [
                'level' => 'danger',
                'title' => __('The connection has expired.', 'rabbitloader'),
                'text' => __('Reconnect to keep images optimized.', 'rabbitloader'),
                'connect' => __('Reconnect', 'rabbitloader'),
            ];
        }
        if ($state === 'suspended' || in_array('account_suspended', $reasons, true)) {
            $out[] = [
                'level' => 'danger',
                'title' => __('Your account is suspended.', 'rabbitloader'),
                'text' => __('Images are served from your own server.', 'rabbitloader'),
                'label' => __('Open dashboard', 'rabbitloader'),
                'href' => self::dash_url(),
                'new_tab' => true,
            ];
        }
        if (in_array('pageview_limit', $reasons, true) || in_array('quota_exhausted', $reasons, true)) {
            $reset = self::period_reset($s);
            $out[] = [
                'level' => 'warning',
                'title' => __('You\'ve used all pageviews for this month.', 'rabbitloader'),
                'text' => $reset !== ''
                    ? sprintf(__('Optimization is paused until it resets on %s.', 'rabbitloader'), $reset)
                    : __('Optimization is paused until it resets.', 'rabbitloader'),
                'label' => __('Upgrade', 'rabbitloader'),
                'href' => self::billing_url(),
                'new_tab' => true,
            ];
        }
        $img = in_array('image_limit', $reasons, true);
        $sto = in_array('storage_limit', $reasons, true);
        if ($img || $sto) {
            $out[] = [
                'level' => 'warning',
				'title' => $img
					? __('Image limit reached. Existing optimized images stay on the CDN; new images stay on your server. Upgrade to optimize more.', 'rabbitloader')
					: __('Storage limit reached.', 'rabbitloader'),
				'text' => $img ? '' : __('New images stay on your server until you upgrade.', 'rabbitloader'),
                'label' => __('Upgrade', 'rabbitloader'),
                'href' => self::billing_url(),
                'new_tab' => true,
            ];
        }
        $failed = RL6_Activity::failed_24h();
        if ($failed > 0) {
            $out[] = [
                'level' => 'warning',
                'title' => sprintf(_n('%s image failed to upload.', '%s images failed to upload.', $failed, 'rabbitloader'), number_format_i18n($failed)),
                'text' => __('In the last 24 hours.', 'rabbitloader'),
                'label' => __('Image summary', 'rabbitloader'),
                'href' => self::tab_url('overview') . '#rl6-image-summary',
            ];
        }
        return $out;
    }

    private static function render_alerts(array $alerts)
    {
        if (empty($alerts)) {
            return;
        }
        echo '<div class="rl6-alerts">';
        foreach ($alerts as $a) {
            $danger = $a['level'] === 'danger';
            printf(
                '<div class="rl6-alert rl6-alert--%s" role="%s">%s<p class="rl6-alert__msg"><strong>%s</strong>%s</p>',
                $danger ? 'danger' : 'warning',
                $danger ? 'alert' : 'status',
                self::icon('warning', 20),
                esc_html($a['title']),
                !empty($a['text']) ? ' ' . esc_html($a['text']) : ''
            );
            if (!empty($a['connect'])) {
                self::connect_button($a['connect'], 'rl6-btn rl6-btn--alert');
            } else {
                printf(
                    '<a class="rl6-btn rl6-btn--alert" href="%s"%s>%s</a>',
                    esc_url($a['href']),
                    !empty($a['new_tab']) ? ' target="_blank" rel="noopener"' : '',
                    esc_html($a['label'])
                );
            }
            echo '</div>';
        }
        echo '</div>';
    }

    /**
     * Billing period end for "resets on".
     * TODO: /v2/plugin/status has no billing-period end date yet; `period_end` is a guess at
     * its name. Returns '' until rl-api sends it.
     */
    private static function period_reset($s)
    {
        if (!empty($s['period_end']) && ($t = strtotime((string) $s['period_end']))) {
            return wp_date(get_option('date_format'), $t);
        }
        return '';
    }

    /** Numbers for the stat tiles and status line. Also returned by the sync AJAX step for live updates. */
    public static function overview_numbers()
    {
        $optimized = 0;
        $progress = 0;
        foreach (RL6_Pages::rows(RL6_Pages::MAX_PAGES) as $r) {
            if ($r['found'] === 0) {
                continue;
            }
            if ($r['on'] >= $r['found']) {
                $optimized++;
            } else {
                $progress++;
            }
        }
        $s = RL6_Status::get();
        $last = get_option(RL6_Sync::LAST_RUN);
        $ts = is_array($last) && !empty($last['ts']) ? (int) $last['ts'] : 0;

        return [
            'optimized' => number_format_i18n($optimized),
            'progress' => number_format_i18n($progress),
            'cdn' => number_format_i18n(count(RL6_Sync::uploaded_set())),
            'pageviews' => isset($s['pageviews_used']) && is_numeric($s['pageviews_used']) ? number_format_i18n((float) $s['pageviews_used']) : '—',
            'last_synced' => $ts ? sprintf(__('%s ago', 'rabbitloader'), human_time_diff($ts)) : __('never', 'rabbitloader'),
        ];
    }

    /** Section 4: four tiles, icon + big number + one label, each a link. */
    private static function render_stats($n)
    {
        $tiles = [
            ['optimized', 'page_ok', __('Pages optimized', 'rabbitloader'), self::tab_url('pages', ['filter' => 'optimized']), false],
            ['progress', 'progress', __('In progress', 'rabbitloader'), self::tab_url('pages', ['filter' => 'progress']), false],
            ['cdn', 'image', __('Images on the CDN', 'rabbitloader'), self::tab_url('overview') . '#rl6-image-summary', false],
            ['pageviews', 'eye', __('Pageviews this month', 'rabbitloader'), self::usage_url(), true],
        ];
        echo '<section class="rl6-stats" aria-label="' . esc_attr__('Summary', 'rabbitloader') . '">';
        foreach ($tiles as $t) {
            printf(
                '<a class="rl6-card rl6-stat" href="%s"%s><span class="rl6-ic">%s</span><span class="rl6-stat__num" data-rl6-num="%s">%s</span><span class="rl6-stat__label">%s</span></a>',
                esc_url($t[3]),
                $t[4] ? ' target="_blank" rel="noopener"' : '',
                self::icon($t[1]),
                esc_attr($t[0]),
                esc_html($n[$t[0]]),
                esc_html($t[2])
            );
        }
        echo '</section>';
    }

    /** Site-wide controls, row-major in a three-column grid: key => display name. */
    const SITE_CONTROLS = [
        'defer_js' => 'Defer JavaScript',
        'js_combine' => 'Combine JavaScript',
        'css_combine' => 'Combine CSS',
        'js_delay' => 'Delay JavaScript',
        'js_preload' => 'Preload JavaScript',
        'critical_css' => 'Critical CSS',
        'js_async' => 'Async JavaScript',
        'browser_cache' => 'Browser caching',
        'async_css' => 'Async CSS',
    ];

    /** Section 5: Site-wide Optimization Controls. Compact name + info tooltip + existing AJAX switch. */
    private static function render_opt_grid($status)
    {
        $delivery=RL6_Optimization_Delivery::config();
        $available=is_array($delivery);
        $mapping=['defer_js'=>'js_defer','js_delay'=>'js_delay','js_combine'=>'js_combine','js_async'=>'js_async','js_preload'=>'js_preload','css_combine'=>'css_combine','critical_css'=>'critical_css','async_css'=>'async_css'];
        $paused=!empty($status['paused']);
        // Availability unchanged: browser caching only when the status endpoint reports it.
        $cache_available=array_key_exists('browser_cache',$status);
        $diagnostic=$cache_available?self::browser_cache_diagnostic():null;
        $cells=[];$active=0;$total=0;
        foreach(self::SITE_CONTROLS as $key=>$label){
            $name=__($label,'rabbitloader');
            if($key==='browser_cache'){
                $usable=$cache_available;$on=$usable&&!empty($status['browser_cache']);
                $desc=__(self::OPT_CARDS[$key][1],'rabbitloader');
                $state_label=__('Verification','rabbitloader');
                $state=$usable?self::browser_cache_text($diagnostic):__('Not available for this site.','rabbitloader');
                $dynamic=null; // Verification only changes after a probe; keep the measured text.
            }else{
                $usable=$available;$on=$usable&&!empty($delivery['desired'][$mapping[$key]]);
                $desc=__(self::OPT_CARDS[$key][1],'rabbitloader');
                $js=in_array($mapping[$key],RL6_Optimization_Delivery::JS_FEATURES,true);
                $state_label=__('Homepage delivery','rabbitloader');
                $label_now=RL6_Optimization_Delivery::js_status_label($mapping[$key]);
                if(!$usable)$state=__('Configuration not available yet','rabbitloader');
                elseif($label_now!==null)$state=$label_now;
                else $state=$on?__('Requested on · confirmed per page after analysis','rabbitloader'):__('Off','rabbitloader');
                $dynamic=[$js?__('Pending analysis','rabbitloader'):__('Requested on · confirmed per page after analysis','rabbitloader'),__('Off','rabbitloader')];
            }
            if($usable){$total++;if($on)$active++;}
            $cells[$key]=[$name,$desc,$state_label,$state,$usable,$on,$dynamic];
        }

        echo '<section class="rl6-card rl6-opts rl6-ctls" aria-labelledby="rl6-h-opts">';
        printf(
            '<div class="rl6-head"><h2 id="rl6-h-opts" class="rl6-h2">%s</h2><p class="rl6-label rl6-ctls__count"><span data-rl6-active>%s</span> %s <span data-rl6-total>%s</span> %s</p></div>',
            esc_html__('Site-wide Optimization Controls', 'rabbitloader'),
            esc_html(number_format_i18n($active)),
            esc_html__('of', 'rabbitloader'),
            esc_html(number_format_i18n($total)),
            esc_html__('enabled', 'rabbitloader')
        );

        echo '<div class="rl6-ctl-grid">';
        foreach ($cells as $key => $c) {
            list($name,$desc,$state_label,$state,$usable,$on,$dynamic)=$c;
            $id='rl6-ctl-'.$key;
            printf('<div class="rl6-ctl%s%s" data-rl6-opt="%s">', $on ? ' is-on' : '', $usable ? '' : ' is-unavailable', esc_attr($key));
            printf('<span class="rl6-ctl__name" id="%s-name">%s</span>', esc_attr($id), esc_html($name));
            printf(
                '<button type="button" class="rl6-tip" aria-label="%s" aria-describedby="%s-tip"><span aria-hidden="true">i</span></button>',
                esc_attr(sprintf(__('About %s', 'rabbitloader'), $name)),
                esc_attr($id)
            );
            printf(
                '<span class="rl6-tip__text" role="tooltip" id="%s-tip"><span class="rl6-tip__desc">%s</span><span class="rl6-tip__state">%s: <span data-rl6-state%s>%s</span></span></span>',
                esc_attr($id),
                esc_html($desc),
                esc_html($state_label),
                $dynamic ? ' data-initial="' . ($on ? '1' : '0') . '" data-on="' . esc_attr($dynamic[0]) . '" data-off="' . esc_attr($dynamic[1]) . '"' : '',
                esc_html($state)
            );
            printf(
                '<button type="button" class="rl6-sw" role="switch" aria-checked="%s" aria-label="%s" data-key="%s"%s><span class="rl6-sw__knob" aria-hidden="true"></span></button>',
                $on ? 'true' : 'false',
                esc_attr($name),
                esc_attr($key),
                $usable ? '' : ' disabled'
            );
            echo '</div>';
        }
        echo '</div>';

        if ($cache_available) {
            echo '<div class="rl6-ctl-footer"><p class="rl6-label"><strong>' . esc_html__('Browser caching', 'rabbitloader') . ':</strong> ' . esc_html(self::browser_cache_text($diagnostic)) . '</p>';
            if (!empty($status['browser_cache']) && !$paused) self::action_button('rl6_browser_cache_probe', __('Check browser caching', 'rabbitloader'), 'rl6-btn rl6-btn--outline');
            echo '</div>';
        }
        echo '<p class="rl6-status-msg" id="rl6-opt-msg" aria-live="polite">'.($available?'':esc_html__('Optimization configuration is not available yet. Refresh after RabbitLoader reconnects.', 'rabbitloader')).'</p>';
        echo '</section>';
    }

    /** Homepage pinned first, then the four most recently seen pages with images. */
    private static function preview_pages()
    {
        $home = null;
        $others = [];
        foreach (RL6_Pages::rows(RL6_Pages::MAX_PAGES) as $r) {
            if ($r['home']) {
                $home = $home ? $home : $r;
            } else {
                $others[] = $r;
            }
        }
        // The homepage scan (warm_home) is the most complete count when it has run.
        list($h_on, $h_found) = RL6_Sync::home_progress();
        if ($h_found > 0) {
            $home = ['path' => '/', 'home' => true, 'found' => $h_found, 'on' => $h_on];
        }
        usort($others, function ($a, $b) {
            return $b['seen'] <=> $a['seen'];
        });
        $out = [$home ?: ['path'=>'/', 'home'=>true, 'found'=>0, 'on'=>0]];
        return array_merge($out, array_slice($others, 0, 3));
    }

    /** Section 6, left. */
    private static function render_pages_preview()
    {
        $rows = self::preview_pages();
        echo '<section class="rl6-card rl6-pane" aria-labelledby="rl6-h-pages">';
        printf(
            '<div class="rl6-head rl6-head--center"><h2 id="rl6-h-pages" class="rl6-h2">%s</h2><a class="rl6-btn rl6-btn--primary rl6-view-all" href="%s">%s</a></div>',
            esc_html__('Pages', 'rabbitloader'),
            esc_url(self::tab_url('pages')),
            esc_html__('View all pages →', 'rabbitloader')
        );
        self::render_page_table($rows, false);
        echo '</section>';
    }

    private static function render_image_summary($s, $n)
    {
        echo '<section id="rl6-image-summary" class="rl6-card rl6-pane"><h2 class="rl6-h2">Image optimization</h2><div class="rl6-image-summary">';
        $items = [
            ['Image records / quota used', isset($s['images_used']) ? number_format_i18n($s['images_used']) : '—', ''],
            ['Confirmed on CDN', $n['cdn'], 'cdn'],
            ['Queued image paths', number_format_i18n(count((array)get_option(RL6_Sync::QUEUE, []))), ''],
            ['Failed uploads (24h)', number_format_i18n(RL6_Activity::failed_24h()), ''],
            ['CDN storage used', isset($s['bytes_used']) ? size_format($s['bytes_used'], 1) : '—', ''],
        ];
        foreach ($items as $item) echo '<div><span class="rl6-label">'.esc_html($item[0]).'</span><strong'.($item[2] ? ' data-rl6-num="'.esc_attr($item[2]).'"' : '').'>'.esc_html($item[1]).'</strong></div>';
        echo '</div><p class="rl6-label">Queue and failure counts are local observations; quota records are reported by the backend.</p></section>';
    }

    private static function page_categories()
    {
        return [
            ['key'=>'img','label'=>'Images','icon'=>'image','items'=>[
                ['Image CDN','toggle',['image_cdn']],['Modern formats','toggle',['image_optimization']],['Smart lazy loading','toggle',['lazy_loading']],['Image dimensions','toggle',['image_dimensions']],['Critical images','toggle',['image_preload']],['Background images','fixed',[],'Skipped'],
            ]],
            ['key'=>'css','label'=>'CSS','icon'=>'code','items'=>[
                ['Minify CSS','toggle',['css_minify']],['Combine CSS','toggle',['css_combine']],['Critical CSS','toggle',['critical_css']],['Asynchronous CSS','toggle',['async_css']],['Reduce unused CSS','planned',[]],
            ]],
            ['key'=>'js','label'=>'JavaScript','icon'=>'code_square','items'=>[
                ['Minify JavaScript','toggle',['js_minify']],['Combine JavaScript','toggle',['js_combine']],['Defer JavaScript','toggle',['js_defer']],['Delay JavaScript','toggle',['js_delay']],['Async JavaScript','toggle',['js_async']],['Preload JavaScript','toggle',['js_preload']],
            ]],
            ['key'=>'fonts','label'=>'Fonts','icon'=>'type','items'=>[
                ['Optimize Google Fonts','toggle',['font_optimization']],['Preload critical fonts','planned',[]],['Host fonts locally','planned',[]],
            ]],
            ['key'=>'html','label'=>'HTML','icon'=>'document','items'=>[
                ['Minify HTML','toggle',['html_minify']],['Resource connections','fixed',[],'Auto'],['Secure resource URLs','fixed',[],'Auto'],
            ]],
            ['key'=>'cache','label'=>'Caching','icon'=>'database','items'=>[
                ['Page caching','fixed',[],'Experimental'],['Browser caching','fixed',[],'Limited'],['Edge caching','planned',[]],['Cache warmup','planned',[]],
            ]],
        ];
    }

    private static function render_page_table(array $rows, $full = true)
    {
        $prefs=RL6_Settings::prefs();$scores=RL6_Performance::results();$categories=self::page_categories();$paused=RL6_Status::paused();$policy=RL6_Optimization_Policy::policy();
        echo '<div class="rl6-table-wrap"><table class="rl6-pages-table rl6-page-policy-table"><thead><tr><th>Page URL</th><th>Images<br>on CDN</th>';
        if($full)echo '<th>Mobile<br>Before / After</th><th>Desktop<br>Before / After</th>';
        foreach($categories as $category)echo '<th>'.esc_html($category['label']).'</th>';
        if($full)echo '<th>PageSpeed</th>';
        echo '<th>Actions</th></tr></thead><tbody>';
        foreach($rows as $r){
            $path=$r['path'];$j=$scores[$path]??[];$excluded=RL6_Frontend::page_excluded($path);$states=[];
            foreach($categories as $category){
                $toggleStates=[];$features=[];$editable=false;
                foreach($category['items'] as $item)if($item[1]==='toggle')foreach($item[2] as $feature){$state=RL6_Optimization_Policy::page_feature_state($feature,$path,$prefs,$excluded,$paused);$toggleStates[]=$state;$features[]=$feature;$editable=$editable||$state['editable'];}
                $enabled=false;$known=false;foreach($toggleStates as $state){if($state['enabled']){$enabled=true;$known=true;break;}if($state['state']!=='unavailable')$known=true;}
                $states[$category['key']]=['enabled'=>$enabled,'known'=>$known,'editable'=>$editable,'features'=>$features,'denied'=>$features&&!array_diff($features,$policy['paths'][$path]??[])];
            }
            echo '<tr class="rl6-page-row'.($excluded?' is-excluded':'').'" data-page="'.esc_attr($path).'"><td class="rl6-page-url"><a href="'.esc_url(home_url($path)).'" target="_blank" rel="noopener"><strong>'.esc_html($path).' ↗</strong><small>'.esc_html(wp_parse_url(home_url(),PHP_URL_HOST)).($excluded?' · Excluded':'').'</small></a></td><td>'.esc_html($r['on'].' / '.$r['found']).'</td>';
            if($full)foreach(['mobile','desktop'] as $device)echo '<td>'.esc_html(($j['scores']['before_'.$device]['score']??'—').' / '.($j['scores']['after_'.$device]['score']??'—')).'</td>';
            foreach($categories as $category){$state=$states[$category['key']];$mark=$state['known']?($state['enabled']?'✓':'×'):'—';echo '<td><span class="rl6-page-mark'.($state['enabled']?' is-on':($state['known']?' is-off':' is-unknown')).'" data-category-mark="'.esc_attr($category['key']).'" aria-label="'.esc_attr($category['label'].': '.($state['enabled']?'on':($state['known']?'off':'unavailable'))).'">'.esc_html($mark).'</span></td>';}
            if($full){echo '<td>';if($path==='/'||RL6_Performance::has_key()){echo '<small>'.esc_html(RL6_Performance::status_label($j)).'</small>';RL6_Performance::refresh_form($path);}else echo '<small>API key required</small>';echo '</td>';}
            echo '<td class="rl6-page-actions"><button type="button" class="rl6-page-icon" data-page-expand aria-expanded="false" aria-label="Expand optimization details" title="Expand optimization details">⌄</button> ';
            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" class="rl6-inline"><input type="hidden" name="action" value="rl6_page_pause"><input type="hidden" name="path" value="'.esc_attr($path).'"><input type="hidden" name="paused" value="'.($excluded?'0':'1').'">';wp_nonce_field('rl6_page_pause');echo '<button class="rl6-page-icon" title="'.esc_attr($excluded?'Include page':'Exclude page').'" aria-label="'.esc_attr($excluded?'Include page':'Exclude page').'">'.($excluded?'↻':'⊘').'</button></form> ';
            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" class="rl6-inline"><input type="hidden" name="action" value="rl6_page_purge"><input type="hidden" name="path" value="'.esc_attr($path).'">';wp_nonce_field('rl6_page_purge');echo '<button class="rl6-page-icon" title="Purge page cache" aria-label="Purge page cache">↻</button></form></td></tr>';
            echo '<tr class="rl6-page-detail" data-page-detail="'.esc_attr($path).'" hidden><td colspan="'.($full?12:9).'"><div class="rl6-page-groups">';
            foreach($categories as $category){$categoryState=$states[$category['key']];$features=implode(',',$categoryState['features']);echo '<section class="rl6-page-group" data-category="'.esc_attr($category['key']).'"><div class="rl6-page-group-head"><button type="button" class="rl6-page-group-toggle" data-category-expand aria-expanded="false">'.self::icon($category['icon'],16).'<strong>'.esc_html($category['label']).'</strong><small>'.count($category['items']).' items</small><span aria-hidden="true">⌄</span></button>';
                $disabled=!$categoryState['editable']||!$categoryState['features'];$desc=$category['label'].' for '.$path;echo '<button type="button" class="rl6-page-switch rl6-page-category-switch" role="switch" data-path="'.esc_attr($path).'" data-features="'.esc_attr($features).'" data-denied="'.($categoryState['denied']?'1':'0').'" aria-checked="'.($categoryState['enabled']?'true':'false').'" aria-label="'.esc_attr($desc).'" title="'.esc_attr($desc).'"'.($disabled?' disabled':'').'><span></span></button></div><ul class="rl6-page-items" hidden>';
                foreach($category['items'] as $item){echo '<li><span>'.esc_html($item[0]).'</span>';
                    if($item[1]==='toggle'){$feature=$item[2][0];$state=RL6_Optimization_Policy::page_feature_state($feature,$path,$prefs,$excluded,$paused);$desc=$item[0].' — '.$state['label'];echo '<small class="rl6-page-item-state">'.esc_html($state['label']).'</small><button type="button" class="rl6-page-switch" role="switch" data-path="'.esc_attr($path).'" data-features="'.esc_attr(implode(',',$item[2])).'" data-denied="'.($state['denied']?'1':'0').'" data-site-on="'.($feature==='image_optimization'||$state['state']==='unavailable'?'0':'1').'" data-restorable="'.($feature==='image_optimization'?'1':'0').'" data-state="'.esc_attr($state['state']).'" aria-checked="'.($state['enabled']?'true':'false').'" aria-label="'.esc_attr($desc).'" title="'.esc_attr($desc).'"'.($state['editable']?'':' disabled').'><span></span></button>';
                    }elseif($item[1]==='planned'){echo '<small>Requires approved plan</small><button type="button" class="rl6-page-switch" role="switch" aria-checked="false" aria-label="'.esc_attr($item[0].': requires approved plan').'" title="This feature remains unavailable until an approved delivery plan exists." disabled><span></span></button>';}
                    else{echo '<small>'.esc_html($item[3]??'Unavailable').'</small><span class="rl6-page-switch-space"></span>';}
                    echo '</li>';}
                echo '</ul></section>';}
            echo '</div></td></tr>';
        }
        if(!$rows)echo '<tr><td colspan="'.($full?12:9).'">No matching pages.</td></tr>';
        echo '</tbody></table></div><p id="rl6-page-opt-msg" class="rl6-label" role="status" aria-live="polite">Inherited and requested settings are configuration, not proof of verified optimization.</p>';
    }

    private static function render_legacy_page_table(array $rows, $full = true)
    {
        $prefs = RL6_Settings::prefs();
        $scores = RL6_Performance::results();
        $keys = ['cdn'=>'Image CDN','lazy'=>'Lazy load','dims'=>'Sizes','preload'=>'Preload','iframes'=>'Videos','fonts'=>'Fonts','cssbg'=>'CSS BG'];
        echo '<div class="rl6-table-wrap"><table class="rl6-pages-table rl6-page-switch-table"><thead><tr><th>Page URL</th><th>Images<br>on CDN</th>';
        if ($full) echo '<th>Mobile<br>Before / After</th><th>Desktop<br>Before / After</th>';
        foreach ($keys as $label) echo '<th>'.esc_html($label).'</th>';
        if ($full) echo '<th>PageSpeed</th>';
        echo '<th>Purge</th>';
        echo '</tr></thead><tbody>';
        foreach ($rows as $r) {
            $path = $r['path']; $j = $scores[$path] ?? []; $excluded = RL6_Frontend::page_excluded($path);
            echo '<tr><td><a href="'.esc_url(home_url($path)).'" target="_blank" rel="noopener"><small>'.esc_html(wp_parse_url(home_url(), PHP_URL_HOST)).'</small><strong>'.esc_html($path).' ↗</strong></a>'.($excluded ? '<small>Excluded</small>' : '').'</td><td>'.esc_html($r['on'].' / '.$r['found']).'</td>';
            if ($full) foreach (['mobile','desktop'] as $device) echo '<td>'.esc_html(($j['scores']['before_'.$device]['score']??'—').' / '.($j['scores']['after_'.$device]['score']??'—')).'</td>';
            foreach ($keys as $key=>$label) {
                $feature = array_search($key, RL6_Optimization_Policy::registry(), true);
                $state = RL6_Optimization_Policy::page_feature_state($feature, $path, $prefs, $excluded);
                $desc = $label.' — '.$state['label'];
                echo '<td><button type="button" class="rl6-page-switch" role="switch" data-path="'.esc_attr($path).'" data-feature="'.esc_attr($feature).'" data-denied="'.($state['denied']?'1':'0').'" data-state="'.esc_attr($state['state']).'" aria-checked="'.($state['enabled']?'true':'false').'" aria-label="'.esc_attr($desc).'" title="'.esc_attr($desc).'"'.($state['editable']?'':' disabled').'><span></span></button></td>';
            }
            if ($full) { echo '<td>'; if ($path==='/' || RL6_Performance::has_key()) { echo '<small>'.esc_html(RL6_Performance::status_label($j)).'</small>'; RL6_Performance::refresh_form($path); } else echo '<small>API key required</small>'; echo '</td>'; }
			echo '<td><form method="post" action="'.esc_url(admin_url('admin-post.php')).'" class="rl6-inline"><input type="hidden" name="action" value="rl6_page_pause"><input type="hidden" name="path" value="'.esc_attr($path).'"><input type="hidden" name="paused" value="'.($excluded?'0':'1').'">'; wp_nonce_field('rl6_page_pause'); echo '<button class="rl6-btn rl6-btn--outline">'.esc_html($excluded?'Resume':'Pause on this page').'</button></form> ';
			echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" class="rl6-inline"><input type="hidden" name="action" value="rl6_page_purge"><input type="hidden" name="path" value="'.esc_attr($path).'">'; wp_nonce_field('rl6_page_purge'); echo '<button class="rl6-btn rl6-btn--outline">Purge</button></form></td></tr>';
        }
        if (!$rows) echo '<tr><td colspan="'.($full?13:10).'">No matching pages.</td></tr>';
        echo '</tbody></table></div><p id="rl6-page-opt-msg" class="rl6-label" role="status" aria-live="polite">Blue = enabled · Grey = disabled. Inherited settings indicate requested configuration, not proof of completed optimization.</p>';
    }

    /** Section 6, right: seven newest uploads plus a "+N" tile. */
    private static function render_recent_images()
    {
        $rels = RL6_Sync::recent_uploads(7);
        $total = count(RL6_Sync::uploaded_set());
        $remaining = max(0, $total - count($rels));

        echo '<section class="rl6-card rl6-pane" aria-labelledby="rl6-h-images">';
        printf(
            '<div class="rl6-head"><h2 id="rl6-h-images" class="rl6-h2">%s</h2><a class="rl6-more" href="%s">%s</a></div>',
            esc_html__('Recent images', 'rabbitloader'),
            esc_url(self::tab_url('images')),
            esc_html__('All images →', 'rabbitloader')
        );
        if (empty($rels)) {
            echo '<p class="rl6-empty">' . esc_html__('Images appear here after the first sync.', 'rabbitloader') . '</p></section>';
            return;
        }
        $up = wp_get_upload_dir();
        $base = untrailingslashit(set_url_scheme($up['baseurl']));
        echo '<ul class="rl6-thumbs">';
        foreach ($rels as $rel) {
            printf(
                '<li class="rl6-thumb"><img src="%s" alt="%s" loading="lazy" decoding="async" width="120" height="120"></li>',
                esc_url($base . '/' . ltrim($rel, '/')),
                esc_attr(wp_basename($rel))
            );
        }
        if ($remaining > 0) {
            printf(
                '<li class="rl6-thumb"><a class="rl6-thumb__more" href="%s" aria-label="%s">+%s</a></li>',
                esc_url(self::tab_url('images')),
                esc_attr(sprintf(__('%s more images on the CDN', 'rabbitloader'), number_format_i18n($remaining))),
                esc_html(number_format_i18n($remaining))
            );
        }
        echo '</ul></section>';
    }

    /** Section 7: three newest events; "Show all" reveals up to 20 in place. */
    private static function render_activity()
    {
        $events = RL6_Activity::recent(20);
        echo '<section class="rl6-card rl6-activity" id="rl6-activity" aria-labelledby="rl6-h-activity">';
        echo '<div class="rl6-head"><h2 id="rl6-h-activity" class="rl6-h2">' . esc_html__('Activity', 'rabbitloader') . '</h2>';
        if (count($events) > 3) {
            printf(
                '<a class="rl6-more" href="#rl6-activity" data-rl6-showall aria-expanded="false" aria-controls="rl6-log">%s</a>',
                esc_html__('Show all →', 'rabbitloader')
            );
        }
        echo '</div>';
        if (empty($events)) {
            echo '<p class="rl6-empty">' . esc_html__('Nothing yet. Activity appears here after the first sync.', 'rabbitloader') . '</p></section>';
            return;
        }
        echo '<ul class="rl6-list" id="rl6-log">';
        foreach ($events as $i => $e) {
            list($what, $where, $link, $kind) = self::event_text($e);
            $where_html = '';
            if ($where !== '') {
                $where_html = ' <span class="rl6-log__where">· ' . ($link ? '<a href="' . esc_url($link) . '">' . esc_html($where) . '</a>' : esc_html($where)) . '</span>';
            }
            printf(
                '<li class="rl6-row rl6-log%s%s"><span class="rl6-dot rl6-dot--%s" aria-hidden="true"></span><span class="rl6-log__what">%s%s%s</span><time class="rl6-log__when" datetime="%s" title="%s">%s</time></li>',
                $i >= 3 ? ' is-extra' : '',
                $kind === 'bad' ? ' is-failed' : '',
                esc_attr($kind),
                esc_html($what),
                $e['x'] > 1 ? ' <span class="rl6-log__count">×' . esc_html(number_format_i18n($e['x'])) . '</span>' : '',
                $where_html,
                esc_attr(gmdate('c', $e['ts'])),
                esc_attr(wp_date(get_option('date_format') . ' ' . get_option('time_format'), $e['ts'])),
                esc_html(sprintf(__('%s ago', 'rabbitloader'), human_time_diff($e['ts'])))
            );
        }
        echo '</ul></section>';
    }

    /** [what, where, link or '', dot kind: bad|upload|ok|neutral] for one activity entry. */
    private static function event_text($e)
    {
        $reason = function ($code) {
            return isset(self::REASON_TEXT[$code]) ? self::REASON_TEXT[$code] : $code;
        };
        $file = $e['w'] !== '' ? wp_basename($e['w']) : '';
        switch ($e['t']) {
            case 'uploaded':
                $n = max(1, (int) $e['d']);
                return [
                    sprintf(_n('Uploaded %s image', 'Uploaded %s images', $n, 'rabbitloader'), number_format_i18n($n)),
                    $n > 1 ? sprintf(__('%1$s and %2$s more', 'rabbitloader'), $file, number_format_i18n($n - 1)) : $file,
                    '',
                    'upload',
                ];
            case 'upload_failed':
                return [
                    sprintf(__('Upload failed: %s', 'rabbitloader'), $reason($e['d'])),
                    $file,
                    self::tab_url('images', ['filter' => 'failed', 'file' => $e['w']]),
                    'bad',
                ];
            case 'sync_done':
                return [
                    __('Sync finished', 'rabbitloader'),
                    sprintf(__('%s files on the CDN', 'rabbitloader'), number_format_i18n((int) $e['d'])),
                    '',
                    'ok',
                ];
            case 'heartbeat_ok':
                return [__('Heartbeat OK', 'rabbitloader'), '', '', 'ok'];
            case 'heartbeat_failed':
                return [sprintf(__('Heartbeat failed: %s', 'rabbitloader'), $reason($e['d'])), '', '', 'bad'];
            case 'connected':
                return [__('Connected', 'rabbitloader'), $e['w'], '', 'ok'];
            case 'disconnected':
                return [__('Disconnected', 'rabbitloader'), $e['w'], '', 'neutral'];
            case 'limit':
                return [sprintf(__('Limit reached: %s', 'rabbitloader'), $reason($e['d'])), '', '', 'bad'];
        }
        return [$e['t'], $e['w'], '', 'neutral'];
    }

    // ------------------------------------------------------------------ other tabs

    private static function render_pages($filter = '')
    {
        RL6_Performance::settings_ui();
        $rows = RL6_Pages::rows(200);
        $counts = ['all'=>count($rows),'optimized'=>0,'progress'=>0];
        foreach ($rows as $r) { if ($r['found']>0) $counts[$r['on'] >= $r['found']?'optimized':'progress']++; }
        echo '<div class="rl6-pages-metrics">'; foreach (['all'=>'Discovered','optimized'=>'Optimized','progress'=>'In progress'] as $k=>$label) echo '<div class="rl6-card rl6-pane"><p class="rl6-label">'.esc_html($label).'</p><strong>'.esc_html($counts[$k]).'</strong></div>'; echo '</div>';
        echo '<section class="rl6-card rl6-pane"><div class="rl6-head"><h2 class="rl6-h2">Pages</h2><form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="rl6_page_sync">'; wp_nonce_field('rl6_page_sync'); echo '<button class="rl6-btn rl6-btn--outline">Sync pages</button></form></div><div class="rl6-pages-toolbar"><div class="rl6-filters">';
        foreach ([''=>'All','optimized'=>'Optimized','progress'=>'In progress'] as $k=>$label) echo '<a class="rl6-filter'.($filter===$k?' is-active':'').'" href="'.esc_url(self::tab_url('pages',['filter'=>$k])).'">'.esc_html($label).'</a>';
        echo '</div><form method="get" action="'.esc_url(admin_url('admin.php')).'"><input type="hidden" name="page" value="rabbitloader"><input type="hidden" name="tab" value="pages"><input type="hidden" name="filter" value="'.esc_attr($filter).'"><input type="search" name="q" placeholder="Search URLs" value="'.esc_attr(self::query_arg('q')).'"><button class="rl6-btn rl6-btn--outline">Search</button></form></div>';
        $q = self::query_arg('q');
        $rows = array_values(array_filter($rows, function($r) use ($q, $filter) {
            if ($q !== '' && stripos($r['path'], $q) === false) return false;
            if ($filter === 'optimized') return $r['found'] > 0 && $r['on'] >= $r['found'];
            if ($filter === 'progress') return $r['found'] > 0 && $r['on'] < $r['found'];
            return true;
        }));
        self::render_page_table($rows);
        echo '<p class="rl6-label">Up to 200 recently observed pages in WordPress.</p></section>';
    }

    /** TODO: the Images tab (per-file list with filters) is not built yet. */
    private static function render_images_tab()
    {
        $filter = self::query_arg('filter');
        $labels = [
            'failed' => __('Failed', 'rabbitloader'),
            'cdn' => __('On the CDN', 'rabbitloader'),
            'page' => __('Page', 'rabbitloader'),
        ];
        echo '<div class="rl6-card rl6-pane"><h2 class="rl6-h2">' . esc_html__('Images', 'rabbitloader') . '</h2>';
        if (isset($labels[$filter])) {
            $path = self::query_arg('path');
            $label = $filter === 'page' && $path !== '' ? $labels[$filter] . ': ' . ($path === '/' ? __('Homepage', 'rabbitloader') : $path) : $labels[$filter];
            printf('<p><span class="rl6-pill">%s</span></p>', esc_html(sprintf(__('Filter: %s', 'rabbitloader'), $label)));
        }
        $file = self::query_arg('file');
        if ($file !== '') {
            printf('<p class="rl6-label">%s <code>%s</code></p>', esc_html__('File:', 'rabbitloader'), esc_html($file));
        }
        echo '<p class="rl6-empty">' . esc_html__('The image list is coming in a later update.', 'rabbitloader') . '</p></div>';
    }

    /** Optimizations tab footer: version, last heartbeat and Disconnect (moved off the Overview). */
    private static function render_connection_footer()
    {
        $hb = RL6_Heartbeat::last();
        $hb_text = $hb
            ? sprintf(
                $hb['ok'] ? __('Last heartbeat %s ago', 'rabbitloader') : __('Last heartbeat failed %s ago', 'rabbitloader'),
                human_time_diff($hb['ts'])
            )
            : __('No heartbeat yet', 'rabbitloader');

        echo '<section class="rl6-card rl6-pane rl6-conn" aria-labelledby="rl6-h-conn">';
        echo '<h2 id="rl6-h-conn" class="rl6-h2">' . esc_html__('Connection', 'rabbitloader') . '</h2>';
        echo '<div class="rl6-conn__row">';
        printf(
            '<p class="rl6-label">%s <span class="rl6-sep" aria-hidden="true">·</span> %s</p>',
            esc_html(sprintf(__('Plugin version %s', 'rabbitloader'), RL6_VERSION)),
            esc_html($hb_text)
        );
        self::connect_button(__('Change connected account', 'rabbitloader'), 'rl6-btn rl6-btn--outline');
        self::action_button(
            'rl6_disconnect',
            __('Disconnect', 'rabbitloader'),
            'rl6-btn rl6-btn--danger-quiet',
            __('Disconnect this account? Website data and CDN images are retained.', 'rabbitloader')
        );
        echo '</div><p class="rl6-connect-message rl6-status-msg" aria-live="polite"></p></section>';
    }

    /**
     * One sync batch for the "Sync now" button. The browser calls this
     * repeatedly until nothing is left, so no single request runs long.
     */
    public static function ajax_sync_step()
    {
        if (!current_user_can('manage_options')) {
            wp_send_json(['ok' => false, 'stopped' => 'not_allowed'], 403);
        }
        check_ajax_referer('rl6_sync_step', 'nonce');
        if (function_exists('set_time_limit')) {
            @set_time_limit(60);
        }
        $sum = RL6_Sync::run();
        RL6_Status::clear_cache();
        $status = RL6_Status::get(true);
        $delivery = null;
        if (empty($sum['queue_left']) && class_exists('RL6_Optimization_Delivery')) {
            $delivery_ok = false;
            // Explicit recovery is available only through this nonce-checked admin action.
            $repair = isset($_POST['repair_delivery']) && $_POST['repair_delivery'] === '1';
            try { $delivery_ok = RL6_Optimization_Delivery::sync($status,$repair); } catch (\Throwable $e) { /* Image sync remains independent. */ }
            $delivery = RL6_Optimization_Delivery::sync_report($status,$delivery_ok);
        }
        wp_send_json([
            'ok' => true,
            'optimization_delivery' => $delivery,
            'summary' => $sum,
            'files_on_cdn' => count(RL6_Sync::uploaded_set()),
            'cursor' => (int) get_option(RL6_Sync::CURSOR, 0),
            'queue_left' => isset($sum['queue_left']) ? (int) $sum['queue_left'] : 0,
            'images_used' => isset($status['images_used']) ? (int) $status['images_used'] : 0,
            'images_limit' => isset($status['images_limit']) ? (int) $status['images_limit'] : 0,
            'overview' => self::overview_numbers(),
        ]);
    }

    /** Authorized manual diagnostic for low-traffic sites; no hosting access required. */
    public static function browser_cache_probe()
    {
        if(!current_user_can('manage_options'))wp_die('Not allowed','',['response'=>403]);
        check_admin_referer('rl6_browser_cache_probe');
        if(RL6_Settings::is_connected()){
            $status=RL6_Status::get(true,true);
            if(!empty($status['browser_cache'])&&!empty($status['delivery_allowed'])&&empty($status['paused'])){
                wp_clear_scheduled_hook(RL6_Browser_Cache::CRON);
                RL6_Browser_Cache::probe();
                try{RL6_Optimization_Policy::send_snapshot();}catch(\Throwable $e){}
            }
        }
        wp_safe_redirect(self::tab_url('overview'));exit;
    }

    /** Overview switch: saves one preference. POST key, value (1/0). */
    public static function ajax_toggle_pref()
    {
        if (!current_user_can('manage_options')) {
            wp_send_json(['ok' => false, 'error' => 'not_allowed'], 403);
        }
        check_ajax_referer('rl6_toggle_pref', 'nonce');

        $key = isset($_POST['key']) ? sanitize_key(wp_unslash($_POST['key'])) : '';
        if (!isset(self::TOGGLES[$key])) {
            wp_send_json(['ok' => false, 'error' => 'bad_key'], 400);
        }
        $raw = isset($_POST['value']) ? sanitize_text_field(wp_unslash($_POST['value'])) : '';
        if (!in_array($raw, ['0', '1', 'false', 'true', 'off', 'on'], true)) {
            wp_send_json(['ok' => false, 'error' => 'bad_value'], 400);
        }
        $value = in_array($raw, ['1', 'true', 'on'], true) ? 1 : 0;

        $advanced=['defer_js'=>'js_defer','js_delay'=>'js_delay','js_combine'=>'js_combine','js_async'=>'js_async','js_preload'=>'js_preload','css_combine'=>'css_combine','critical_css'=>'critical_css','async_css'=>'async_css'];
        if(isset($advanced[$key])){
            $config=RL6_Optimization_Delivery::config();
            if(!is_array($config)){RL6_Status::clear_cache();RL6_Status::get(true,true);$config=RL6_Optimization_Delivery::config();}
            if(!is_array($config))wp_send_json(['ok'=>false,'error'=>'configuration_not_synced'],409);
            $res=(new RL6_API())->request('POST','/v2/plugin/optimization-config',['expected_revision'=>$config['revision'],'feature'=>$advanced[$key],'enabled'=>(bool)$value],15);
            if(is_wp_error($res))wp_send_json(['ok'=>false,'error'=>'api_unreachable'],502);
            if($res['code']===409){RL6_Status::clear_cache();RL6_Status::get(true,true);wp_send_json(['ok'=>false,'error'=>'optimization_revision_conflict'],409);}
            if($res['code']!==200)wp_send_json(['ok'=>false,'error'=>$res['body']['error']??'api_rejected'],502);
            if(!isset($res['body']['config'])||!RL6_Optimization_Delivery::accept_configuration($res['body']['config']))wp_send_json(['ok'=>false,'error'=>'configuration_not_installed'],502);
            if($key==='defer_js'){$prefs=RL6_Settings::prefs();$prefs[$key]=$value;update_option(RL6_Settings::PREF_OPTION,$prefs);}
            elseif($key==='js_delay'){update_option(RL6_JS_Delivery::DELAY,$value?'1':'0',false);}
            elseif(!in_array($key,RL6_Optimization_Delivery::JS_FEATURES,true)){$controls=get_option(RL6_CSS_Delivery::CONTROLS,[]);if(!is_array($controls))$controls=[];$controls[$key]=(bool)$value;update_option(RL6_CSS_Delivery::CONTROLS,$controls,false);}
            RL6_Status::clear_cache();RL6_Sync::purge_page_caches();
            $installed=RL6_Optimization_Delivery::config();$desired=[];foreach($advanced as $local=>$remote)$desired[$local]=!empty($installed['desired'][$remote])?1:0;
            wp_send_json(['ok'=>true,'key'=>$key,'value'=>$desired[$key],'desired'=>$desired,'state'=>$desired[$key]?'pending_analysis':'off']);
        }

        if (isset(self::API_TOGGLES[$key])) {
            $res = (new RL6_API())->request('POST', '/v2/plugin/' . self::API_TOGGLES[$key], ['enabled' => (bool)$value], 15);
            if (is_wp_error($res)) wp_send_json(['ok'=>false,'error'=>'api_unreachable'], 502);
            if ($res['code'] !== 200) wp_send_json(['ok'=>false,'error'=>'api_rejected'], 502);
            RL6_Status::clear_cache();
            $status = RL6_Status::get(true, true);
            if (!array_key_exists($key,$status) || (bool)$status[$key] !== (bool)$value) wp_send_json(['ok'=>false,'error'=>'pending_refresh'], 503);
            wp_send_json(['ok'=>true,'key'=>$key,'value'=>$value]);
        }
        $prefs = RL6_Settings::prefs();
        $prefs[$key] = $value;
        update_option(RL6_Settings::PREF_OPTION, $prefs); // runs the registered sanitize callback

        $now = RL6_Settings::prefs();
        if ((!empty($now[$key])) !== (bool)$value) wp_send_json(['ok'=>false,'error'=>'save_failed'], 500);
        RL6_Sync::purge_page_caches();
        wp_send_json(['ok' => true, 'key' => $key, 'value' => empty($now[$key]) ? 0 : 1]);
    }

    public static function ajax_toggle_page_pref()
    {
        if (!current_user_can('manage_options')) wp_send_json(['ok'=>false,'error'=>'not_allowed'],403);
        check_ajax_referer('rl6_toggle_page_pref','nonce');
        $path=isset($_POST['path'])?sanitize_text_field(wp_unslash($_POST['path'])):'';
        $rawFeatures=isset($_POST['features'])?sanitize_text_field(wp_unslash($_POST['features'])):(isset($_POST['feature'])?sanitize_key(wp_unslash($_POST['feature'])):'');
        $features=array_values(array_filter(array_map('sanitize_key',explode(',',$rawFeatures))));
        $raw=isset($_POST['denied'])?sanitize_text_field(wp_unslash($_POST['denied'])):'';
        $supported=['image_cdn','image_optimization','lazy_loading','image_dimensions','image_preload','css_minify','js_minify','font_optimization','html_minify','js_defer','js_delay','js_combine','js_async','js_preload','critical_css','async_css'];
        if(!RL6_Cache_Storage::path_ok($path)||!$features||count($features)>count($supported)||count(array_unique($features))!==count($features)||array_diff($features,$supported)||!in_array($raw,['0','1'],true)) wp_send_json(['ok'=>false,'error'=>'invalid_page_setting'],400);
        $revision=RL6_Optimization_Policy::remote_revision();
        if($revision===null) wp_send_json(['ok'=>false,'error'=>'policy_not_synced'],409);
        $res=(new RL6_API())->request('POST','/v2/plugin/optimization-policy',['expected_revision'=>$revision,'path'=>$path,'features'=>$features,'denied'=>$raw==='1'],15);
        if(is_wp_error($res)) wp_send_json(['ok'=>false,'error'=>'api_unreachable'],502);
        if($res['code']===409){RL6_Status::clear_cache();RL6_Status::get(true,true);wp_send_json(['ok'=>false,'error'=>$res['body']['error']??'optimization_revision_conflict'],409);}
        if($res['code']!==200||!isset($res['body']['policy'])||!RL6_Optimization_Policy::accept_remote_policy($res['body']['policy'])) wp_send_json(['ok'=>false,'error'=>$res['body']['error']??'api_rejected'],502);
        RL6_Status::clear_cache();
        RL6_Sync::purge_page_cache(home_url($path));
        $reported=false;try{$reported=RL6_Optimization_Policy::send_snapshot();}catch(\Throwable $e){}
        wp_send_json(['ok'=>true,'denied'=>$raw==='1'?1:0,'state'=>$reported?($raw==='1'?'explicit_disabled':'applied'):'pending','reported'=>$reported,'policy'=>$res['body']['policy']]);
    }

    private static function render_settings()
    {
        $p = RL6_Settings::prefs();
        $name = RL6_Settings::PREF_OPTION;
        echo '<form method="post" action="options.php">';
        settings_fields('rl6_settings_group');
        echo '<div class="rl6-card rl6-pane" id="rl6-exclusions"><h2 class="rl6-h2">' . esc_html__('Optimization Exclusions', 'rabbitloader') . '</h2>';
        printf(
            '<p><label for="rl6-excl-pages"><strong>%s</strong></label><br><span class="rl6-label">%s</span><br><textarea id="rl6-excl-pages" name="%s[excl_pages]" rows="4" class="large-text code">%s</textarea></p>',
            esc_html__('Pages to skip', 'rabbitloader'),
            esc_html__('One per line. Any page whose address contains this text is left completely unchanged, e.g. /checkout/ or /my-account/.', 'rabbitloader'),
            esc_attr($name),
            esc_textarea($p['excl_pages'])
        );
        printf(
            '<p><label for="rl6-excl-images"><strong>%s</strong></label><br><span class="rl6-label">%s</span><br><textarea id="rl6-excl-images" name="%s[excl_images]" rows="4" class="large-text code">%s</textarea></p>',
            esc_html__('Images to keep on your server', 'rabbitloader'),
            esc_html__('One per line. Image addresses containing this text are not served from the CDN, e.g. logo.png or /2020/05/.', 'rabbitloader'),
            esc_attr($name),
            esc_textarea($p['excl_images'])
        );
        echo '<p class="rl6-label">' . esc_html__('To skip a single image or embed, add the class skip-lazy (no lazy loading) or rl-skip (no CDN, no lazy loading) to it.', 'rabbitloader') . '</p>';
        echo '</div>';

        submit_button(__('Save changes', 'rabbitloader'));
        echo '</form>';
        self::render_connection_footer();
    }

    private static function action_button($action, $label, $class = '', $confirm = '')
    {
        printf(
            '<form method="post" action="%s" class="rl6-inline"%s><input type="hidden" name="action" value="%s">%s<button type="submit" class="%s">%s</button></form> ',
            esc_url(admin_url('admin-post.php')),
            $confirm !== '' ? ' onsubmit="return confirm(' . esc_attr(wp_json_encode($confirm)) . ');"' : '',
            esc_attr($action),
            wp_nonce_field($action, '_wpnonce', true, false),
            esc_attr($class !== '' ? $class : 'button'),
            esc_html($label)
        );
    }

    private static function guard($action)
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Not allowed.', 'rabbitloader'), 403);
        }
        check_admin_referer($action);
    }

    private static function back($msg)
    {
        wp_safe_redirect(add_query_arg(['page' => self::PAGE, 'rl6_msg' => rawurlencode($msg)], admin_url('admin.php')));
        exit;
    }

    public static function action_sync_now()
    {
        self::guard('rl6_sync_now');
        RL6_Status::clear_cache();
        $sum = RL6_Sync::run();
        RL6_Status::clear_cache();
        $status=RL6_Status::get(true); // show counts that include this run's uploads
        if(class_exists('RL6_Optimization_Delivery')){try{RL6_Optimization_Delivery::sync($status);}catch(\Throwable $e){}}
        if (!empty($sum['stopped'])) {
            self::back(sprintf(__('Sync stopped: %s', 'rabbitloader'), $sum['stopped']));
        }
        self::back(sprintf(__('Sync done: %1$d checked, %2$d uploaded.', 'rabbitloader'), $sum['checked'], $sum['uploaded']));
    }

    public static function action_refresh()
    {
        self::guard('rl6_refresh');
        RL6_Status::get(true);
        self::back(__('Status refreshed.', 'rabbitloader'));
    }

	public static function action_pause()
	{
		self::guard('rl6_pause');
		$paused = !empty($_POST['paused']);
		$res = (new RL6_API())->request('POST', '/v2/plugin/pause', ['paused' => $paused], 15);
		if (is_wp_error($res) || $res['code'] !== 200) { self::back(__('Could not change optimization mode.', 'rabbitloader')); }
		RL6_Status::clear_cache(); RL6_Css::clear_copies(); RL6_Sync::purge_page_caches();
		self::back($paused ? __('Optimization paused.', 'rabbitloader') : __('Optimization resumed.', 'rabbitloader'));
	}

	public static function action_purge()
	{
		self::guard('rl6_purge');
		$res = (new RL6_API())->request('POST', '/v2/plugin/purge', [], 30);
		if (is_wp_error($res) || $res['code'] !== 200) { self::back(__('Purge failed.', 'rabbitloader')); }
		RL6_Sync::bump_epoch(); RL6_Css::clear_copies(); RL6_Sync::purge_page_caches(); RL6_Status::clear_cache();
		self::back(__('Optimization cache purged.', 'rabbitloader'));
	}

	public static function action_page_pause()
	{
		self::guard('rl6_page_pause');
		$path = isset($_POST['path']) ? sanitize_text_field(wp_unslash($_POST['path'])) : '';
		$paused = !empty($_POST['paused']);
		$res = (new RL6_API())->request('POST', '/v2/plugin/pause/page', ['path'=>$path,'paused'=>$paused], 15);
		if (is_wp_error($res) || $res['code'] !== 200) { self::back(__('Could not update this page.', 'rabbitloader')); }
		RL6_Status::clear_cache(); self::back($paused ? __('Page paused.', 'rabbitloader') : __('Page resumed.', 'rabbitloader'));
	}

	public static function action_page_purge()
	{
		self::guard('rl6_page_purge');
		$path = isset($_POST['path']) ? sanitize_text_field(wp_unslash($_POST['path'])) : '';
		$rels = RL6_Pages::rels($path);
		$res = (new RL6_API())->request('POST', '/v2/plugin/purge/page', ['path'=>$path,'images'=>RL6_Pages::cdn_paths($rels)], 30);
		if (is_wp_error($res) || $res['code'] !== 200) { self::back(__('Page purge failed.', 'rabbitloader')); }
		RL6_Css::clear_for_rels($rels); RL6_Sync::recheck($rels); RL6_Sync::purge_page_cache(home_url($path));
		self::back(__('Page optimization cache purged.', 'rabbitloader'));
	}

	public static function add_pause_meta_box()
	{
		add_meta_box('rl6-pause-page', __('RabbitLoader', 'rabbitloader'), [__CLASS__, 'pause_meta_box'], ['post','page'], 'side');
	}

	public static function pause_meta_box($post)
	{
		$path = wp_parse_url(get_permalink($post), PHP_URL_PATH); $path = is_string($path) ? $path : '/';
		wp_nonce_field('rl6_pause_meta', 'rl6_pause_meta_nonce');
		echo '<label><input type="checkbox" name="rl6_pause_page" value="1" '.checked(RL6_Frontend::page_excluded($path), true, false).'> '.esc_html__('Pause optimization on this page', 'rabbitloader').'</label>';
	}

	public static function save_pause_meta_box($post_id)
	{
		if (empty($_POST['rl6_pause_meta_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['rl6_pause_meta_nonce'])), 'rl6_pause_meta') || !current_user_can('edit_post', $post_id) || wp_is_post_revision($post_id)) { return; }
		$path = wp_parse_url(get_permalink($post_id), PHP_URL_PATH); if (!is_string($path) || $path === '') { return; }
		(new RL6_API())->request('POST', '/v2/plugin/pause/page', ['path'=>$path,'paused'=>!empty($_POST['rl6_pause_page'])], 15);
		RL6_Status::clear_cache();
	}

    public static function action_disconnect()
    {
        self::guard('rl6_disconnect');
        $c = RL6_Settings::conn();
        $api = new RL6_API();
        $res = $api->request('POST', '/v2/plugin/disconnect', [], 10);
        if (is_wp_error($res) || ($res['code'] !== 200 && $res['code'] !== 401)) {
            self::back(__('Could not disconnect. Please retry; your connection has not been cleared.', 'rabbitloader'));
        }
        RL6_Plugin::clear_crons();
        RL6_Sync::bump_epoch();
        RL6_Settings::clear_connection();
        RL6_Activity::add('disconnected', isset($c['domain']) ? (string) $c['domain'] : '');
        self::back(__('Disconnected.', 'rabbitloader'));
    }

    private static function require_ajax_nonce()
    {
        if (!current_user_can('manage_options')) {
            wp_send_json(['result' => false, 'message' => 'Not allowed.'], 403);
        }
        $nonce = '';
        foreach (['rl_nonce', '_ajax_nonce', 'nonce'] as $k) {
            if (!empty($_POST[$k])) {
                $nonce = sanitize_text_field(wp_unslash($_POST[$k]));
                break;
            }
        }
        if ($nonce === '' || !wp_verify_nonce($nonce, 'rl-ajax-nonce')) {
            wp_send_json(['result' => false, 'message' => 'Security check failed. Reload the page.'], 403);
        }
    }

    private static function post_text($keys)
    {
        foreach ($keys as $k) {
            if (isset($_POST[$k])) {
                return trim(sanitize_text_field(wp_unslash($_POST[$k])));
            }
        }
        return '';
    }

    private static function host_of($url)
    {
        $h = wp_parse_url((string) $url, PHP_URL_HOST);
        $h = is_string($h) ? strtolower(trim($h)) : '';
        return rtrim(preg_replace('/^www\./', '', $h), '.');
    }

    /** Create a short-lived proof for the current authenticated WP administrator. */
    public static function ajax_connection_start()
    {
        self::require_ajax_nonce();
        $site = home_url('/');
        $parts = wp_parse_url($site);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || ($parts['path'] ?? '/') !== '/' || (!empty($parts['port']) && (int)$parts['port'] !== 443)) {
            wp_send_json(['result' => false, 'message' => 'Native connection requires a public HTTPS site homepage.'], 400);
        }
        try {
            $id = bin2hex(random_bytes(32));
            $secret = bin2hex(random_bytes(32));
        } catch (Exception $e) {
            wp_send_json(['result' => false, 'message' => 'Could not create a secure connection challenge.'], 500);
        }
        if (!set_transient('rl6_cp_' . $id, ['digest' => hash('sha256', $secret), 'uid' => get_current_user_id()], 20 * MINUTE_IN_SECONDS)) {
            wp_send_json(['result' => false, 'message' => 'Could not store the connection challenge.'], 500);
        }
        nocache_headers();
        wp_send_json(['result' => true, 'challenge_id' => $id, 'secret' => $secret, 'site_url' => $site]);
    }

    /** Public proof exposes only the one-way digest, never an admin secret or token. */
    public static function public_connection_proof()
    {
        if (!isset($_GET['rabbitloader_connection_proof'])) { return; }
        nocache_headers();
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        $id = is_string($_GET['rabbitloader_connection_proof']) ? wp_unslash($_GET['rabbitloader_connection_proof']) : '';
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || !preg_match('/^[a-f0-9]{64}$/D', $id)) {
            status_header(404); exit;
        }
        $proof = get_transient('rl6_cp_' . $id);
        if (!is_array($proof) || empty($proof['digest']) || !preg_match('/^[a-f0-9]{64}$/D', $proof['digest'])) {
            status_header(404); exit;
        }
        status_header(200);
        echo $proof['digest']; // exact 64 lowercase hex characters, public digest only
        exit;
    }

    /** Save only a credential verified by the current API for this site. */
    public static function ajax_save_keys()
    {
        self::require_ajax_nonce();
        $id = self::post_text(['challenge_id']);
        $token = self::post_text(['api_token']);
        $did = self::post_text(['did']);
        if (!preg_match('/^[a-f0-9]{64}$/D', $id) || !preg_match('/^[a-f0-9]{24}$/D', $did) || $token === '' || strlen($token) > 4096) {
            wp_send_json(['result' => false, 'message' => 'Invalid connection response.'], 400);
        }
        $proof = get_transient('rl6_cp_' . $id);
        if (!is_array($proof) || (int)($proof['uid'] ?? 0) !== get_current_user_id()) {
            wp_send_json(['result' => false, 'message' => 'This connection challenge has expired. Start again.'], 403);
        }
        $res = wp_remote_get(RL6_Settings::api_base() . '/v2/plugin/connection', [
            'timeout' => 15, 'redirection' => 0,
            'headers' => ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json',
                'X-RL-Site-Host' => (string) wp_parse_url(home_url('/'), PHP_URL_HOST),
                'X-RL-Plugin-Version' => RL6_VERSION],
        ]);
        if (is_wp_error($res) || (int)wp_remote_retrieve_response_code($res) !== 200) {
            wp_send_json(['result' => false, 'message' => 'Could not verify the new RabbitLoader connection. Try again.'], 502);
        }
        $info = json_decode(wp_remote_retrieve_body($res), true);
        if (!is_array($info) || empty($info['native']) || ($info['did'] ?? '') !== $did || self::host_of('https://' . ($info['host'] ?? '')) !== self::host_of(home_url())) {
            wp_send_json(['result' => false, 'message' => 'RabbitLoader returned a connection for another site.'], 400);
        }
        $renewed = trim((string) wp_remote_retrieve_header($res, 'x-rl-new-token'));
        if ($renewed !== '' && strlen($renewed) <= 4096) { $token = $renewed; }
        if (!RL6_Settings::save_connection($token, $did)) {
            wp_send_json(['result' => false, 'message' => 'Could not save the connection.'], 500);
        }
        delete_transient('rl6_cp_' . $id);
        RL6_Activity::add('connected', self::host_of(home_url()));
        RL6_Sync::bump_epoch();
        RL6_Heartbeat::send();
        RL6_Sync::kick(5);
        wp_send_json(['result' => true, 'is_connected' => true, 'did' => $did]);
    }
}
