<?php
if (!defined('ABSPATH')) exit;

/** Advisory browser results and parser output. No visitor-side network calls.
 * Every applied result is matched to its source bytes/layout key. */
final class RL6_Analysis
{
    const PROFILES = 'rl6_analysis_profiles';
    const ASSETS = 'rl6_analysis_assets';
    const CURSOR = 'rl6_analysis_cursor';
    const INVALIDATED = 'rl6_analysis_invalidated';
    const TTL = 21600;
    const MAX_ASSETS = 400;
    const DIAGNOSTICS = 'rl6_analysis_diagnostics';
    const RETRIES = 'rl6_analysis_retries';
    const DOCUMENT_DRIFT = 'rl6_analysis_document_drift';
    const DRIFT_COOLDOWN = 900;
    const DRIFT_MAX_ATTEMPTS = 3;
    const DRIFT_MAX_PAGES = 10;
    private static $failure = '';
    private static $assets = null;

    public static function init()
    {
        foreach (['save_post','deleted_post','trashed_post','untrashed_post','switch_theme','upgrader_process_complete','wp_update_nav_menu','customize_save_after'] as $hook) {
            add_action($hook, [__CLASS__, 'invalidate'], 10, 0);
        }
        add_action('updated_option', static function($name) {
            if (in_array($name, ['rl6_settings','show_on_front','page_on_front','page_for_posts','permalink_structure','active_plugins','stylesheet','template'], true)) self::invalidate();
        }, 10, 1);
    }
    public static function invalidate()
    {
        update_option(self::INVALIDATED, time(), false);
        delete_option(self::PROFILES);
    }
    public static function enabled()
    {
        return RL6_Settings::is_connected() && !empty(RL6_Status::get()['browser_analysis']);
    }
    public static function layout_key($html)
    {
        return hash('sha256', $html);
    }
    /** Bounded, connection-scoped observations. No network calls from visitors. */
    private static function drift_rows()
    {
        $state=get_option(self::DOCUMENT_DRIFT,[]);
        if (!is_array($state)||($state['connection']??null)!==RL6_Optimization_Delivery::connection()||!is_array($state['rows']??null)) return [];
        return array_filter($state['rows'],static function($r){return is_array($r)&&is_int($r['observed_at']??null)&&$r['observed_at']>=time()-self::TTL&&$r['observed_at']<=time()+60;});
    }
    private static function save_drift($rows)
    {
        update_option(self::DOCUMENT_DRIFT,['connection'=>RL6_Optimization_Delivery::connection(),'rows'=>array_slice($rows,-self::DRIFT_MAX_PAGES,null,true)],false);
    }
    private static function drift_paths()
    {
        if (!class_exists('RL6_Optimization_Delivery')) return [];
        return array_values(array_unique(array_merge(RL6_Optimization_Delivery::inventory_paths('js'),RL6_Optimization_Delivery::inventory_paths('css'))));
    }
    public static function observe_document($path,$html)
    {
        if (!class_exists('RL6_Optimization_Delivery')||!self::enabled()||RL6_Status::paused()||RL6_Optimization_Policy::advanced_reason()!==null||
            !empty($_SERVER['HTTP_X_RABBITLOADER_INVENTORY'])||!empty($_SERVER['HTTP_X_RABBITLOADER_STATIC_ANALYSIS'])||
            !is_string($html)||$html===''||strlen($html)>4194304||!RL6_Frontend::is_page_request()||is_404()||is_user_logged_in()||RL6_Frontend::page_excluded($path)) return;
        if ((function_exists('is_multisite')&&is_multisite())||(is_int(http_response_code())&&http_response_code()!==200)) return;
        $request=RL6_Cache_Storage::optimization_request($_SERVER,$_COOKIE,$_GET);
        $home=wp_parse_url(home_url('/'));
        if (!$request||$request['method']!=='GET'||$request['path']!==$path||!is_array($home)||($home['scheme']??'')!==$request['scheme']||strtolower(($home['host']??'').(isset($home['port'])?':'.$home['port']:''))!==$request['host']) return;
        foreach (['is_cart','is_checkout','is_account_page','is_wc_endpoint_url','post_password_required'] as $f) if (function_exists($f)&&$f()) return;
        if (is_singular()&&(get_post_status(get_queried_object_id())!=='publish'||(string)get_post_field('post_password',get_queried_object_id())!=='')) return;
        $status=RL6_Status::get();
        if (empty($status['delivery_allowed'])||($status['account_state']??'')==='suspended'||RL6_Page_Cache::verified_until($status)<=time()||!in_array($path,self::drift_paths(),true)) return;
        $hash=hash('sha256',$html); $mismatch=false;
        foreach (['js'=>RL6_JS_Delivery::PLAN,'css'=>RL6_CSS_Delivery::PLAN] as $kind=>$key) {
            $record=get_option($key,[]); $manifest=$record['manifest']??[]; $page=$manifest['pages'][$path]??null;
            if (!is_array($page)||!isset($record['remote_managed'])||strpos((string)($manifest['revision']??''),'auto-')!==0||($manifest['expires_at']??0)<=time()||!RL6_Optimization_Delivery::allows_record($kind,$record)||!in_array($path,RL6_Optimization_Delivery::inventory_paths($kind),true)) continue;
            if ($kind==='js') {
                $action=$page['action']??[]; $feature=$action['kind']??''; $hashes=$action['document_sha256']??[];
                if (is_array($hashes)&&$hashes&&in_array($feature,RL6_Optimization_Delivery::JS_FEATURES,true)&&RL6_Optimization_Policy::permits($feature,$path)&&RL6_Optimization_Delivery::remote_preference('js',$feature,false)&&!in_array($hash,$hashes,true)) $mismatch=true;
            } else {
                $hashes=[]; $wanted=false;
                foreach ($page as $v) {
                    if (self::hex($v['html_sha256']??null)) $hashes[]=$v['html_sha256'];
                    foreach ($v['groups']??[] as $g) {
                        $features=['critical'=>['critical_css'],'critical_async'=>['critical_css','async_css'],'async'=>['async_css'],'combine'=>['css_combine'],'reduce'=>['remove_unused_css']][$g['mode']??'']??[];
                        foreach ($features as $feature) if (RL6_Optimization_Policy::permits($feature,$path)&&RL6_Optimization_Delivery::remote_preference('css',$feature,false)) $wanted=true;
                    }
                }
                // Compare the original input, never the post-JS joint fingerprint.
                if ($wanted&&$hashes&&!in_array($hash,$hashes,true)) $mismatch=true;
            }
        }
        if (!$mismatch) return;
        $rows=self::drift_rows(); $old=$rows[$path]??[]; $now=time();
        if (($old['observed_at']??0)>$now-self::DRIFT_COOLDOWN||($old&&empty($old['complete']))) return;
        $window=(int)($old['window_at']??0); $attempts=(int)($old['attempts']??0);
        if ($window<=$now-self::TTL) {$window=$now;$attempts=0;}
        if ($attempts>=self::DRIFT_MAX_ATTEMPTS) return;
        unset($rows[$path]);
        $rows[$path]=['hash'=>$hash,'observed_at'=>$now,'window_at'=>$window,'attempts'=>$attempts+1,'polled_at'=>0,'complete'=>false];
        self::save_drift($rows);
    }
    /** A site code change blocked remote approvals: request evidence newer than
     * the change for those pages. Shares the per-window attempt cap, and repeated
     * changes only move a pending request forward, so hooks cannot multiply
     * browser analysis. */
    public static function request_fresh_analysis($paths)
    {
        if (!class_exists('RL6_Optimization_Delivery')||!is_array($paths)) return;
        $known=self::drift_paths(); $rows=self::drift_rows(); $now=time(); $changed=false;
        foreach (array_slice(array_values(array_intersect(array_filter($paths,'is_string'),$known)),0,self::DRIFT_MAX_PAGES) as $path) {
            $old=$rows[$path]??[];
            if ($old&&empty($old['complete'])) {
                // Already awaiting a report: a later change raises the required
                // freshness (fresh_after) without counting another attempt.
                if ((int)($old['observed_at']??0)<$now) { $rows[$path]['observed_at']=$now; $rows[$path]['polled_at']=0; $changed=true; }
                continue;
            }
            $window=(int)($old['window_at']??0); $attempts=(int)($old['attempts']??0);
            if ($window<=$now-self::TTL) {$window=$now;$attempts=0;}
            if ($attempts>=self::DRIFT_MAX_ATTEMPTS) continue;
            unset($rows[$path]);
            $rows[$path]=['hash'=>'','observed_at'=>$now,'window_at'=>$window,'attempts'=>$attempts+1,'polled_at'=>0,'complete'=>false];
            $changed=true;
        }
        if ($changed) self::save_drift($rows);
    }
    public static function drift_report()
    {
        return class_exists('RL6_Optimization_Delivery')?self::drift_rows():[];
    }
    private static function pending_drift($paths)
    {
        $rows=array_intersect_key(self::drift_rows(),array_flip(array_intersect($paths,self::drift_paths())));
        $rows=array_filter($rows,static function($r){return empty($r['complete']);});
        uasort($rows,static function($a,$b){return ($a['polled_at']??0)<=>($b['polled_at']??0);});
        return $rows;
    }
    private static function record_drift_poll($path,$observed,$report=null)
    {
        $rows=self::drift_rows();
        // A visitor may have recorded newer evidence during the network call.
        if (($rows[$path]['observed_at']??null)!==$observed) return;
        $rows[$path]['polled_at']=time();
        if (is_array($report)&&($report['status']??'')==='ok'&&is_numeric($report['analyzed_at']??null)&&$report['analyzed_at']>$observed&&$report['analyzed_at']<=time()+60) $rows[$path]['complete']=true;
        self::save_drift($rows);
    }
    private static function fresh($timestamp)
    {
        return is_numeric($timestamp) && $timestamp >= time()-self::TTL && $timestamp <= time()+60 && $timestamp >= (int)get_option(self::INVALIDATED, 0);
    }
    public static function profile($path, $layout)
    {
        if (!self::enabled() || !is_string($layout) || $layout === '') return null;
        $state = get_option(self::PROFILES, []);
        if (!is_array($state) || ($state['did'] ?? '') !== RL6_Settings::did()) return null;
        $entry = $state['rows'][$path] ?? null;
        if (!is_array($entry) || !self::fresh($entry['analyzed_at'] ?? null) || !hash_equals((string)($entry['layout_key'] ?? ''), $layout)) return null;
        return $entry['profile'] ?? null;
    }
    private static function asset_map()
    {
        if (self::$assets !== null) return self::$assets;
        $state = get_option(self::ASSETS, []);
        return self::$assets = is_array($state) && ($state['did'] ?? '') === RL6_Settings::did() && is_array($state['rows'] ?? null) ? $state['rows'] : [];
    }
    private static function hex($v) { return is_string($v) && preg_match('/^[a-f0-9]{64}$/D', $v); }
    private static function directory()
    {
        $u = wp_get_upload_dir();
        if (!empty($u['error']) || empty($u['basedir']) || empty($u['baseurl'])) return null;
        return [trailingslashit($u['basedir']).RL6_Assets::DIR, trailingslashit(RL6_Assets::secure_upload_url($u['baseurl'])).RL6_Assets::DIR];
    }
    private static function cached_asset($kind, $source)
    {
        $entry = self::asset_map()[$kind.':'.$source] ?? null;
        if (!is_array($entry) || !self::hex($entry['name'] ?? '') || !self::hex($entry['output'] ?? '') || empty($entry['bytes'])) return null;
        $dir = self::directory(); if (!$dir) return null;
        $name = $entry['name'].'.'.($kind === 'js' ? 'js' : 'css');
        $file = $dir[0].'/'.$name;
        if (!is_file($file) || @filesize($file) !== (int)$entry['bytes']) return null;
        return ['file'=>$file,'url'=>$dir[1].'/'.$name,'output'=>$entry['output']];
    }
    public static function asset_url($kind, $original)
    {
        if (!self::enabled() || !is_string($original) || $original === '') return null;
        $entry = self::cached_asset($kind, hash('sha256',$original));
        return $entry ? $entry['url'] : null;
    }
    public static function inline_css($original)
    {
        if (!self::enabled() || !is_string($original) || $original === '') return $original;
        $entry = self::cached_asset('inline_css', hash('sha256',$original));
        if (!$entry) return $original;
        $out = @file_get_contents($entry['file'], false, null, 0, RL6_Assets::MAX_BYTES+1);
        return is_string($out) && strlen($out)<strlen($original) && hash_equals($entry['output'],hash('sha256',$out)) && stripos($out,'</style')===false ? $out : $original;
    }
    private static function reject($reason) { self::$failure = $reason; return false; }

