<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__.'/class-optimization-policy.php';
require_once __DIR__.'/class-cache-storage.php';

/** Phase 4A. Public HTML only; backend permission + explicit route approval.
 * WP_CACHE is never changed. Early hits are optional; late hits work without it. */
final class RL6_Page_Cache
{
    const TTL = RL6_Cache_Storage::TTL;
    const MAX_BYTES = RL6_Cache_Storage::MAX_HTML;
    const EPOCH = 'rl6_page_cache_epoch';
    const VERIFIED = 'rl6_cache_status_verified';
    const PUBLIC_PATHS = 'rl6_page_cache_public_paths';
    const EARLY = 'rl6_page_cache_early';
    const STATE = 'rl6_page_cache_state';

    public static function init()
    {
        foreach (['pre_post_update','save_post','before_delete_post','deleted_post','trashed_post','untrashed_post','transition_post_status','comment_post','edit_comment','transition_comment_status','deleted_comment','switch_theme','upgrader_process_complete','wp_update_nav_menu','customize_save_after','set_object_terms','edited_term','delete_term','activated_plugin','deactivated_plugin'] as $hook) {
            add_action($hook, [__CLASS__, 'invalidate'], 10, 0);
        }
        foreach (['added_post_meta','updated_post_meta','deleted_post_meta'] as $hook) {
            add_action($hook, function($id,$post,$key) { if (strpos((string)$key, '_rl6_') !== 0) self::invalidate(); }, 10, 3);
        }
        foreach (['added_option','updated_option','deleted_option'] as $hook) add_action($hook, [__CLASS__, 'option_changed'], 10, 1);
        foreach([RL6_Optimization_Policy::OPTION,RL6_Optimization_Policy::REMOTE_OPTION] as $option) add_filter('pre_update_option_'.$option, function($new,$old){if($new!==$old)self::invalidate();return $new;},10,2);
        foreach(['add_option','delete_option'] as $hook) add_action($hook,function($option){if(in_array($option,[RL6_Optimization_Policy::OPTION,RL6_Optimization_Policy::REMOTE_OPTION],true))self::invalidate();},10,1);
        add_action('template_redirect', [__CLASS__, 'head'], PHP_INT_MAX);
        add_action('admin_init', [__CLASS__, 'reconcile']);
    }

    public static function option_changed($option)
    {
        $option = (string)$option;
        if (in_array($option,[RL6_Optimization_Policy::OPTION,RL6_Optimization_Policy::REMOTE_OPTION],true)) { RL6_Optimization_Policy::changed(); return; }
        if (in_array($option,[self::PUBLIC_PATHS,self::EARLY,'rl6_settings','rabbit_loader_wp_options','rl6_remote_paused','rl6_remote_excluded_pages','rl6_js_delivery_plan','rl6_js_discovery_paths','rl6_js_delay_enabled','rl6_js_excluded_handles','rl6_css_delivery_plan','rl6_css_discovery_paths','rl6_css_delivery_controls','rl6_css_excluded_urls','rl6_reconnect_notice'],true)) {
            self::invalidate();
            if (in_array($option,['rl6_js_delivery_plan','rl6_js_discovery_paths','rl6_js_delay_enabled','rl6_js_excluded_handles','rl6_css_delivery_plan','rl6_css_discovery_paths','rl6_css_delivery_controls','rl6_css_excluded_urls'],true) && class_exists('RL6_Sync')) RL6_Sync::purge_page_caches();
            if ($option === self::PUBLIC_PATHS || $option === self::EARLY) self::reconcile();
            return;
        }
        // Any external persistent option can change visible content or access policy.
        // Skip volatile core cron/transients and RL telemetry to avoid self-invalidation.
        if ($option === 'cron' || $option === '_site_transient_update_plugins' || strpos($option,'_transient_')===0 || strpos($option,'_site_transient_')===0 || strpos($option,'rl6_')===0) return;
        self::invalidate();
        if (in_array($option,['active_plugins','template','stylesheet','home','siteurl'],true)) self::reconcile();
    }

    private static function dir() { return RL6_Cache_Storage::dir(get_current_blog_id()); }

    public static function invalidate()
    {
        RL6_Cache_Storage::invalidate(self::dir());
    }

    public static function revoke()
    {
        // Revoke early/late leases immediately; ordinary status fallback still works.
        delete_option(self::VERIFIED);
        self::invalidate();
    }

    private static function projection($status)
    {
        $keys = ['page_cache','browser_cache','paused','delivery_allowed','account_state','cdn_base','cdn_base_aliases','static_cdn_base','html_minify','css_minify','js_minify','font_preload','browser_analysis','excluded_pages'];
        $out=[]; foreach($keys as $key) $out[$key]=$status[$key]??null;
        return $out;
    }

