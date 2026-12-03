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
		'image_limit' => 'Image limit reached: your homepage stays optimized; other new images stay on your server. Upgrade to optimize more.',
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
        'preload' => ['images', 'Preload the main image', 'The largest image at the top of each page starts loading first (better LCP score).'],
        'cssbg' => ['images', 'Background images in CSS files', 'Serves background images from theme and page-builder CSS (e.g. Elementor) through the CDN.'],
        'iframes' => ['media', 'Lazy-load videos and iframes', 'YouTube and other embeds load when scrolled into view. The first embed on a page loads normally.'],
        'fonts' => ['media', 'Show text while Google Fonts load', 'Text appears straight away in a fallback font (font-display: swap).'],
        'preconnect' => ['media', 'Connect early to the CDN and font servers', 'Saves the first connection time on every page (preconnect).'],
        'wpextras' => ['media', 'Remove WordPress emoji and embed scripts', 'Two small scripts most sites don\'t need.'],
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
        'preload' => ['Preload main image', 'The hero image shows first', 'bolt'],
        'iframes' => ['Videos and iframes', 'Embeds load on scroll', 'video'],
        'fonts' => ['Fonts', 'Text shows instantly', 'type'],
        'cssbg' => ['CSS backgrounds', 'Theme and builder images via CDN', 'palette'],
        'defer_js' => ['Defer JavaScript', 'Scripts run after content', 'code'],
        'critical_css' => ['Critical CSS', 'Top of the page appears instantly', 'brush'],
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

    /** Version string that changes whenever the file changes (busts browser caches). */
    private static function asset_ver($rel)
    {
        $t = @filemtime(RL6_DIR . $rel);
        return RL6_VERSION . '.' . ($t ? $t : '0');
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
            self::render_alerts([[
                'level' => 'warning',
                'title' => __('This site isn\'t connected to RabbitLoader yet.', 'rabbitloader'),
                'text' => __('Connect it to start optimizing images.', 'rabbitloader'),
                'connect' => __('Get started', 'rabbitloader'),
            ]]);
            echo '<p id="rl5-connect-status" class="rl6-status-msg" aria-live="polite"></p>';
            echo '<p class="rl6-intro">' . esc_html__('RabbitLoader serves your images from a global CDN in WebP and AVIF, lazy-loads images and embeds, and shows text while fonts load, so your pages appear faster.', 'rabbitloader') . '</p>';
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
        echo '<div class="rl6-overview-performance">';
        RL6_Performance::overview_ui();
        echo '</div><div class="rl6-overview-side">';
        self::render_plan_card($s, $n);
		self::render_control_preview($s);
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

    private static function render_control_preview($status)
    {
		$paused = !empty($status['paused']);
        echo '<section class="rl6-card rl6-pane rl6-controls-preview"><h2 class="rl6-h2">' . esc_html__('Optimization controls', 'rabbitloader') . '</h2>';
		echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="rl6_pause"><input type="hidden" name="paused" value="'.($paused?'0':'1').'">'; wp_nonce_field('rl6_pause');
		echo '<button class="rl6-btn rl6-btn--outline">'.esc_html($paused ? __('Resume optimization', 'rabbitloader') : __('Pause optimization', 'rabbitloader')).'</button></form>';
		echo '<p class="rl6-label rl6-mode-description">'.esc_html($paused ? __('Optimization is paused. Stored images are retained.', 'rabbitloader') : __('Optimization is active for public visitors.', 'rabbitloader')).'</p>';
		self::action_button('rl6_purge', __('Purge optimization cache', 'rabbitloader'), 'rl6-btn rl6-btn--danger-quiet', __('Purge cached optimization files?', 'rabbitloader'));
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
					? __('Image limit reached: your homepage stays optimized; other new images stay on your server. Upgrade to optimize more.', 'rabbitloader')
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

    /**
     * Section 5: 3 x 3 optimization cards with working switches.
     * Without JS each switch is a link to the Optimizations tab form.
     */
    private static function render_opt_grid()
    {
        $p = RL6_Settings::prefs();
        $total = count(self::OPT_CARDS);
        $active = 0;
        foreach (array_keys(self::OPT_CARDS) as $key) {
            if (isset(self::TOGGLES[$key]) && !empty($p[$key])) {
                $active++;
            }
        }

        echo '<section class="rl6-card rl6-opts" aria-labelledby="rl6-h-opts">';
        printf(
            '<div class="rl6-head rl6-head--end"><div><h2 id="rl6-h-opts" class="rl6-h2">%s</h2><p class="rl6-label"><span data-rl6-active>%s</span> %s</p></div><a class="rl6-more" href="%s">%s</a></div>',
            esc_html__('Optimizations', 'rabbitloader'),
            esc_html(number_format_i18n($active)),
            esc_html(sprintf(__('of %s active', 'rabbitloader'), number_format_i18n($total))),
            esc_url(self::tab_url('optimizations')),
            esc_html__('Manage →', 'rabbitloader')
        );

        echo '<div class="rl6-opt-grid">';
        foreach (self::OPT_CARDS as $key => $card) {
            $real = isset(self::TOGGLES[$key]);
            $on = $real && !empty($p[$key]);
            $name = __($card[0], 'rabbitloader');
            printf('<div class="rl6-opt%s%s" data-rl6-opt="%s">', $on ? ' is-on' : '', $real ? '' : ' is-soon', esc_attr($key));
            echo '<div class="rl6-opt__top">';
            printf('<span class="rl6-ic%s">%s</span>', $real ? '' : ' rl6-ic--off', self::icon($card[2]));
            if ($real) {
                printf(
                    '<a class="rl6-sw" href="%s" role="switch" aria-checked="%s" aria-label="%s" data-key="%s"><span class="rl6-sw__knob" aria-hidden="true"></span></a>',
                    esc_url(self::tab_url('optimizations') . '#rl6-opt-' . $key),
                    $on ? 'true' : 'false',
                    esc_attr($name),
                    esc_attr($key)
                );
            } else {
                echo '<span class="rl6-pill">' . esc_html__('Coming soon', 'rabbitloader') . '</span>';
            }
            echo '</div>';
            printf(
                '<div><p class="rl6-opt__name">%s</p><p class="rl6-label">%s</p></div>',
                esc_html($name),
                esc_html__($card[1], 'rabbitloader')
            );
            echo '</div>';
        }
        echo '</div>';
        echo '<p class="rl6-status-msg" id="rl6-opt-msg" aria-live="polite"></p>';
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
            '<div class="rl6-head"><h2 id="rl6-h-pages" class="rl6-h2">%s</h2><a class="rl6-more" href="%s">%s</a></div>',
            esc_html__('Pages', 'rabbitloader'),
            esc_url(self::tab_url('pages')),
            esc_html__('All pages →', 'rabbitloader')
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

    private static function render_page_table(array $rows, $full = true)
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
                $on = !$excluded && !empty($prefs[$key]);
                if ($key === 'cssbg') $on = $on && !empty($prefs['cdn']);
                $desc = $label.' — '.($on?'enabled':'disabled').' (inherited; per-page editing coming soon)';
                echo '<td><button type="button" class="rl6-page-switch" role="switch" aria-checked="'.($on?'true':'false').'" aria-label="'.esc_attr($desc).'" title="'.esc_attr($desc).'" disabled><span></span></button></td>';
            }
            if ($full) { echo '<td>'; if ($path==='/' || RL6_Performance::has_key()) { echo '<small>'.esc_html(RL6_Performance::status_label($j)).'</small>'; RL6_Performance::refresh_form($path); } else echo '<small>API key required</small>'; echo '</td>'; }
			echo '<td><form method="post" action="'.esc_url(admin_url('admin-post.php')).'" class="rl6-inline"><input type="hidden" name="action" value="rl6_page_pause"><input type="hidden" name="path" value="'.esc_attr($path).'"><input type="hidden" name="paused" value="'.($excluded?'0':'1').'">'; wp_nonce_field('rl6_page_pause'); echo '<button class="rl6-btn rl6-btn--outline">'.esc_html($excluded?'Resume':'Pause on this page').'</button></form> ';
			echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" class="rl6-inline"><input type="hidden" name="action" value="rl6_page_purge"><input type="hidden" name="path" value="'.esc_attr($path).'">'; wp_nonce_field('rl6_page_purge'); echo '<button class="rl6-btn rl6-btn--outline">Purge</button></form></td></tr>';
        }
        if (!$rows) echo '<tr><td colspan="'.($full?13:10).'">No matching pages.</td></tr>';
        echo '</tbody></table></div><p class="rl6-label">Blue = enabled · Grey = disabled. Inherited settings, not proof of completed optimization. Per-page editing is coming soon.</p>';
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
        wp_send_json([
            'ok' => true,
            'summary' => $sum,
            'files_on_cdn' => count(RL6_Sync::uploaded_set()),
            'cursor' => (int) get_option(RL6_Sync::CURSOR, 0),
            'queue_left' => isset($sum['queue_left']) ? (int) $sum['queue_left'] : 0,
            'images_used' => isset($status['images_used']) ? (int) $status['images_used'] : 0,
            'images_limit' => isset($status['images_limit']) ? (int) $status['images_limit'] : 0,
            'overview' => self::overview_numbers(),
        ]);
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
        $value = in_array($raw, ['1', 'true', 'on'], true) ? 1 : 0;

        $prefs = RL6_Settings::prefs();
        $prefs[$key] = $value;
        update_option(RL6_Settings::PREF_OPTION, $prefs); // runs the registered sanitize callback

        $now = RL6_Settings::prefs();
        wp_send_json(['ok' => true, 'key' => $key, 'value' => empty($now[$key]) ? 0 : 1]);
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
        RL6_Status::get(true); // show counts that include this run's uploads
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
            'headers' => ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'],
        ]);
        if (is_wp_error($res) || (int)wp_remote_retrieve_response_code($res) !== 200) {
            wp_send_json(['result' => false, 'message' => 'Could not verify the new RabbitLoader connection. Try again.'], 502);
        }
        $info = json_decode(wp_remote_retrieve_body($res), true);
        if (!is_array($info) || empty($info['native']) || ($info['did'] ?? '') !== $did || self::host_of('https://' . ($info['host'] ?? '')) !== self::host_of(home_url())) {
            wp_send_json(['result' => false, 'message' => 'RabbitLoader returned a connection for another site.'], 400);
        }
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
