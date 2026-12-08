<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__.'/class-optimization-policy.php';

/** Phase 4B: typed, locally approved JS delivery. Never evaluate remote code. */
final class RL6_JS_Delivery
{
    const PLAN = 'rl6_js_delivery_plan';
    const DISCOVERY = 'rl6_js_discovery_paths';
    const INVENTORY = 'rl6_js_inventory';
    const DELAY = 'rl6_js_delay_enabled';
    const EXCLUSIONS = 'rl6_js_excluded_handles';
    const MAX_PAGES = 20;
    const MAX_GROUP = 12;
    const MAX_HANDLES = 128;
    const MAX_LIFETIME = 604800;
    private static $tags = [];
    private static $urls = [];
    private static $requested = [];
    private static $original = [];
    private static $cache_evidence = null;

    public static function init()
    {
        add_action('template_redirect', [__CLASS__, 'protect_cache'], 0);
        add_action('wp_print_scripts', ['RL6_Frontend', 'defer_scripts'], PHP_INT_MAX);
        // Core _wp_footer_scripts is normally attached at priority 10.
        add_action('wp_print_footer_scripts', ['RL6_Frontend', 'defer_scripts'], 9);
        add_filter('script_loader_tag', [__CLASS__, 'capture_tag'], PHP_INT_MAX, 3);
        // A structural site change can invalidate observed script behavior even if
        // a theme or plugin forgot to change its script version. Reapprove afterward.
        // Remote plans are bound to exact document/source digests: content edits keep
        // them (drift detection requests fresh evidence); code changes withdraw them.
        foreach (['save_post','deleted_post','trashed_post','untrashed_post','wp_update_nav_menu','customize_save_after'] as $hook) add_action($hook,[__CLASS__,'content_changed'],10,0);
        foreach (['switch_theme','activated_plugin','deactivated_plugin'] as $hook) add_action($hook,[__CLASS__,'code_changed'],10,0);
        add_action('upgrader_process_complete',[__CLASS__,'upgraded'],10,2);
    }
    public static function content_changed()
    {
        if (!class_exists('RL6_Optimization_Delivery') || !RL6_Optimization_Delivery::site_changed('js',false)) self::clear();
    }
    public static function code_changed()
    {
        if (!class_exists('RL6_Optimization_Delivery') || !RL6_Optimization_Delivery::site_changed('js',true)) self::clear();
    }
    public static function upgraded($upgrader=null,$extra=[])
    {
        if (class_exists('RL6_Optimization_Delivery') && RL6_Optimization_Delivery::self_upgrade($extra,$upgrader) && RL6_Optimization_Delivery::site_changed('js',false)) return;
        self::code_changed();
    }
    private static function handle_ok($h) { return is_string($h) && preg_match('/^[a-zA-Z0-9_.-]{1,100}$/D', $h) === 1; }
    private static function hex($h) { return is_string($h) && preg_match('/^[a-f0-9]{64}$/D', $h) === 1; }
    private static function path_ok($p)
    {
        return is_string($p) && strlen($p)<=512 && preg_match('~^/(?:[A-Za-z0-9_./-]*)$~D',$p) && strpos($p,'//')===false && !preg_match('~(?:^|/)\.{1,2}(?:/|$)~',$p);
    }
    private static function connected_key()
    {
        return hash('sha256', RL6_Settings::did().'|'.RL6_Settings::api_token().'|'.home_url('/'));
    }
    private static function valid_manifest($m)
    {
        if (!is_array($m) || array_diff(array_keys($m),['schema','did','revision','expires_at','pages']) || strlen(json_encode($m)?:str_repeat('x',131073))>131072 || ($m['schema']??null)!==1 || !is_string($m['did']??null) || $m['did']!==RL6_Settings::did() || !self::handle_ok($m['revision']??null) || !is_int($m['expires_at']??null) || $m['expires_at']<=time() || $m['expires_at']>time()+self::MAX_LIFETIME || !is_array($m['pages']??null) || count($m['pages'])>self::MAX_PAGES) return false;
        foreach($m['pages'] as $path=>$page) {
            if (!self::path_ok($path) || !is_array($page) || array_diff(array_keys($page),['defer','delay','cache_safe','action'])) return false;
            $seen=[]; $groups=$page['defer']??[]; $delay=$page['delay']??[];
            if (!is_array($groups)||!is_array($delay)||count($groups)>8||count($delay)>8) return false;
            if(array_key_exists('action',$page)&&($groups||$delay||isset($page['cache_safe'])||!self::valid_action($page['action'])))return false;
            foreach($groups as $group) {
                if (!is_array($group)||!$group||count($group)>self::MAX_GROUP) return false;
                foreach($group as $entry) {
                    if (!self::entry_ok($entry,false)||isset($seen[$entry['handle']])) return false;
                    $seen[$entry['handle']]=true;
                }
            }
            foreach($delay as $entry) {
                if (!self::entry_ok($entry,true)||isset($seen[$entry['handle']])) return false;
                $seen[$entry['handle']]=true;
            }
            if(array_key_exists('cache_safe',$page)&&!self::cache_approval_ok($page))return false;
        }
        return true;
    }
    /** Cache-safe approval is deliberately narrower than ordinary JS approval. */
    private static function cache_approval_ok($page)
    {
        $a=$page['cache_safe']??null;$delay=$page['delay']??[];
        if(!is_array($a)||array_diff(array_keys($a),['html_sha256','source_sha256','effective_csp_verified','invariant_registry_verified'])||
            !self::hex($a['html_sha256']??null)||($a['effective_csp_verified']??null)!==true||
            ($a['invariant_registry_verified']??null)!==true||!empty($page['defer'])||!$delay||
            !is_array($a['source_sha256']??null)||count($a['source_sha256'])!==count($delay))return false;
        foreach($delay as $e)if(!self::hex($a['source_sha256'][$e['handle']]??null))return false;
        return true;
    }
    private static function checked_source($url,$hash,&$budget)
    { return self::checked_source_bytes($url,$hash,$budget)!==null; }
    private static function checked_source_bytes($url,$hash,&$budget)
    {
        $url=self::local_url($url);if(!$url)return null;
        $path=wp_parse_url($url,PHP_URL_PATH);$prefix=rtrim((string)wp_parse_url(home_url('/'),PHP_URL_PATH),'/').'/';
        if(strpos($path,$prefix)!==0)return null;
        $rel=substr($path,strlen($prefix));if(!preg_match('~^(?:wp-content|wp-includes)/~',$rel))return null;
        clearstatcache(true);$root=realpath(ABSPATH);$file=realpath(rtrim(ABSPATH,'/\\').'/'.$rel);
        if(!$root||!$file||strpos($file,$root.DIRECTORY_SEPARATOR)!==0||!is_file($file)||!is_readable($file))return null;
        $size=@filesize($file);if(!is_int($size)||$size<1||$size>1048576||$size>$budget)return null;
        $bytes=@file_get_contents($file,false,null,0,$size+1);if(!is_string($bytes)||strlen($bytes)!==$size)return null;
        $budget-=$size;return hash_equals($hash,hash('sha256',$bytes))?$bytes:null;
    }
    private static function cache_sources_valid($page)
    {
        if(!self::cache_approval_ok($page))return false;
        $budget=8388608;$a=$page['cache_safe'];
        foreach($page['delay'] as $e){
            if(self::protected_script(['handle'=>$e['handle'],'src'=>self::local_url($e['url']),'flags'=>[]])||
                !self::checked_source($e['url'],$a['source_sha256'][$e['handle']],$budget))return false;
        }
        return true;
    }
    /** Revalidate a trusted snapshot approval; never infer invariance from a registry hash. */
    public static function late_cache_context($path)
    {
        try {
            $request=RL6_Cache_Storage::request($_SERVER,$_COOKIE,$_GET);
            if(!$request||$request['method']!=='GET'||$request['path']!==$path||$path!==RL6_Frontend::current_path()||
                !self::uncached_path($path)||self::discovering($path)||!self::eligible_request()||!self::delay_enabled()||
                !RL6_Optimization_Policy::permits('page_cache',$path)||headers_sent()||
                (http_response_code()&&http_response_code()!==200)||!RL6_Cache_Storage::headers_ok(headers_list()))return null;
            $home=wp_parse_url(home_url('/'));
            if(!is_array($home)||empty($home['host'])||strtolower($home['host'].(isset($home['port'])?':'.$home['port']:''))!==$request['host']||($home['scheme']??'')!==$request['scheme'])return null;
            // Veto callbacks depend on the live registry; cannot run them safely before rendering.
            if(!function_exists('has_filter')||has_filter('rl6_defer_script')||has_filter('rl6_delay_script'))return null;
            $m=self::manifest();$page=$m['pages'][$path]??null;
            if(!is_array($page)||!self::cache_approval_ok($page)||!self::page())return null;
            if(!self::cache_sources_valid($page))return null;
            $loader=@file_get_contents(__DIR__.'/js-delay-loader.js',false,null,0,8193);
            if(!is_string($loader)||!$loader||strlen($loader)>8192||stripos($loader,'</script')!==false)return null;
            return ['revision'=>hash('sha256',serialize([$m,self::connected_key(),$path,hash('sha256',$loader)])),
                'expires'=>$m['expires_at'],'features'=>['js_delay']];
        }catch(\Throwable $e){return null;}
    }
    public static function cache_hash_verified($context,$hash)
    {
        return is_array($context)&&is_string($hash)&&self::$cache_evidence!==null&&
            self::$cache_evidence['context']===$context&&hash_equals(self::$cache_evidence['output'],$hash);
    }
    private static function entry_ok($e,$delay)
    {
        return is_array($e) && !array_diff(array_keys($e),$delay?['handle','fingerprint','url']:['handle','fingerprint','source_sha256','predecessor_sha256']) && self::handle_ok($e['handle']??null) && self::hex($e['fingerprint']??null) && (!$delay || (is_string($e['url']??null) && self::local_url($e['url'])!==null)) && (!array_key_exists('source_sha256',$e)||self::hex($e['source_sha256'])) && (!array_key_exists('predecessor_sha256',$e)||self::hex($e['predecessor_sha256']));
    }
    /** Trusted PHP/admin integration point only. No public REST or AJAX write endpoint. */
    public static function install($manifest,$remote=null)
    {
        if (!RL6_Settings::is_connected() || !self::valid_manifest($manifest)) return false;
        $record=['connection'=>self::connected_key(),'manifest'=>$manifest];if($remote!==null)$record['remote_managed']=$remote;
        update_option(self::PLAN,$record,false);
        return get_option(self::PLAN) === $record;
    }
    /** Explicit trusted local clear; a remote revision is not silently reinstalled. */
    public static function clear()
    {
        if (class_exists('RL6_Optimization_Delivery')) RL6_Optimization_Delivery::local_clear('js');
        delete_option(self::PLAN);
    }
    private static function manifest()
    {
        $record=get_option(self::PLAN,[]);
        if(class_exists('RL6_Optimization_Delivery')&&!RL6_Optimization_Delivery::allows_record('js',$record))return null;
        if (!is_array($record)||!is_string($record['connection']??null)||!hash_equals(self::connected_key(),$record['connection'])||!self::valid_manifest($record['manifest']??null)) return null;
        return $record['manifest'];
    }
    private static function page()
    {
        $m=self::manifest();
        if (self::discovering(RL6_Frontend::current_path()) || !$m || !isset($m['pages'][RL6_Frontend::current_path()])) return null;
        $status=RL6_Status::get();
        if (!is_array($status)||empty($status['delivery_allowed'])||!empty($status['paused'])||($status['account_state']??'')==='suspended'||RL6_Page_Cache::verified_until($status)<=time()) return null;
        return $m['pages'][RL6_Frontend::current_path()];
    }
    private static function discovering($path)
    {
        $paths=class_exists('RL6_Optimization_Delivery')?RL6_Optimization_Delivery::discovery_paths('js'):get_option(self::DISCOVERY,[]);
        return is_array($paths)&&in_array($path,array_slice($paths,0,10),true);
    }
    private static function observing($path)
    {
        return class_exists('RL6_Optimization_Delivery')?in_array($path,RL6_Optimization_Delivery::inventory_paths('js'),true):self::discovering($path);
    }
    /** Exclude even stale/invalid instruction paths from HTML caching until explicitly cleared. */
    public static function uncached_path($path)
    {
        $r=get_option(self::PLAN,[]);
        return self::discovering($path)|| (is_array($r)&&isset($r['manifest']['pages'][$path]));
    }
    public static function protect_cache()
    {
        if (!self::uncached_path(RL6_Frontend::current_path())) return;
        if(RL6_Page_Cache::key(RL6_Status::get())!==null)return;
        if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE',true);
        if (!headers_sent() && function_exists('nocache_headers')) nocache_headers();
    }
    private static function eligible_request()
    {
        if (RL6_Optimization_Policy::advanced_reason()!==null||!RL6_Frontend::is_page_request()||is_404()||!RL6_Settings::is_connected()||RL6_Status::paused()||is_user_logged_in()||RL6_Frontend::page_excluded(RL6_Frontend::current_path())||!empty($_GET)||!empty($_COOKIE)||!empty($_SERVER['QUERY_STRING'])||!empty($_SERVER['HTTP_COOKIE'])||!empty($_SERVER['HTTP_AUTHORIZATION'])||!empty($_SERVER['HTTP_X_WP_NONCE'])||!empty($_SERVER['PHP_AUTH_USER'])) return false;
        $path=RL6_Frontend::current_path();
        if(!self::path_ok($path)||($_SERVER['REQUEST_URI']??'')!==$path||($_SERVER['REQUEST_METHOD']??'')!=='GET')return false;
        $home=wp_parse_url(home_url('/'));
        if(!is_array($home)||empty($home['host'])||strcasecmp($_SERVER['HTTP_HOST']??'', $home['host'].(isset($home['port'])?':'.$home['port']:''))!==0)return false;
        foreach(['REDIRECT_HTTP_AUTHORIZATION','PHP_AUTH_PW','PHP_AUTH_DIGEST','REMOTE_USER','HTTP_PROXY_AUTHORIZATION','HTTP_X_FORWARDED_USER','HTTP_X_REMOTE_USER','HTTP_X_AUTH_REQUEST_USER','HTTP_X_ORIGINAL_URL','HTTP_X_REWRITE_URL'] as $header) if(!empty($_SERVER[$header])) return false;
        foreach(['is_cart','is_checkout','is_account_page','is_wc_endpoint_url','post_password_required'] as $f) if(function_exists($f)&&$f()) return false;
        if(function_exists('is_singular')&&is_singular()&&(get_post_status(get_queried_object_id())!=='publish'||(string)get_post_field('post_password',get_queried_object_id())!==''))return false;
        return true;
    }
    private static function local_url($url)
    {
        if (!is_string($url)||$url===''||strlen($url)>2048||preg_match('~[\x00-\x20\x7f<>"\x27\\\\]~',$url)||strpos($url,'//')===0) return null;
        $p=wp_parse_url($url); $home=wp_parse_url(home_url('/'));
        if (!is_array($p)||!is_array($home)||empty($home['host'])||empty($p['path'])||$p['path'][0]!=='/'||!preg_match('~\.js$~iD',$p['path'])||isset($p['fragment'])||isset($p['user'])||isset($p['pass'])||preg_match('~%|//|(?:^|/)\.{1,2}(?:/|$)~',$p['path'])) return null;
        $scheme=strtolower($home['scheme']??''); if(!in_array($scheme,['http','https'],true)) return null;
        if (isset($p['host'])||isset($p['scheme'])||isset($p['port'])) {
            if (strtolower($p['scheme']??'')!==$scheme||strcasecmp($p['host']??'',$home['host'])!==0||($p['port']??($scheme==='https'?443:80))!==($home['port']??($scheme==='https'?443:80))) return null;
        }
        // Only ordinary local JS under WordPress's content/includes paths. No PHP endpoints.
        if (!preg_match('~/(?:wp-content|wp-includes)/[A-Za-z0-9_./@+-]+\.js$~iD',$p['path'])) return null;
        return $scheme.'://'.strtolower($home['host']).(isset($home['port'])?':'.$home['port']:'').$p['path'].(isset($p['query'])?'?'.$p['query']:'');
    }
    private static function dependencies($item)
    {
        $deps=$item->deps??[]; if (!is_array($deps)||count($deps)>self::MAX_HANDLES) return null;
        foreach($deps as $dep) if(!self::handle_ok($dep)) return null;
        return array_values(array_unique($deps));
    }
    private static function metadata($scripts,$handle)
    {
        if (!self::handle_ok($handle)||!isset($scripts->registered[$handle])) return null;
        $item=$scripts->registered[$handle]; $deps=self::dependencies($item);
        if ($deps===null) return null;
        $src=self::local_url($item->src??null); $group=(int)$scripts->get_data($handle,'group')===1?1:0;
        $flags=[];
        foreach(['strategy','before','after','data','conditional','type','textdomain','translations_path'] as $key) $flags[$key]=(bool)$scripts->get_data($handle,$key);
        $flags['textdomain']=$flags['textdomain']||!empty($item->textdomain);
        $version=$item->ver??null; if(!is_scalar($version)&&$version!==null) return null;
        $fingerprint=hash('sha256',serialize([$handle,$src,$version,$scripts->default_version??null,$deps,$group,$flags]));
        return ['handle'=>$handle,'src'=>$src,'alias'=>(isset($item->src)&&($item->src===false||$item->src===''))&&count($deps)>0,'version'=>$version,'default_version'=>$scripts->default_version??null,'deps'=>$deps,'group'=>$group,'flags'=>$flags,'fingerprint'=>$fingerprint];
    }
    private static function preload_safe($meta)
    {
        // Only a fetch hint: protected-by-name scripts may retain original execution.
        // Explicit exclusions and special attributes remain vetoes for all actions.
        return $meta && !empty($meta['src']) && !in_array(true,$meta['flags'],true) && !RL6_Optimization_Policy::exact_excluded(self::EXCLUSIONS,$meta['handle']);
    }
    private static function combine_safe($meta)
    {
        if(!self::preload_safe($meta))return false;
        return !preg_match('~(?:woocommerce|(?:^|[-_/])wc[-_/]|checkout|cart|payment|stripe|paypal|razorpay|consent|cookie|analytics|tracking|telemetry|gtag|gtm|tagmanager|pixel|facebook|captcha|contact.form|(?:^|[-_/])form[s]?[-_/.]|menu|navigation|beacon|rabbitloader|rabbit-loader|rl6[-_/])~i',$meta['handle'].' '.$meta['src']);
    }
    private static function protected_script($meta)
    {
        if (!$meta||!$meta['src']||in_array(true,$meta['flags'],true)) return true;
        if (RL6_Optimization_Policy::exact_excluded(self::EXCLUSIONS,$meta['handle'])) return true;
        // Conservative defaults: do not delay/defer platform, analytics, consent,
        // payment, navigation, forms or other essential integration scripts.
        return preg_match('~(?:^wp-|jquery|react|polyfill|woocommerce|(?:^|[-_/])wc[-_/]|checkout|cart|payment|stripe|paypal|razorpay|consent|cookie|analytics|tracking|telemetry|gtag|gtm|tagmanager|pixel|facebook|captcha|contact.form|(?:^|[-_/])form[s]?[-_/.]|menu|navigation|elementor|bootstrap|beacon|rabbitloader|rabbit-loader|rl6[-_/])~i',$meta['handle'].' '.$meta['src'])===1;
    }
    /** Discover complete queue closure; fail closed on missing/cyclic/oversized graphs. */
    private static function graph($scripts)
    {
        if (!is_array($scripts->registered??null)||count($scripts->registered)>2000) return null;
        $out=[]; $visiting=[];
        $visit=function($h) use (&$visit,&$out,&$visiting,$scripts) {
            if (!is_string($h)) return false;
            $h=explode('?',$h,2)[0];
            if (isset($out[$h])) return true;
            if (isset($visiting[$h])||count($out)+count($visiting)>=self::MAX_HANDLES) return false;
            $m=self::metadata($scripts,$h); if (!$m) return false;
            $visiting[$h]=true;
            foreach($m['deps'] as $d) if(!$visit($d)) return false;
            unset($visiting[$h]); $out[$h]=$m; return true;
        };
        foreach(array_unique(array_merge((array)$scripts->queue,(array)$scripts->in_footer,(array)$scripts->done)) as $h) if(!$visit($h)) return null;
        return $out;
    }
    private static function dependents($scripts,$handle)
    {
        $out=[];
        foreach($scripts->registered as $h=>$item) {
            $deps=self::dependencies($item); if($deps===null) return null;
            if(in_array($handle,$deps,true)) $out[]=$h;
        }
        return $out;
    }
    private static function approved($scripts,$meta,$entry)
    {
        return $meta&&!self::protected_script($meta)&&hash_equals($meta['fingerprint'],$entry['fingerprint'])&&apply_filters('rl6_defer_script',true,$meta['handle'],$scripts->registered[$meta['handle']])===true;
    }
    private static function blocking_node($m)
    {
        return is_array($m)&&!in_array(true,$m['flags'],true)&&($m['src']||!empty($m['alias']));
    }
    private static function blocking_chain($graph,$h,$location,$selected,&$visiting,&$verified)
    {
        if(isset($verified[$h]))return true;
        $m=$graph[$h]??null;
        if(isset($visiting[$h])||in_array($h,$selected,true)||!self::blocking_node($m)||$m['group']>$location)return false;
        $visiting[$h]=true;
        foreach($m['deps'] as $dep)if(!self::blocking_chain($graph,$dep,$location,$selected,$visiting,$verified))return false;
        unset($visiting[$h]);$verified[$h]=true;return true;
    }
    private static function group_ok($scripts,$graph,$group,$footer,&$budget,$late=false)
    {
        $handles=array_column($group,'handle'); $location=null;$visiting=[];$verified=[];
        foreach($group as $e) {
            $h=$e['handle']; $m=$graph[$h]??null;
            if (!self::approved($scripts,$m,$e)||(!$late&&in_array($h,(array)$scripts->done,true))) return false;
            // Generated plans bind the reviewed response bytes to the current local script.
            // Legacy explicitly approved manifests remain compatible.
            if(isset($e['source_sha256'])&&!self::checked_source($m['src'],$e['source_sha256'],$budget))return false;
            if ($location!==null && $location!==$m['group']) return false;
            $location=$m['group']; if (($footer?1:0)!==$location) return false;
            $reverse=self::dependents($scripts,$h); if($reverse===null||array_diff($reverse,$handles)) return false;
            // Blocking predecessors outside the selected group may stay original.
            // Never assume an async or separately deferred dependency has executed.
            foreach($m['deps'] as $dep) {
                if (in_array($dep,$handles,true)) continue;
                if(!self::blocking_chain($graph,$dep,$location,$handles,$visiting,$verified))return false;
            }
        }
        $boundary=[];
        foreach(array_keys($verified) as $h)$boundary[]=$h.':'.$graph[$h]['fingerprint'];
        sort($boundary,SORT_STRING);$digest=$boundary?hash('sha256',implode("\n",$boundary)):'';
        foreach($group as $e){
            // New source-bound automatic plans must also bind any unchanged ancestors.
            if(isset($e['source_sha256'])||isset($e['predecessor_sha256'])){
                if(($e['predecessor_sha256']??'')!==$digest)return false;
            }
        }
        return true;
    }
    private static function native_group($scripts,$group)
    {
        $changed=[];
        try {
            foreach($group as $e) {
                $h=$e['handle'];
                self::$original[$h]=self::metadata($scripts,$h);
                $changed[]=$h;
                if (!wp_script_add_data($h,'strategy','defer')) throw new RuntimeException('native_strategy_declined');
            }
        } catch (\Throwable $e) {
            foreach($changed as $done) { unset($scripts->registered[$done]->extra['strategy']); unset(self::$original[$done]); }
            return;
        }
        foreach($changed as $h) self::$requested[$h]='defer';
        if($changed) RL6_Optimization_Policy::observe('js_defer','strategy_requested',count($changed));
    }
    public static function defer_scripts()
    {
        // Existing toggle is permission to apply approved instructions, not a broad
        // opt-in to guess at scripts. No hardcoded host or automatic footer fallback.
        if (!self::defer_enabled()||version_compare(get_bloginfo('version'),'6.3','<')||!self::uncached_path(RL6_Frontend::current_path())||!self::eligible_request()) return;
        $page=self::page(); if(empty($page['defer']))return;
        $scripts=wp_scripts();
        $footer=function_exists('current_filter')&&current_filter()==='wp_print_footer_scripts';
        $budget=8388608;
        foreach($page['defer'] as $group) {
            $graph=self::graph($scripts); if($graph===null) return;
            if(self::group_ok($scripts,$graph,$group,$footer,$budget)) self::native_group($scripts,$group);
        }
    }
    private static function defer_enabled(){ $local=RL6_Settings::pref('defer_js');return RL6_Optimization_Policy::permits('js_defer')&&(class_exists('RL6_Optimization_Delivery')?RL6_Optimization_Delivery::remote_preference('js','js_defer',$local):$local);}
    private static function delay_enabled()
    {
        return RL6_Optimization_Policy::permits('js_delay') && (class_exists('RL6_Optimization_Delivery')?RL6_Optimization_Delivery::remote_preference('js','js_delay',(string)get_option(self::DELAY,'0')==='1'):(string)get_option(self::DELAY,'0')==='1') && version_compare(get_bloginfo('version'),'6.3','>=');
    }
    private static function delay_entry($handle)
    {
        $page=self::page(); foreach($page['delay']??[] as $e) if($e['handle']===$handle) return $e;
        return null;
    }
    private static function delay_ok($scripts,$e)
    {
        $m=self::metadata($scripts,$e['handle']);
        return self::approved($scripts,$m,$e)&&$m['group']===1&&!$m['deps']&&self::dependents($scripts,$e['handle'])===[]&&apply_filters('rl6_delay_script',true,$e['handle'],$scripts->registered[$e['handle']])===true;
    }
    /** Exact classic WP tag, no custom attributes, inline content, nonce or integrity. */
    private static function plain_tag($tag,$handle,$url)
    {
        if(!is_string($tag)||strlen($tag)>4096||!preg_match('~^\s*<script\b([^<>]*)>\s*</script\s*>\s*$~iD',$tag,$m)) return false;
        $a=[];$rest=$m[1];
        while(trim($rest)!=='') {
            if(!preg_match('~^\s+([a-zA-Z][a-zA-Z0-9_-]*)\s*=\s*(?:"([^"<>]*)"|\x27([^\x27<>]*)\x27)~',$rest,$p)) return false;
            $k=strtolower($p[1]);if(isset($a[$k])||!in_array($k,['src','id','type'],true)) return false;
            $a[$k]=html_entity_decode(isset($p[3])?$p[3]:$p[2],ENT_QUOTES|ENT_HTML5,'UTF-8');$rest=substr($rest,strlen($p[0]));
        }
        return ($a['id']??'')===$handle.'-js'&&self::local_url($a['src']??null)===$url&&(!isset($a['type'])||in_array(strtolower($a['type']),['text/javascript','application/javascript'],true));
    }
    public static function capture_tag($tag,$handle,$src)
    {
        try {
            // Native WordPress can decline a requested strategy. Count actual emitted defer, not just intent.
            if((self::$requested[$handle]??null)==='defer'&&class_exists('WP_HTML_Tag_Processor')){
                $parser=new WP_HTML_Tag_Processor($tag);
                if($parser->next_tag('SCRIPT')&&$parser->get_attribute('src')!==null&&$parser->get_attribute('defer')!==null&&$parser->get_attribute('async')===null)RL6_Optimization_Policy::observe('js_defer','markup_emitted',1);
            }
            return self::capture($tag,$handle,$src);
        } catch (\Throwable $e) { return $tag; }
    }
    private static function capture($tag,$handle,$src)
    {
        $path=RL6_Frontend::current_path();
        $discover=self::observing($path); $delay=self::delay_enabled()&&self::uncached_path($path);
        if((!$discover&&!$delay)||!self::handle_ok($handle)||!self::eligible_request()) return $tag;
        $url=self::local_url(is_string($src)?html_entity_decode($src,ENT_QUOTES|ENT_HTML5,'UTF-8'):null);
        if($discover&&$url&&count(self::$urls)<self::MAX_HANDLES) self::$urls[$handle]=$url;
        if($delay&&array_key_exists($handle,self::$tags)) { self::$tags[$handle]=null; return $tag; }
        if(!$delay||!($e=self::delay_entry($handle))||!$url||$url!==self::local_url($e['url'])||!self::plain_tag($tag,$handle,$url)) return $tag;
        $scripts=wp_scripts(); if(!self::delay_ok($scripts,$e)) return $tag;
        self::$tags[$handle]=['tag'=>trim($tag),'url'=>$url,'entry'=>$e];
        return $tag;
    }
    /** Record bounded local inventory for later API integration; only on opted-in paths. */
    public static function save_inventory()
    {
        $path=RL6_Frontend::current_path(); if(!self::observing($path)||!self::eligible_request()) return;
        $scripts=wp_scripts();$graph=self::graph($scripts);if($graph===null)return;
        $out=[];
        foreach($graph as $h=>$m) {
            $m=self::$original[$h]??$m;
            $m['url']=self::$urls[$h]??null;
            $m['protected']=self::protected_script($m);
            $m['preload_safe']=!empty($m['url'])&&self::preload_safe($m);
            $m['combine_safe']=!empty($m['url'])&&self::combine_safe($m);
            $m['blocking']=self::blocking_node($m)&&(!empty($m['alias'])?empty($m['url']):!empty($m['url']));
            $m['dependents']=self::dependents($scripts,$h);
            $m['requested']=self::$requested[$h]??null;
            $out[]=$m;
        }
        $all=get_option(self::INVENTORY,[]);if(!is_array($all))$all=[];
        $connection=self::connected_key();
        if(get_option('rl6_js_inventory_connection','')!==$connection){$all=[];delete_option(self::INVENTORY);update_option('rl6_js_inventory_connection',$connection,false);if(get_option('rl6_js_inventory_connection','')!==$connection)return;}
        $all=array_intersect_key($all,array_flip(array_filter(array_slice((array)(class_exists('RL6_Optimization_Delivery')?RL6_Optimization_Delivery::inventory_paths('js'):get_option(self::DISCOVERY,[])),0,10),'is_string')));
        $row=['scripts'=>$out];$oldRow=$all[$path]??[];$captured=$oldRow['captured_at']??0;unset($oldRow['captured_at']);if($oldRow===$row&&is_int($captured)&&time()-$captured<300)return;$row['captured_at']=time();
        $all[$path]=$row;if(strlen(json_encode($all)?:str_repeat('x',262145))<=262144)update_option(self::INVENTORY,$all,false);
    }
    private static function csp_or_unsafe($html)
    {
        if(headers_sent()||preg_match('~<\s*(?:base|form)\b|\bcontent-security-policy\b|<script\b[^>]*\bnonce\s*=~i',$html))return true;
        foreach(headers_list() as $h) if(preg_match('~^(?:content-security-policy(?:-report-only)?|x-content-security-policy|x-webkit-csp):~i',$h))return true;
        return false;
    }
    /** Locate only real body script tags. Skip comments, raw text and template/foreign containers. */
    private static function body_scripts($html,$include_head=false)
    {
        $found=[];$pos=0;$body=false;$head=false;$protected=[];$raw=['script','style','textarea','title','noscript','xmp','iframe','noembed','noframes'];
        while(($start=strpos($html,'<',$pos))!==false) {
            if(substr($html,$start,4)==='<!--') {
                $end=strpos($html,'-->',$start+4);$alt=strpos($html,'--!>',$start+4);
                if($end===false||($alt!==false&&$alt<$end)||substr($html,$start,5)==='<!-->')return null;
                $pos=$end+3;continue;
            }
            if(preg_match('~\G<!DOCTYPE\s+html\s*>~i',$html,$d,0,$start)){$pos=$start+strlen($d[0]);continue;}
            if(!preg_match('~\G<(/?)([a-z][a-z0-9:_-]*)(?=[\t\n\f\r />])(?:"[^"]*"|\x27[^\x27]*\x27|[^<>"\x27])*+>~i',$html,$m,0,$start))return null;
            $end=$start+strlen($m[0]);$name=strtolower($m[2]);$closing=$m[1]==='/';
            if($name==='plaintext')return null;
            if($name==='body'&&!$protected)$body=!$closing;
            if($name==='head'&&!$protected)$head=!$closing;
            if(!$closing&&in_array($name,$raw,true)) {
                if(!preg_match('~</'.preg_quote($name,'~').'[\t\n\f\r ]*>~i',$html,$close,PREG_OFFSET_CAPTURE,$end))return null;
                $inside=substr($html,$end,$close[0][1]-$end);if($name==='script'&&strpos($inside,'<!--')!==false)return null;
                $end=$close[0][1]+strlen($close[0][0]);
                if(($body||($include_head&&$head))&&!$protected&&$name==='script')$found[]=[$start,substr($html,$start,$end-$start)];
            }elseif(in_array($name,['template','svg','math','pre','listing'],true)) {
                if(!$closing && substr(rtrim($m[0]),-2)!=='/>')$protected[]=$name;
                elseif($closing){if(!$protected||end($protected)!==$name)return null;array_pop($protected);}
            }
            $pos=$end;
        }
        return $protected?null:$found;
    }
    private static function valid_action($a)
    {
        if(!is_array($a)||array_diff(array_keys($a),['kind','entries','output_sha256','document_sha256','preload','predecessor_sha256','leaf_action'])||!in_array($a['kind']??null,['js_delay','js_async','js_preload','js_combine','js_defer'],true)||!is_array($a['entries']??null))return false;
        if(!is_array($a['document_sha256']??null)||count($a['document_sha256'])<1||count($a['document_sha256'])>2)return false;foreach($a['document_sha256'] as $sha)if(!self::hex($sha))return false;
        if(array_key_exists('leaf_action',$a)&&($a['leaf_action']!==true||!in_array($a['kind'],['js_async','js_delay'],true)))return false;
        $n=count($a['entries']);$combined=$a['kind']==='js_combine';$defer=$a['kind']==='js_defer';
        if($defer){if($n<1||$n>12||isset($a['output_sha256'])||(isset($a['predecessor_sha256'])&&!self::hex($a['predecessor_sha256'])))return false;}
        elseif((isset($a['predecessor_sha256'])&&(!in_array($a['kind'],['js_async','js_delay'],true)||!self::hex($a['predecessor_sha256'])))||($combined&&($n<2||$n>4||!self::hex($a['output_sha256']??null)))||(!$combined&&($n!==1||isset($a['output_sha256']))))return false;
        if(array_keys($a['entries'])!==range(0,$n-1))return false;
        $seen=[];
        foreach($a['entries'] as $e){
            if(!is_array($e)||array_diff(array_keys($e),['handle','fingerprint','url','source_sha256','tag_sha256'])||!self::handle_ok($e['handle']??null)||isset($seen[$e['handle']])||!self::hex($e['fingerprint']??null)||!self::hex($e['source_sha256']??null)||!self::hex($e['tag_sha256']??null)||self::local_url($e['url']??null)!==($e['url']??null))return false;
            $seen[$e['handle']]=true;
        }
        if(array_key_exists('preload',$a)){
            $hint=$a['preload'];if($a['kind']==='js_preload'||!is_array($hint)||!self::valid_action(['kind'=>'js_preload','entries'=>[$hint],'document_sha256'=>$a['document_sha256']]))return false;
            if(isset($seen[$hint['handle']]))return false;foreach($a['entries'] as $entry)if($entry['url']===$hint['url'])return false;
        }
        return true;
    }
    /** The approved output is recomputed from local files, never remote JS text. */
    private static function combined_url($bytes,$sha)
    {
        if(strlen($bytes)>1048576||!hash_equals($sha,hash('sha256',$bytes)))return null;
        $uploads=wp_get_upload_dir();$base=RL6_Assets::secure_upload_url($uploads['baseurl']??'');
        if(!empty($uploads['error'])||rtrim($base,'/')!==rtrim(home_url('/wp-content/uploads'),'/')||empty($uploads['basedir']))return null;
        $dir=rtrim($uploads['basedir'],'/\\').'/rl6-assets';
        if(!is_dir($dir)&&!wp_mkdir_p($dir))return null;
        $parent=realpath($uploads['basedir']);$real=realpath($dir);
        if(!$parent||!$real||strpos($real,$parent.DIRECTORY_SEPARATOR)!==0)return null;
        $dest=$real.'/'.$sha.'.js';
        if(is_link($dest))return null;
        if(!is_file($dest)){
            if(count((array)glob($real.'/*.js'))>=200)return null;
            $tmp=@tempnam($real,'rl6-');if(!$tmp)return null;
            if(@file_put_contents($tmp,$bytes,LOCK_EX)!==strlen($bytes)||!@rename($tmp,$dest)){@unlink($tmp);return null;}
            @chmod($dest,0644);
        }
        if(!is_file($dest)||@filesize($dest)!==strlen($bytes)||!hash_equals($sha,(string)@hash_file('sha256',$dest)))return null;
        return rtrim($base,'/').'/rl6-assets/'.$sha.'.js';
    }
    private static function inert_tag($tag)
    {
        // Only a literal, recognized data block. Unknown/custom script types are barriers.
        return preg_match('~^<script\s+type\s*=\s*(["\x27])(?:application/(?:ld\+json|json)|text/(?:template|x-template))\1\s*>~i',$tag)===1;
    }
    private static function action_unsafe($html,$kind)
    {
        if(headers_sent()||preg_match('~<\s*base\b|\bcontent-security-policy\b|<script\b[^>]*\bnonce\s*=~i',$html))return true;
        if(in_array($kind,['js_async','js_delay'],true)&&preg_match('~<\s*form\b~i',$html))return true;
        foreach(headers_list() as $h){
            if(!preg_match('~^(?:content-security-policy(?:-report-only)?|x-content-security-policy|x-webkit-csp):\s*(.*)$~i',$h,$m))continue;
            if(!preg_match('~^content-security-policy:~i',$h))return true;
            foreach(explode(';',$m[1]) as $directive)if(!in_array(strtolower(trim($directive)),['','upgrade-insecure-requests','block-all-mixed-content'],true))return true;
        }
        return false;
    }
    public static function apply_action($html)
    {
        if(!is_string($html)||strlen($html)>4194304||!self::eligible_request()||!self::uncached_path(RL6_Frontend::current_path()))return $html;
        $page=self::page();$a=$page['action']??null;if(!self::valid_action($a))return $html;
        $primary=self::action_edit($html,$a);if($primary===null)return $html;
        $edits=$primary['edits'];$observed=[$primary];
        if(isset($a['preload'])){
            $hint=self::action_edit($html,['kind'=>'js_preload','entries'=>[$a['preload']],'document_sha256'=>$a['document_sha256']]);
            if($hint===null)return $html;
            $h=$hint['edits'][0];foreach($edits as $p)if($h[0]>=$p[0]&&$h[0]<=$p[0]+$p[1])return $html;
            $edits[]=$h;$observed[]=$hint;
        }
        usort($edits,function($a,$b){return $b[0]<=>$a[0];});
        $out=$html;foreach($edits as $e)$out=substr_replace($out,$e[2],$e[0],$e[1]);
        if($out!==$html)foreach($observed as $e)RL6_Optimization_Policy::observe($e['kind'],'markup_emitted',$e['count']);
        return $out;
    }
    private static function action_edit($html,$a)
    {
        if(self::action_unsafe($html,$a['kind']??null))return null;
        if(!self::valid_action($a)||!in_array(hash('sha256',$html),$a['document_sha256'],true)||!RL6_Optimization_Policy::permits($a['kind']))return null;
        if(!class_exists('RL6_Optimization_Delivery')||!RL6_Optimization_Delivery::remote_preference('js',$a['kind'],$a['kind']==='js_delay'&&(string)get_option(self::DELAY,'0')==='1'))return null;
        $scripts=wp_scripts();$kind=$a['kind'];$leaf=($a['leaf_action']??false)===true;$tokens=self::body_scripts($html,$leaf||in_array($kind,['js_preload','js_defer','js_combine'],true));$graph=self::graph($scripts);if($tokens===null||$graph===null)return null;
        if($kind==='js_defer'||$leaf||isset($a['predecessor_sha256'])){
            $group=[];foreach($a['entries'] as $e){$x=['handle'=>$e['handle'],'fingerprint'=>$e['fingerprint'],'source_sha256'=>$e['source_sha256']];if(isset($a['predecessor_sha256']))$x['predecessor_sha256']=$a['predecessor_sha256'];$group[]=$x;}
            $checkBudget=8388608;$firstMeta=$graph[$group[0]['handle']]??null;if(!$firstMeta||!self::group_ok($scripts,$graph,$group,$firstMeta['group']===1,$checkBudget,true))return null;
        }
        $rows=[];$budget=4194304;$combineGroup=null;
        foreach($a['entries'] as $e){
            $h=$e['handle'];$url=$e['url'];$m=self::metadata($scripts,$h);
            if((self::$urls[$h]??null)!==$url||!$m||!hash_equals($m['fingerprint'],$e['fingerprint']))return null;
            if($kind==='js_preload'){
                if(!self::preload_safe($m)||apply_filters('rl6_defer_script',true,$h,$scripts->registered[$h])!==true)return null;
            }elseif($kind==='js_combine'){
                if(!self::combine_safe($m)||apply_filters('rl6_defer_script',true,$h,$scripts->registered[$h])!==true||($combineGroup!==null&&$combineGroup!==$m['group']))return null;
                $combineGroup=$m['group'];
            }else{
                if(!self::approved($scripts,$m,$e)||($kind!=='js_defer'&&!$leaf&&$m['group']!==1))return null;
                if(!in_array($kind,['js_combine','js_defer'],true)&&((!isset($a['predecessor_sha256'])&&$m['deps'])||self::dependents($scripts,$h)!==[]))return null;
            }
            if(apply_filters('rl6_'.$a['kind'].'_script',true,$h,$scripts->registered[$h])!==true)return null;
            $matches=[];foreach($tokens as $idx=>$t)if(hash_equals($e['tag_sha256'],hash('sha256',$t[1]))&&self::plain_tag($t[1],$h,$url))$matches[]=[$idx,$t];
            if(count($matches)!==1||substr_count($html,$matches[0][1][1])!==1)return null;
            $bytes=self::checked_source_bytes($url,$e['source_sha256'],$budget);if($bytes===null)return null;
            $rows[]=['idx'=>$matches[0][0],'offset'=>$matches[0][1][0],'tag'=>$matches[0][1][1],'url'=>$url,'handle'=>$h,'bytes'=>$bytes];
        }
        $first=$rows[0];$kind=$a['kind'];
        if($kind==='js_defer'){
            $edits=[];foreach($rows as $r)$edits[]=[$r['offset'],strlen($r['tag']),substr_replace($r['tag'],' defer',7,0)];
            return ['edits'=>$edits,'kind'=>$kind,'count'=>count($rows)];
        }
        if($kind==='js_async'||$kind==='js_delay'){
            foreach(array_slice($tokens,$first['idx']+1) as $t){
                if(self::inert_tag($t[1])||(class_exists('RL6_Beacon')&&$t[1]===RL6_Beacon::script(RL6_Frontend::current_path())))continue;
                if(!$leaf)return null;
                // Non-terminal leaves may cross only known classic external tags.
                $known=false;foreach(self::$urls as $handle=>$url){if(self::plain_tag($t[1],$handle,$url)){$known=true;break;}}
                if(!$known)return null;
            }
            if($kind==='js_async')$tag=substr_replace($first['tag'],' async',7,0);
            else {
                if($leaf||isset($a['predecessor_sha256'])){if(!self::delay_enabled()||apply_filters('rl6_delay_script',true,$first['handle'],$scripts->registered[$first['handle']])!==true)return null;}elseif(!self::delay_ok($scripts,$a['entries'][0]))return null;
                $loader=@file_get_contents(__DIR__.'/js-delay-loader.js');if(!is_string($loader)||strlen($loader)>8192||stripos($loader,'</script')!==false)return null;
                $args=json_encode([$first['url'],$first['handle'].'-js'],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES);if(!is_string($args))return null;
                $tag='<script>('.$loader.').apply(null,'.$args.');</script>';
            }
            $edit=[$first['offset'],strlen($first['tag']),$tag];
        }elseif($kind==='js_preload'){
            if(preg_match('~<link\b(?=[^>]*\brel\s*=\s*["\x27]?preload\b)(?=[^>]*\bas\s*=\s*["\x27]?script\b)[^>]*>~i',$html)||preg_match_all('~</head>~i',$html,$heads,PREG_OFFSET_CAPTURE)!==1)return null;
            $tag='<link rel="preload" as="script" href="'.htmlspecialchars($first['url'],ENT_QUOTES|ENT_HTML5,'UTF-8').'">';
            $edit=[min($heads[0][0][1],$first['offset']),0,$tag];
        }else{
            $last=$first;$joined=$first['bytes']."\n;\n";
            foreach(array_slice($rows,1) as $r){
                $end=$last['offset']+strlen($last['tag']);
                if($r['idx']!==$last['idx']+1||$r['offset']<$end||trim(substr($html,$end,$r['offset']-$end))!=='')return null;
                $joined.=$r['bytes']."\n;\n";$last=$r;
            }
            $url=self::combined_url($joined,$a['output_sha256']);if($url===null)return null;
            $tag='<script src="'.htmlspecialchars($url,ENT_QUOTES|ENT_HTML5,'UTF-8').'"></script>';
            $edit=[$first['offset'],$last['offset']+strlen($last['tag'])-$first['offset'],$tag];
        }
        return ['edits'=>[$edit],'kind'=>$kind,'count'=>count($rows)];
    }