    private static function fingerprint($status)
    {
        return hash('sha256', serialize([RL6_Settings::did(),hash('sha256',RL6_Settings::api_token()),self::projection($status)]));
    }

    /** Called only after a successful authenticated status response. Never extend on offline fallback. */
    public static function mark_verified($status,$ttl)
    {
        $fingerprint=self::fingerprint($status);
        $old=get_option(self::VERIFIED,[]);
        if (!is_array($old) || ($old['fingerprint']??'')!==$fingerprint || (int)($old['until']??0)<=time()) self::invalidate();
        update_option(self::VERIFIED,['fingerprint'=>$fingerprint,'until'=>time()+max(1,min(900,(int)$ttl))],false);
        self::configure($status);
    }

    public static function verified_until($status)
    {
        $v=get_option(self::VERIFIED,[]);
        if (!is_array($v) || (int)($v['until']??0)<=time() || (int)($v['until']??0)>time()+900 || !is_string($v['fingerprint']??null) || !hash_equals($v['fingerprint'],self::fingerprint($status))) return 0;
        return (int)$v['until'];
    }

    private static function paths()
    {
        $raw=get_option(self::PUBLIC_PATHS,[]); if(!is_array($raw))return [];
        return array_values(array_unique(array_filter(array_slice($raw,0,200),['RL6_Cache_Storage','path_ok'])));
    }

    private static function content_dir() { $path=rtrim(WP_CONTENT_DIR,'/\\');if($path===''||is_link($path)||is_link(dirname($path)))return null;$dir=realpath($path);return is_string($dir)&&$dir!==''&&is_dir($dir)&&!is_link($dir)?$dir:null; }
    private static function dropin() { $dir=self::content_dir();return $dir===null?'':$dir.DIRECTORY_SEPARATOR.'advanced-cache.php'; }
    private static function dropin_bytes()
    {
        $loader=__DIR__.'/cache-dropin.php';
        return "<?php\n// RabbitLoader Phase 4A owned cache drop-in.\nif (!defined('ABSPATH') || !defined('WP_CACHE') || !WP_CACHE) return;\nif (is_file(".var_export($loader,true).")) require_once ".var_export($loader,true).";\n";
    }
    private static function own_dropin()
    {
        $file=self::dropin();
        return !is_link($file) && is_file($file) && @file_get_contents($file,false,null,0,8192)===self::dropin_bytes();
    }
    private static function remove_dropin()
    {
        if (self::own_dropin()) @unlink(self::dropin());
    }
    private static function conflicts()
    {
        if (file_exists(self::dropin()) || is_link(self::dropin())) { if (!self::own_dropin()) return true; }
        if (defined('LSCACHE_ADV_CACHE') || function_exists('rocket_clean_domain') || function_exists('w3tc_flush_all') || function_exists('wp_cache_clear_cache')) return true;
        $plugins=(array)get_option('active_plugins',[]);
        foreach($plugins as $plugin) if (preg_match('~^(?:wp-rocket|litespeed-cache|w3-total-cache|wp-super-cache|wp-fastest-cache|cache-enabler|breeze|sg-cachepress|wp-optimize|comet-cache|hummingbird-performance)/~i',(string)$plugin)) return true;
        return false;
    }
    private static function enabled($status)
    {
        return RL6_Optimization_Policy::permits('page_cache') && is_array($status) && !empty($status['page_cache']) && empty($status['paused']) && !empty($status['delivery_allowed']) && ($status['account_state']??'')!=='suspended' && RL6_Settings::is_connected() && self::verified_until($status)>time();
    }
    private static function state($state)
    {
        if (get_option(self::STATE)!==$state) update_option(self::STATE,$state,false);
    }
    public static function reconcile()
    {
        $s=get_transient(RL6_Status::TRANSIENT);
        self::configure(is_array($s)?$s:[]);
    }
    public static function configure($status)
    {
        if (!self::enabled($status) || is_multisite() || self::conflicts()) {
            self::invalidate(); self::remove_dropin();
            self::state(!self::enabled($status)?'disabled_or_unverified':(is_multisite()?'unsupported_multisite':'cache_conflict'));
            return;
        }
        if (get_option(self::EARLY,'0')!='1' || !defined('WP_CACHE') || !WP_CACHE || get_current_blog_id()!==1 || !self::paths() || !RL6_Cache_Storage::secret()) {
            if (self::own_dropin()) { self::invalidate(); self::remove_dropin(); }
            self::state('late_cache_available'); return;
        }
        if (!self::own_dropin()) {
            // Exclusive install via an atomic link; never replace an existing host file.
            $dir=self::content_dir();$file=self::dropin();$tmp=$dir===null?false:@tempnam($dir,'.rl6-dropin-');$real=$tmp?realpath($tmp):false;
            if (!$tmp||$real===false||is_link($tmp)||realpath(dirname($real))!==$dir) { if($tmp)@unlink($tmp);self::state('late_cache_dropin_unwritable'); return; }
            $tmp=$real;
            $bytes=self::dropin_bytes();
            if (@file_put_contents($tmp,$bytes)===strlen($bytes)) { @chmod($tmp,0644); @link($tmp,$file); }
            @unlink($tmp);
        }
        self::state(self::own_dropin()?'early_cache_available':'late_cache_dropin_unwritable');
    }