    /** Bounded local evidence, not permission to apply advanced plans. */
    public static function advisory_summary($report)
    {
        $out=[];
        foreach (['desktop','mobile'] as $device) {
            $v=$report['profiles'][$device]['optimization_validation']??[];
            $checks=[];
            foreach (array_slice((array)($v['checks']??[]),0,12) as $check) {
                if (!is_array($check) || !in_array($check['kind']??'', ['critical_css','css_combination','js_defer','js_delay','js_combine','js_async','js_preload','critical_css_js_defer','css_combination_js_defer'],true)) continue;
                $checks[]=['kind'=>$check['kind'],'sampled_replay_match'=>($check['sampled_replay_match']??false)===true,'application_allowed'=>false];
            }
            $out[$device]=['checks'=>$checks,'font_candidates'=>min(2,count((array)($report['profiles'][$device]['font_preload_candidates']??[])))];
        }
        return ['mode'=>'advisory_only','application_allowed'=>false,'devices'=>$out];
    }

    private static function store_asset($api,$path,$asset,$timeout=8)
    {
        $kind=$asset['kind']??''; $source=$asset['source_sha256']??''; $output=$asset['output_sha256']??'';
        $bytes=(int)($asset['bytes']??0); self::$failure='';
        if (!in_array($kind,['css','inline_css','js'],true) || !self::hex($source) || !self::hex($output) || $bytes<1 || $bytes>RL6_Assets::MAX_BYTES) return self::reject('invalid_manifest');
        $dir=self::directory(); if (!$dir || (!is_dir($dir[0]) && !wp_mkdir_p($dir[0]))) return self::reject('directory_unavailable');
        $name=hash('sha256','rl-parser-v1|'.$kind.'|'.$source.'|'.$output); $ext=$kind==='js'?'js':'css'; $dest=$dir[0].'/'.$name.'.'.$ext;
        if (!is_file($dest) || @filesize($dest)!==$bytes || !hash_equals($output,(string)@hash_file('sha256',$dest))) {
            // Keep generated assets immutable, including copies referenced by older HTML.
            if (is_file($dest)) return self::reject('immutable_file_conflict');
            if (count(glob($dir[0].'/*.css')?:[])+count(glob($dir[0].'/*.js')?:[])>=self::MAX_ASSETS) return self::reject('storage_limit');
            $r=$api->request('GET','/v2/plugin/analysis/asset?'.http_build_query(['path'=>$path,'kind'=>$kind,'sha256'=>$source], '', '&', PHP_QUERY_RFC3986),null,$timeout);
            if (is_wp_error($r) || $r['code']!==200 || !is_string($r['body']['content']??null) || strlen($r['body']['content'])>2*RL6_Assets::MAX_BYTES) return self::reject('download_failed');
            $data=base64_decode($r['body']['content'],true);
            if (!is_string($data) || strlen($data)!==$bytes || !hash_equals($output,hash('sha256',$data)) || ($r['body']['source_sha256']??'')!==$source || ($r['body']['kind']??'')!==$kind) return self::reject('integrity_failed');
            if (($kind==='inline_css' && stripos($data,'</style')!==false) || ($kind==='css' && !RL6_Assets::movable_css($data))) return self::reject('unsafe_css_relocation');
            $tmp=@tempnam($dir[0],'rl6-'); if (!$tmp) return self::reject('temporary_file_failed');
            if (@file_put_contents($tmp,$data,LOCK_EX)!==$bytes || !@rename($tmp,$dest)) { @unlink($tmp); return self::reject('write_failed'); }
            @chmod($dest,0644);
        }
        $map=self::asset_map(); $map[$kind.':'.$source]=['name'=>$name,'output'=>$output,'bytes'=>$bytes];
        self::$assets=array_slice($map,-self::MAX_ASSETS,null,true);
        update_option(self::ASSETS,['did'=>RL6_Settings::did(),'rows'=>self::$assets],false);
        return true;
    }
    public static function refresh(array $paths,array $known_paths=[])
    {
        if (!self::enabled() || RL6_Status::paused()) return;
        $paths=array_values(array_unique(array_filter($paths,static function($p){return is_string($p)&&strlen($p)<=300&&strpos($p,'/')===0&&!RL6_Frontend::page_excluded($p);})));
        $known_paths=array_values(array_unique(array_filter(array_merge($paths,$known_paths),static function($p){return is_string($p)&&strlen($p)<=300&&strpos($p,'/')===0&&!RL6_Frontend::page_excluded($p);})));
        $pending=class_exists('RL6_Optimization_Delivery')?self::pending_drift($known_paths):[];
        if (!$paths&&!$pending) return;
        $cursor=(int)get_option(self::CURSOR,0); if ($cursor<0) $cursor=0;
        // Homepage regularly, rotate other pages. Small budget independent of traffic.
        // Prioritize one changed secondary page without increasing the existing two-page budget.
        $pick=[]; if (in_array('/',$paths,true)||isset($pending['/'])) $pick[]='/';
        $others=array_values(array_diff(array_keys($pending),['/']));
        if ($others) $pick[]=$others[0];
        else {
            $others=array_values(array_diff($paths,['/']));
            if ($others) $pick[]=$others[$cursor%count($others)];
        }
        update_option(self::CURSOR,$cursor+1,false);
        $api=new RL6_API(); $status=RL6_Status::get();
        if(class_exists('RL6_Static_CDN'))$status=RL6_Static_CDN::refresh_status($status);
        $budget=6; $deadline=microtime(true)+20;
        $retryState=get_option(self::RETRIES,[]);
        $retries=is_array($retryState)&&($retryState['did']??'')===RL6_Settings::did()?(array)($retryState['rows']??[]):[];
        foreach ($retries as $k=>$v) if (!is_array($v)||($v['until']??0)<=time()) unset($retries[$k]);
        $diagnostics=[];
        $state=get_option(self::PROFILES,[]); $rows=is_array($state)&&($state['did']??'')===RL6_Settings::did()&&is_array($state['rows']??null)?$state['rows']:[];
        foreach ($rows as $p=>$entry) if (!self::fresh($entry['analyzed_at']??null)) unset($rows[$p]);
        foreach ($pick as $path) {
            if (microtime(true)>=$deadline) break;
            $timeout=max(1,min(8,(int)ceil($deadline-microtime(true))));
            $drift_at=(int)($pending[$path]['observed_at']??0);
            $fresh_after=max((int)get_option(self::INVALIDATED,0),$drift_at);
            $r=$api->request('GET','/v2/plugin/analysis?'.http_build_query(['path'=>$path,'fresh_after'=>$fresh_after], '', '&', PHP_QUERY_RFC3986),null,$timeout);
            if ($drift_at) self::record_drift_poll($path,$drift_at,!is_wp_error($r)&&$r['code']===200?($r['body']['report']??null):null);
            if (is_wp_error($r)||$r['code']!==200) { $diagnostics[$path]=['static_cdn'=>'analysis_request_failed'];continue; }
            $report=$r['body']['report']??null;
            if (!is_array($report)||($report['status']??'')!=='ok'||!self::fresh($report['analyzed_at']??null)) { $diagnostics[$path]=['static_cdn'=>'fresh_analysis_unavailable'];continue; }
            $diagnostics[$path]=['analyzed_at'=>(int)$report['analyzed_at'],'downloaded'=>0,'cached'=>0,'skipped'=>0,'failures'=>[], 'advanced'=>self::advisory_summary($report)];
            $changed=false; $profile=$report['image_profile']??null;
            if (is_array($profile)&&self::hex($profile['layout_key']??null)&&is_array($profile['sources']??null)&&count($profile['sources'])<=150&&is_array($profile['evidence']??null)) {
                $entry=['analyzed_at'=>(int)$report['analyzed_at'],'layout_key'=>$profile['layout_key'],'profile'=>$profile];
                if (($rows[$path]['profile']??null)!==$profile) $changed=true;
                $rows[$path]=$entry;
            }
            // Static publication must not starve behind unrelated minifier downloads.
            // A pilot gets a separate bounded window; ordinary sites keep the old budget.
            if(class_exists('RL6_Static_CDN')&&!empty($status['static_cdn_base'])){
                $cdnStart=microtime(true);
                try{$details=[];$diagnostics[$path]['static_cdn']=RL6_Static_CDN::refresh($api,$path,$report,self::asset_map(),$status,10,$details);$diagnostics[$path]['static_cdn_details']=$details;}
                catch(\Throwable $e){$diagnostics[$path]['static_cdn']='publication_exception';}
                $deadline+=min(10,max(0,microtime(true)-$cdnStart));
            }
            foreach (array_slice((array)($report['assets']??[]),0,36) as $asset) {
                if ($budget<=0 || microtime(true)>=$deadline) break;
                if (!is_array($asset)) continue;
                $kind=$asset['kind']??''; $source=$asset['source_sha256']??'';
                if (($kind==='js'&&empty($status['js_minify'])) || (in_array($kind,['css','inline_css'],true)&&empty($status['css_minify'])) || !in_array($kind,['js','css','inline_css'],true) || !self::hex($source)) continue;
                if (self::cached_asset($kind,$source)) { ++$diagnostics[$path]['cached']; continue; }
                $output=$asset['output_sha256']??'';
                if (!self::hex($output)) continue;
                $key=$kind.':'.$source.':'.$output;
                if (isset($retries[$key])) { ++$diagnostics[$path]['skipped']; continue; }
                --$budget;
                if (self::store_asset($api,$path,$asset,max(1,min(8,(int)ceil($deadline-microtime(true)))))) { $changed=true; ++$diagnostics[$path]['downloaded']; }
                else {
                    $reason=self::$failure?:'unknown';
                    $retries[$key]=['until'=>time()+($reason==='unsafe_css_relocation'?self::TTL:900),'reason'=>$reason];
                    $diagnostics[$path]['failures'][$reason]=($diagnostics[$path]['failures'][$reason]??0)+1;
                }
            }
            if ($changed) RL6_Sync::purge_page_cache(home_url($path));
        }
        update_option(self::RETRIES,['did'=>RL6_Settings::did(),'rows'=>array_slice($retries,-400,null,true)],false);
        if ($diagnostics) update_option(self::DIAGNOSTICS,['did'=>RL6_Settings::did(),'updated_at'=>time(),'rows'=>$diagnostics],false);
        // Never autoload the per-page profiles.
        update_option(self::PROFILES,['did'=>RL6_Settings::did(),'rows'=>array_slice($rows,-200,null,true)],false);
    }
}
