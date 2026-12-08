<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__.'/class-cache-storage.php';

/** Local deny-only policy. Does not grant entitlement or authorize manifests. */
final class RL6_Optimization_Policy
{
    const OPTION = 'rl6_optimization_policy';
    const REMOTE_OPTION = 'rl6_remote_optimization_policy';
    const REPORTED_OPTION = 'rl6_reported_optimization_policy_revision';
    const SCHEMA = 1;
    private static $observations = [];
    private static $change_count = 0;
    public static function registry()
    {
        return [
            'image_cdn'=>'cdn','image_optimization'=>'cdn','image_dimensions'=>'dims',
            'lazy_loading'=>'lazy','image_preload'=>'preload','iframe_lazy'=>'iframes',
            'css_background'=>'cssbg','font_optimization'=>'fonts','preconnect'=>'preconnect','wp_extras'=>'wpextras',
            'html_minify'=>'html_minify','css_minify'=>'css_minify','js_minify'=>'js_minify',
            'font_preload'=>'font_preload','js_defer'=>'defer_js','js_delay'=>'rl6_js_delay_enabled','js_combine'=>'js_combine','js_async'=>'js_async','js_preload'=>'js_preload',
            'critical_css'=>'critical_css','async_css'=>'async_css','css_combine'=>'css_combine',
            'remove_unused_css'=>'remove_unused_css','page_cache'=>'page_cache','browser_cache'=>'browser_cache',
        ];
    }
    private static function valid($p)
    {
        if (!is_array($p)||array_diff(array_keys($p),['schema','emergency','disabled','paths'])||($p['schema']??null)!==self::SCHEMA||!is_bool($p['emergency']??null)||!is_array($p['disabled']??null)||count($p['disabled'])>count(self::registry())) return false;
        if ($p['disabled'] && array_keys($p['disabled'])!==range(0,count($p['disabled'])-1)) return false;
        foreach($p['disabled'] as $k) if (!is_string($k)||!isset(self::registry()[$k])) return false;
        if(count(array_unique($p['disabled']))!==count($p['disabled']))return false;
        if(!array_key_exists('paths',$p))return true;
        if(!is_array($p['paths'])||count($p['paths'])>100)return false;
        foreach($p['paths'] as $path=>$keys){
            if(!RL6_Cache_Storage::path_ok($path)||!is_array($keys)||!$keys||count($keys)>count(self::registry())||array_keys($keys)!==range(0,count($keys)-1))return false;
            foreach($keys as $key)if(!is_string($key)||!isset(self::registry()[$key])||$key==='browser_cache')return false;
            if(count(array_unique($keys))!==count($keys))return false;
        }
        return true;
    }
    public static function local_policy()
    {
        $p=get_option(self::OPTION,null);
        if ($p===null) return ['schema'=>self::SCHEMA,'emergency'=>false,'disabled'=>[]];
        // A malformed persisted policy is not permission to optimize.
        return self::valid($p)?$p:['schema'=>self::SCHEMA,'emergency'=>true,'disabled'=>[]];
    }
    /** Remote policy is a separate deny-only overlay. Local vetoes cannot be
     * cleared by a dashboard update. A legacy API without this field leaves the
     * last accepted remote overlay in place. */
    private static function normalize_remote($wire)
    {
        if(!is_array($wire)||array_diff(array_keys($wire),['schema','revision','emergency','disabled','paths'])||
            !is_int($wire['revision']??null)||$wire['revision']<0||$wire['revision']>2147483647)return null;
        $p=$wire;unset($p['revision']);
        if(!self::valid($p))return null;
        $p['paths']=$p['paths']??[];
        foreach($p['paths'] as $path=>&$keys){if(strpos($path,'%')!==false)return null;sort($keys,SORT_STRING);}unset($keys);
        ksort($p['paths'],SORT_STRING);sort($p['disabled'],SORT_STRING);
        return ['schema'=>self::SCHEMA,'revision'=>$wire['revision'],'emergency'=>$p['emergency'],'disabled'=>$p['disabled'],'paths'=>$p['paths']];
    }
    private static function remote_record()
    {
        $r=get_option(self::REMOTE_OPTION,null);
        if($r===null)return null;
        if(!is_array($r)||!is_string($r['did']??null))return false;
        if($r['did']!==RL6_Settings::did())return null;
        return self::normalize_remote($r['policy']??null)??false;
    }
    public static function remote_revision()
    {
        $r=self::remote_record();return is_array($r)?$r['revision']:null;
    }
    public static function page_feature_state($feature,$path,$prefs,$excluded=false,$paused=false)
    {
        $registry=self::registry();$pref=$registry[$feature]??null;$p=self::policy();$local=self::local_policy();$revision=self::remote_revision();
        if($excluded)return ['state'=>'excluded','label'=>'Page excluded','enabled'=>false,'denied'=>false,'editable'=>false];
        if($paused)return ['state'=>'unavailable','label'=>'Site paused','enabled'=>false,'denied'=>false,'editable'=>false];
        if($revision===null)return ['state'=>'unavailable','label'=>'Policy unavailable','enabled'=>false,'denied'=>false,'editable'=>false];
        if($local['emergency']||in_array($feature,$local['disabled'],true)||in_array($feature,$local['paths'][$path]??[],true))return ['state'=>'unavailable','label'=>'Denied by local policy','enabled'=>false,'denied'=>false,'editable'=>false];
        if($p['emergency']||in_array($feature,$p['disabled'],true))return ['state'=>'unavailable','label'=>'Denied by policy','enabled'=>false,'denied'=>false,'editable'=>false];
        $denied=in_array($feature,$p['paths'][$path]??[],true);
        $ack=get_option(self::REPORTED_OPTION,[]);$reported=is_array($ack)&&($ack['did']??null)===RL6_Settings::did()&&($ack['revision']??null)===$revision;
        if($denied)return ['state'=>$reported?'explicit_disabled':'pending','label'=>$reported?'Disabled for this page':'Requested off · awaiting sync','enabled'=>false,'denied'=>true,'editable'=>true];
        if($feature==='image_optimization')return ['state'=>'unavailable','label'=>'Not reported','enabled'=>false,'denied'=>false,'editable'=>false];
        $site_on=$pref!==null&&!empty($prefs[$pref])&&($pref!=='cssbg'||!empty($prefs['cdn']));
        if(class_exists('RL6_Optimization_Delivery')&&in_array($feature,array_merge(RL6_Optimization_Delivery::JS_FEATURES,['critical_css','async_css']),true)){
            $c=RL6_Optimization_Delivery::config();$site_on=is_array($c)&&($c['desired'][$feature]??false)===true;
            if($feature==='js_defer'&& !is_array($c)){$stored=get_option(RL6_Settings::PREF_OPTION,[]);if(is_array($stored)&&array_key_exists('defer_js',$stored)&&empty($stored['defer_js']))$site_on=false;}
            elseif($feature==='js_delay'&&!is_array($c)){if(get_option('rl6_js_delay_enabled',null)!==null&&(string)get_option('rl6_js_delay_enabled')!=='1')$site_on=false;}
            elseif(!is_array($c)&&!in_array($feature,RL6_Optimization_Delivery::JS_FEATURES,true)){$stored=get_option(RL6_CSS_Delivery::CONTROLS,[]);if(is_array($stored)&&array_key_exists($feature,$stored)&&$stored[$feature]!==true)$site_on=false;}
        }
        if(!$site_on)return ['state'=>'unavailable','label'=>'Site preference off','enabled'=>false,'denied'=>false,'editable'=>false];
        $delivery_label=$reported&&class_exists('RL6_Optimization_Delivery')?RL6_Optimization_Delivery::js_status_label($feature,$path):null;
        return ['state'=>$reported?'applied':'pending','label'=>$delivery_label??($reported?'Inherited on':'Requested on · awaiting sync'),'enabled'=>true,'denied'=>false,'editable'=>true];
    }
    public static function policy()
    {
        $p=self::local_policy();$r=self::remote_record();
        if($r===false){$p['emergency']=true;return $p;}
        if($r===null)return $p;
        $p['emergency']=$p['emergency']||$r['emergency'];
        $p['disabled']=array_values(array_unique(array_merge($p['disabled'],$r['disabled'])));sort($p['disabled'],SORT_STRING);
        $paths=$p['paths']??[];
        foreach($r['paths'] as $path=>$keys){$paths[$path]=array_values(array_unique(array_merge($paths[$path]??[],$keys)));sort($paths[$path],SORT_STRING);}
        ksort($paths,SORT_STRING);$p['paths']=$paths;return $p;
    }
    /** Only called for authenticated status responses, never a public WP write
     * endpoint. Serialize competing status refreshes and reject old revisions. */
    public static function accept_remote_policy($wire)
    {
        $p=self::normalize_remote($wire);if($p===null||!RL6_Settings::is_connected())return false;
        global $wpdb;
        if(!is_object($wpdb)||!defined('DB_NAME'))return false;
        $lock='rl6_opt_'.md5(DB_NAME.':'.$wpdb->options);
        if((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)',$lock))!=='1')return false;
        try {
            // This option is never autoloaded. Invalidate persistent option caches
            // before the monotonic comparison while the DB advisory lock is held.
            wp_cache_delete(self::REMOTE_OPTION,'options');wp_cache_delete('notoptions','options');
            $old=self::remote_record();
            if(is_array($old)&&$old['revision']>=$p['revision'])return $old===$p;
            $record=['did'=>RL6_Settings::did(),'policy'=>$p];
            RL6_Page_Cache::revoke();
            $before=self::$change_count;update_option(self::REMOTE_OPTION,$record,false);
            if(self::$change_count===$before)self::changed();
            return get_option(self::REMOTE_OPTION,null)===$record;
        }finally{$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
    }
    /** A control-plane snapshot does not assert browser success or page coverage. */
    public static function sync_snapshot()
    {
        $rev=self::remote_revision();if($rev===null)return null;
        $r=self::report();$features=[];
        foreach(self::registry() as $key=>$unused){
            $desired=$r['features'][$key]['desired'];
            $features[$key]=['desired'=>$desired,'state'=>!self::permits($key,'')?'denied':($desired===false?'desired_off':'not_verified')];
        }
        $caps=array_intersect_key($r['capabilities'],array_flip(['native_defer','approved_css_late_cache','approved_js_delay_late_cache','approved_combined_late_cache','exact_feature_path_denials','native_defer_html_cache','asset_retention']));
        $snapshot=['schema'=>self::SCHEMA,'policy_revision'=>$rev,'emergency'=>self::emergency(),'capabilities'=>$caps,'features'=>$features,'plans'=>$r['plans']];
        if(class_exists('RL6_Browser_Cache')&&method_exists('RL6_Browser_Cache','diagnostics')){ $diagnostic=RL6_Browser_Cache::diagnostics();if($diagnostic!==null)$snapshot['browser_cache_diagnostic']=$diagnostic; }
        return $snapshot;
    }
    public static function send_snapshot()
    {
        if(!RL6_Settings::is_connected())return false;
        $snapshot=self::sync_snapshot();if($snapshot===null)return false;
        $res=(new RL6_API())->request('POST','/v2/plugin/optimization-report',$snapshot,10);
        $ok=!is_wp_error($res)&&$res['code']===200&&($res['body']['policy_revision']??null)===$snapshot['policy_revision'];
        if($ok)update_option(self::REPORTED_OPTION,['did'=>RL6_Settings::did(),'revision'=>$snapshot['policy_revision']],false);
        return $ok;
    }
    public static function emergency() { return self::policy()['emergency']; }
    public static function permits($key,$path=null)
    {
        $p=self::policy();
        if(!isset(self::registry()[$key])||$p['emergency']||in_array($key,$p['disabled'],true))return false;
        // Browser headers are global. Page-cache lifecycle is global; its request gate supplies the path explicitly.
        if($path===null&&!in_array($key,['page_cache','browser_cache'],true))$path=self::request_path();
        return $path===null||!in_array($key,$p['paths'][$path]??[],true);
    }
    private static function request_path()
    {
        $uri=$_SERVER['REQUEST_URI']??'';
        if(!is_string($uri))return null;
        $path=explode('?',$uri,2)[0];
        return RL6_Cache_Storage::path_ok($path)?$path:null;
    }
    public static function pref($key,$original)
    {
        return self::permits($key)&&RL6_Settings::pref($original);
    }
    public static function remote($key,$status)
    {
        return self::permits($key)&&is_array($status)&&!empty($status[$key]);
    }
    /** Trusted local integration only. No new remote endpoint. */
    public static function install($p)
    {
        if (!self::valid($p)) return false;
        sort($p['disabled'],SORT_STRING);
        if(isset($p['paths'])){ksort($p['paths'],SORT_STRING);foreach($p['paths'] as &$keys)sort($keys,SORT_STRING);unset($keys);}
        // Invalidate before and after persisting; the option hook also reconciles
        // direct WP-CLI writes. Never clear plans or change customer desired flags.
        RL6_Page_Cache::invalidate();
        $before=self::$change_count;
        update_option(self::OPTION,$p,false);
        if(self::$change_count===$before)self::changed();
        return get_option(self::OPTION,null)===$p;
    }
    public static function changed()
    {
        ++self::$change_count;
        RL6_Page_Cache::invalidate();
        RL6_Page_Cache::reconcile();
        if (!self::permits('browser_cache')) RL6_Browser_Cache::configure(false);
        elseif (class_exists('RL6_Status') && defined('RL6_Status::TRANSIENT')) {
            $s=get_transient(RL6_Status::TRANSIENT);
            if(is_array($s)) RL6_Browser_Cache::configure(!empty($s['browser_cache'])&&empty($s['paused']));
        }
        if(class_exists('RL6_Sync')) RL6_Sync::purge_page_caches();
    }
    public static function competing_advanced()
    {
        $plugins=(array)get_option('active_plugins',[]);
        if(function_exists('get_site_option')) $plugins=array_merge($plugins,array_keys((array)get_site_option('active_sitewide_plugins',[])));
        foreach($plugins as $p) if(is_string($p)&&preg_match('~^(?:wp-rocket|litespeed-cache|autoptimize|w3-total-cache|wp-fastest-cache|perfmatters|flying-press|flyingpress|breeze|sg-cachepress|hummingbird-performance|nitropack|wp-optimize|wp-asset-clean-up|asset-cleanup-pro)/~i',$p)) return true;
        return false;
    }
    /** Common advanced gate; each engine retains its stricter individual checks. */
    public static function advanced_reason()
    {
        if(self::emergency()) return 'local_emergency';
        if(!RL6_Frontend::is_page_request()||is_404()) return 'request_excluded';
        if(!RL6_Settings::is_connected()) return 'disconnected';
        if(RL6_Status::paused()) return 'paused';
        if(is_user_logged_in()) return 'authenticated_request';
        if(function_exists('is_multisite')&&is_multisite()) return 'unsupported_multisite';
        if(RL6_Frontend::page_excluded(RL6_Frontend::current_path())) return 'page_excluded';
        if(self::competing_advanced()) return 'optimizer_conflict';
        return null;
    }
    /** Cache integration is deliberately conservative until pre-hit validation exists. */
    public static function advanced_cache_blocked($path)
    {
        return (class_exists('RL6_JS_Delivery')&&RL6_JS_Delivery::uncached_path($path))||(class_exists('RL6_CSS_Delivery')&&RL6_CSS_Delivery::uncached_path($path));
    }
    /** No credentials, asset URLs or HTML. Capability is not actual application. */
    public static function capabilities()
    {
        return ['schema'=>self::SCHEMA,'features'=>array_keys(self::registry()),
            'native_defer'=>function_exists('get_bloginfo')&&version_compare(get_bloginfo('version'),'6.3','>='),
            'advanced_html_cache'=>false,'approved_css_late_cache'=>true,'approved_js_delay_late_cache'=>true,'approved_combined_late_cache'=>true,'native_defer_html_cache'=>false,'exact_feature_path_denials'=>true,'asset_retention'=>'retain_immutable','emergency'=>self::emergency(),
            'disabled'=>self::policy()['disabled']];
    }
    /** Request-local evidence only; no persistent per-visitor data or browser claim. */
    public static function observe($feature,$event,$count=1)
    {
        if(!isset(self::registry()[$feature])||!in_array($event,['strategy_requested','markup_emitted','cache_hit','cache_stored','cached_markup_served'],true)||!is_int($count)||$count<1)return;
        self::$observations[$feature][$event]=min(1000,(self::$observations[$feature][$event]??0)+$count);
    }
    public static function request_observations(){return self::$observations;}
    public static function report()
    {
        $plans=[];
        foreach(['js'=>'rl6_js_delivery_plan','css'=>'rl6_css_delivery_plan'] as $key=>$option){
            $r=get_option($option,[]);$m=is_array($r)?($r['manifest']??[]):[];
            $rev=is_array($m)?($m['revision']??null):null;$exp=is_array($m)?($m['expires_at']??null):null;
            $plans[$key]=['revision'=>is_string($rev)&&preg_match('/^[A-Za-z0-9_.-]{1,100}$/D',$rev)?$rev:null,'expires_at'=>is_int($exp)?$exp:null,'state'=>!$m?'absent':(is_int($exp)&&$exp>time()?'stored_not_verified':'expired_or_invalid')];
        }
        $path=self::request_path();$features=[];
        $prefs=class_exists('RL6_Settings')&&method_exists('RL6_Settings','prefs')?RL6_Settings::prefs():[];
        $controls=get_option('rl6_css_delivery_controls',[]);if(!is_array($controls))$controls=[];
        $last=get_option('rl6_status_last',[]);if(!is_array($last))$last=[];
        foreach(self::registry() as $key=>$setting){
            $desired=null;
            if(in_array($key,['critical_css','async_css','css_combine','remove_unused_css'],true))$desired=($controls[$key]??false)===true;
            elseif($key==='js_delay')$desired=(string)get_option('rl6_js_delay_enabled','0')==='1';
            elseif(in_array($key,['page_cache','browser_cache','font_preload','html_minify','css_minify','js_minify'],true)&&array_key_exists($key,$last))$desired=!empty($last[$key]);
            elseif(is_array($prefs)&&array_key_exists($setting,$prefs))$desired=!empty($prefs[$setting]);
            if(class_exists('RL6_Optimization_Delivery')&&in_array($key,RL6_Optimization_Delivery::FEATURES,true)){$cfg=RL6_Optimization_Delivery::config();if(is_array($cfg))$desired=(bool)($cfg['desired'][$key]??false);}
            $state=!self::permits($key,$path)?'locally_denied':'not_verified';
            if($state!=='locally_denied'&&!empty(self::$observations[$key]))$state='request_observed';
            if($state==='not_verified'&&$desired===false)$state='desired_off';
            $features[$key]=['desired'=>$desired,'state'=>$state,'evidence'=>self::$observations[$key]??[]];
        }
        $cache_context=$path!==null&&class_exists('RL6_Page_Cache')&&method_exists('RL6_Page_Cache','advanced_context')?RL6_Page_Cache::advanced_context($path):null;
        $cache_reason=null;
        if($path!==null&&self::advanced_cache_blocked($path)){
            $cache_reason='advanced_plan_or_discovery_requires_fresh_render';
            if(!empty(self::$observations['page_cache']['cache_hit']))$cache_reason='advanced_late_cache_hit';
            elseif(!empty(self::$observations['page_cache']['cache_stored']))$cache_reason='advanced_late_cache_stored';
            elseif($cache_context!==null)$cache_reason=$cache_context['js']!==null?($cache_context['css']!==null?'combined_late_cache_approval_valid':'js_delay_late_cache_approval_valid'):'css_late_cache_approval_valid';
        }
        return ['capabilities'=>self::capabilities(),'plans'=>$plans,'observations'=>self::$observations,'features'=>$features,
            'advanced_cache_reason'=>$cache_reason,
            'page_cache_capability'=>get_option('rl6_page_cache_state','unknown'),
            'browser_cache_capability'=>get_option('rl6_browser_cache_state',[]),
            'generated_asset_retention'=>class_exists('RL6_CSS_Delivery')?RL6_CSS_Delivery::retention_status():null];
    }
    public static function exact_excluded($option,$value,$canonical=null)
    {
        $list=get_option($option,[]);
        if(!is_array($list))return false;
        foreach(array_slice($list,0,500) as $item)if(is_string($item)&&($item===$value||($canonical!==null&&$item===$canonical)))return true;
        return false;
    }
    public static function cache_revision()
    {
        return hash('sha256',serialize([self::SCHEMA,self::policy(),self::remote_revision(),class_exists('RL6_Optimization_Delivery')?RL6_Optimization_Delivery::cache_revision():null]));
    }
}