    /** Return a request-bound cache context, or null. WP-level safety checks run before any late hit. */
    public static function key($status)
    {
        try { return self::request_key($status); } catch (\Throwable $e) { return null; }
    }
    private static function request_key($status)
    {
        if (!self::enabled($status) || is_multisite() || self::conflicts() || !get_transient(RL6_Status::TRANSIENT)) return null;
        $request=RL6_Cache_Storage::request($_SERVER,$_COOKIE,$_GET);
        if (!$request || is_user_logged_in() || is_admin() || wp_doing_ajax() || wp_doing_cron() || (defined('DONOTCACHEPAGE') && DONOTCACHEPAGE) || (defined('REST_REQUEST') && REST_REQUEST) || (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST)) return null;
        if (is_search() || is_archive() || is_404() || is_preview() || is_feed() || is_robots() || is_trackback() || is_embed() || is_customize_preview() || (!is_singular() && !is_front_page())) return null;
        $home=wp_parse_url(home_url('/'));
        if (!is_array($home) || empty($home['host']) || strtolower($home['host'].(isset($home['port'])?':'.$home['port']:''))!==$request['host'] || ($home['scheme']??'')!==$request['scheme']) return null;
        if (is_singular() && (get_post_status(get_queried_object_id())!=='publish' || (string)get_post_field('post_password',get_queried_object_id())!=='')) return null;
        if (function_exists('post_password_required') && post_password_required()) return null;
        foreach(['is_cart','is_checkout','is_account_page','is_wc_endpoint_url'] as $f) if(function_exists($f)&&$f())return null;
        if (!RL6_Optimization_Policy::permits('page_cache',$request['path']) || RL6_Frontend::page_excluded($request['path'])) return null;
        $advanced=null;
        if (RL6_Optimization_Policy::advanced_cache_blocked($request['path'])) {
            $advanced=self::advanced_context($request['path']);
            if($advanced===null)return null;
        }
        $approved=in_array($request['path'],self::paths(),true);
        if($advanced!==null&&!$approved)return null;
        if (apply_filters('rl6_public_cache_eligible',$approved,$request['path'])!==true) return null;
        $secret=RL6_Cache_Storage::secret();
        // A regular late cache can use WP's persisted salt; early needs config salts.
        if (!$secret) $secret=hash('sha256','rl6-html-v4a-late|'.wp_salt('auth'),true);
        $generation=RL6_Cache_Storage::ensure_generation(self::dir()); if (!$generation) return null;
        $early=$advanced===null && $approved && get_option(self::EARLY,'0')=='1' && defined('WP_CACHE') && WP_CACHE && get_current_blog_id()===1 && self::own_dropin() && RL6_Cache_Storage::secret()!==null;
        $state=hash('sha256',serialize([RL6_Optimization_Policy::cache_revision(),self::fingerprint($status),RL6_Settings::prefs(),get_locale(),wp_is_mobile(),get_option('rl6_js_delivery_plan',[]),get_option('rl6_js_delay_enabled','0'),get_option('rl6_js_excluded_handles',[]),get_option('rl6_css_delivery_plan',[]),get_option('rl6_css_delivery_controls',[]),get_option('rl6_css_excluded_urls',[]),$early,$advanced]));
        return ['request'=>$request,'generation'=>$generation,'secret'=>$secret,'state'=>$state,'until'=>min(self::verified_until($status),$advanced['expires']??PHP_INT_MAX,class_exists('RL6_Static_CDN')?RL6_Static_CDN::lease_until($status,$request['path']):PHP_INT_MAX),'early'=>$early,'advanced'=>$advanced];
    }