    public static function apply_delay($html)
    {
        self::$cache_evidence=null;
        if(!self::$tags||!self::delay_enabled()||!self::eligible_request()||!is_string($html)||strlen($html)>4194304||self::csp_or_unsafe($html))return $html;
        $loader=@file_get_contents(__DIR__.'/js-delay-loader.js');if(!is_string($loader)||strlen($loader)>8192||stripos($loader,'</script')!==false)return $html;
        $scripts=wp_scripts();$graph=self::graph($scripts);$tokens=self::body_scripts($html);if($tokens===null||$graph===null)return $html;
        $input_hash=hash('sha256',$html);$page=self::page();
        if(isset($page['cache_safe'])&&(!hash_equals($page['cache_safe']['html_sha256'],$input_hash)||!self::cache_sources_valid($page)))return $html;
        $replacements=[];
        foreach(self::$tags as $h=>$t) {
            if(!$t||!isset($graph[$h])||!($e=self::delay_entry($h))||$e!==$t['entry']||!self::delay_ok($scripts,$e))continue;
            $matches=[];foreach($tokens as $token)if($token[1]===$t['tag'])$matches[]=$token;
            if(count($matches)!==1||substr_count($html,$t['tag'])!==1)continue;
            $args=json_encode([$t['url'],$h.'-js'],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES);
            if(!is_string($args))continue;
            $replacements[]=[$matches[0][0],strlen($t['tag']),'<script>('.$loader.').apply(null,'.$args.');</script>'];
        }
        usort($replacements,static function($a,$b){return $b[0]<=>$a[0];});
        foreach($replacements as $r)$html=substr_replace($html,$r[2],$r[0],$r[1]);
        if($replacements) RL6_Optimization_Policy::observe('js_delay','markup_emitted',count($replacements));
        if($replacements&&isset($page['cache_safe'])&&count($replacements)===count($page['delay'])&&
            hash_equals($page['cache_safe']['html_sha256'],$input_hash)){
            $context=self::late_cache_context(RL6_Frontend::current_path());
            if($context!==null)self::$cache_evidence=['context'=>$context,'output'=>hash('sha256',$html)];
        }
        return $html;
    }
}