    /** Both active engines must approve caching; any discovery/stale/unsupported plan vetoes. */
    public static function advanced_context($path)
    {
        $out=['js'=>null,'css'=>null,'expires'=>PHP_INT_MAX,'features'=>[]];
        foreach(['js'=>'RL6_JS_Delivery','css'=>'RL6_CSS_Delivery'] as $kind=>$engine){
            if(!class_exists($engine)||!$engine::uncached_path($path))continue;
            $ctx=$engine::late_cache_context($path);if($ctx===null)return null;
            $out[$kind]=$ctx;$out['expires']=min($out['expires'],$ctx['expires']);
            $out['features']=array_merge($out['features'],$ctx['features']);
        }
        return $out['features']?$out:null;
    }
    private static function advanced_output_verified($context,$html)
    {
        if(!is_string($html))return false;$hash=hash('sha256',$html);
        if($context['css']!==null){
            if(!RL6_CSS_Delivery::cache_output_verified($context['css'],$html))return false;
            $hash=RL6_CSS_Delivery::cache_input_hash($context['css']);
        }
        return $context['js']===null||RL6_JS_Delivery::cache_hash_verified($context['js'],$hash);
    }
    public static function read($key)
    {
        try { return self::read_entry($key); } catch (\Throwable $e) { return null; }
    }
    private static function read_entry($key)
    {
        if (!$key || headers_sent() || (http_response_code() && http_response_code()!==200) || !RL6_Cache_Storage::headers_ok(headers_list()) || $key['until']<=time()) return null;
        $entry=RL6_Cache_Storage::read(self::dir(),$key['request'],$key['generation'],$key['secret'],$key['state']);
        if(!$entry||$key['until']<=time()||RL6_Cache_Storage::generation(self::dir())!==$key['generation'])return null;
        if(!empty($key['advanced']) && self::advanced_context($key['request']['path'])!==$key['advanced'])return null;
        if(!RL6_Cache_Storage::respond($entry,'HIT-LATE'))return null;
        RL6_Optimization_Policy::observe('page_cache','cache_hit');
        foreach($key['advanced']['features']??[] as $feature)RL6_Optimization_Policy::observe($feature,'cached_markup_served');
        return $entry['html'];
    }
    public static function safe_html($html) { return RL6_Cache_Storage::safe_html($html); }
    public static function write($key,$html)
    {
        try { return self::write_entry($key,$html); } catch (\Throwable $e) { return false; }
    }
    private static function write_entry($key,$html)
    {
        if (!$key || headers_sent() || (http_response_code() && http_response_code()!==200) || (defined('DONOTCACHEPAGE') && DONOTCACHEPAGE)) return false;
        if(!empty($key['advanced']) && (self::advanced_context($key['request']['path'])!==$key['advanced'] || !self::advanced_output_verified($key['advanced'],$html)))return false;
        $headers=headers_list();
        $ok=RL6_Cache_Storage::write(self::dir(),$key['request'],$key['generation'],$key['secret'],$key['state'],$key['until'],$key['early'],$html,$headers);
        if ($ok && !headers_sent()) {
            RL6_Optimization_Policy::observe('page_cache','cache_stored');
            header('Cache-Control: private, no-cache, max-age=0, must-revalidate',true);
            header('X-RabbitLoader-Cache: MISS-STORED',true);
        }
        return $ok;
    }

    public static function head()
    {
        if (($_SERVER['REQUEST_METHOD']??'')!=='HEAD' || !RL6_Cache_Storage::request($_SERVER,$_COOKIE,$_GET) || headers_sent() || ob_get_length()>0) return;
        $s=get_transient(RL6_Status::TRANSIENT); if (!is_array($s))return;
        $key=self::key($s);
        if ($key && self::read($key)!==null) exit;
    }

    public static function cleanup()
    {
        self::revoke(); self::remove_dropin(); RL6_Cache_Storage::cleanup(self::dir());
        // The old experimental cache had no owner marker. Only remove its exact guarded file format.
        $old=WP_CONTENT_DIR.'/cache/rl6-pages-'.get_current_blog_id();
        if (is_dir($old) && !is_link($old) && !is_link(dirname($old))) {
            foreach(glob($old.'/*.php')?:[] as $file) {
                if (!is_link($file) && is_file($file) && preg_match('~^[a-f0-9]{64}\.php$~D',basename($file)) && @file_get_contents($file,false,null,0,strlen(RL6_Cache_Storage::GUARD))===RL6_Cache_Storage::GUARD) @unlink($file);
            }
            @rmdir($old);
        }
        foreach([self::STATE,self::EPOCH] as $option)delete_option($option);
    }
}
