<?php
if (!defined('ABSPATH')) exit;
/** Automatic validated-plan transport. Existing delivery engines are authoritative. */
final class RL6_Optimization_Delivery {
    const OPT_IN='rl6_remote_delivery_enabled';
    const RECEIPTS='rl6_remote_delivery_receipts';
    const CONFIG='rl6_remote_delivery_config';
    const ANALYSIS_RESULTS='rl6_js_analysis_results';
    const OBSERVATIONS='rl6_remote_delivery_observations';
    const LEGACY_FEATURES=['js_defer','js_delay','critical_css','async_css','css_combine','remove_unused_css'];
    const FEATURES=['js_defer','js_delay','critical_css','async_css','css_combine','remove_unused_css','js_combine','js_async','js_preload'];
    const JS_FEATURES=['js_defer','js_delay','js_combine','js_async','js_preload'];
    const JS_CONNECTION='rl6_js_inventory_connection';
    const SITE_CHANGES='rl6_remote_delivery_site_changes';
    const LOCAL_CLEARS='rl6_remote_delivery_local_clears';
    /** API evidence freshness window: an automatic manifest never expires later
     * than its oldest page's analysis time plus this window. */
    const EVIDENCE_WINDOW=21600;
    const SYNC_NOW='rl6_remote_delivery_sync_now';
    const SYNC_NOW_BACKOFF='rl6_remote_delivery_sync_now_backoff';
    public static function connection(){return hash('sha256',RL6_Settings::did().'|'.RL6_Settings::api_token().'|'.home_url('/'));}
    private static function hex($v){return is_string($v)&&preg_match('/^[a-f0-9]{64}$/D',$v)===1;}
    private static function handle($v){return is_string($v)&&preg_match('/^[a-zA-Z0-9_.-]{1,100}$/D',$v)===1;}
    private static function path($p){return is_string($p)&&strlen($p)<=512&&preg_match('~^/[A-Za-z0-9_./-]*$~D',$p)&&RL6_Cache_Storage::path_ok($p);}
    private static function document_path($p){return self::path($p)&&!preg_match('~\.xml(?:\.gz)?/?$~iD',$p);}
    private static function handles($v){if(!is_array($v)||count($v)>128)return null;foreach($v as $h)if(!self::handle($h))return null;return array_values($v);}
    private static function normalize_config($c){
        if(!is_array($c)||array_diff(array_keys($c),['schema','revision','desired','css_discovery','js_discovery'])||($c['schema']??null)!==1||!is_int($c['revision']??null)||$c['revision']<0||$c['revision']>2147483647||!is_array($c['desired']??null)||array_diff(array_keys($c['desired']),self::FEATURES))return null;
        foreach(self::LEGACY_FEATURES as $k)if(!is_bool($c['desired'][$k]??null))return null;
        foreach(self::FEATURES as $k){if(!array_key_exists($k,$c['desired']))$c['desired'][$k]=false;elseif(!is_bool($c['desired'][$k]))return null;}
        foreach(['css_discovery','js_discovery'] as $k){$a=$c[$k]??null;if(!is_array($a)||count($a)>10||($a&&array_keys($a)!==range(0,count($a)-1)))return null;foreach($a as $p)if(!self::path($p))return null;if(count(array_unique($a))!==count($a))return null;sort($c[$k],SORT_STRING);}
        ksort($c['desired'],SORT_STRING);return ['schema'=>1,'revision'=>$c['revision'],'desired'=>$c['desired'],'css_discovery'=>$c['css_discovery'],'js_discovery'=>$c['js_discovery']];
    }
    public static function config(){
        $r=get_option(self::CONFIG,null);if(!is_array($r)||($r['connection']??null)!==self::connection()||($r['available']??null)!==true)return null;
        return self::normalize_config($r['config']??null);
    }
    private static function accept_config($status){
        $old=get_option(self::CONFIG,null);$connection=self::connection();
        if(!array_key_exists('optimization_config',$status)){
            if(!is_array($old)||($old['connection']??null)!==$connection||empty($old['available']))return true;
            $new=$old;$new['available']=false;
        }else{
            $c=self::normalize_config($status['optimization_config']);if($c===null)return false;
            if(is_array($old)&&($old['connection']??null)===$connection){$prev=self::normalize_config($old['config']??null);if($prev===null||$c['revision']<$prev['revision']||($c['revision']===$prev['revision']&&$c!==$prev))return false;}
            $new=['connection'=>$connection,'available'=>true,'config'=>$c];
        }
        if($old===$new)return true;
        RL6_Page_Cache::revoke();update_option(self::CONFIG,$new,false);
        if(get_option(self::CONFIG,null)!==$new)return false;
        RL6_Page_Cache::invalidate();RL6_Page_Cache::reconcile();RL6_Sync::purge_page_caches();return true;
    }
    public static function accept_configuration($config){return self::accept_config(['optimization_config'=>$config]);}
    public static function discovery_paths($kind){
		$key=$kind==='css'?RL6_CSS_Delivery::DISCOVERY:RL6_JS_Delivery::DISCOVERY;$local=get_option($key,[]);if(!is_array($local))$local=[];
		$c=self::config();$remote=is_array($c)?$c[$kind.'_discovery']:[];$plan=get_option(self::plan_option($kind),null);
		if(self::marked($plan)&&self::allows_record($kind,$plan)&&is_int($plan['manifest']['expires_at']??null)&&$plan['manifest']['expires_at']>time())foreach(array_keys((array)($plan['manifest']['pages']??[])) as $installed)$remote=array_values(array_diff($remote,[$installed]));
		return array_slice(array_values(array_unique(array_filter(array_merge($local,$remote),[__CLASS__,'document_path']))),0,10);
	}
	/** Inventory remains observable after installation, while discovery no longer
	 * vetoes the exact remotely approved page's normal delivery. */
	public static function inventory_paths($kind){
        $key=$kind==='css'?RL6_CSS_Delivery::DISCOVERY:RL6_JS_Delivery::DISCOVERY;
        $local=get_option($key,[]);if(!is_array($local))$local=[];
        $c=self::config();
        $remote=is_array($c)?$c[$kind.'_discovery']:[];
        return array_slice(array_values(array_unique(array_filter(array_merge($local,$remote),[__CLASS__,'document_path']))),0,10);
    }
    public static function remote_preference($kind,$feature,$local){
        $r=get_option(self::plan_option($kind),null);if(!is_array($r)||!isset($r['remote_managed']))return $local;
        if(!$local&&strpos((string)($r['manifest']['revision']??''),'auto-')!==0){
            if(in_array($feature,['js_combine','js_async','js_preload'],true))$explicit=false;
            elseif($kind==='css'){$controls=get_option(RL6_CSS_Delivery::CONTROLS,[]);$explicit=is_array($controls)&&array_key_exists($feature,$controls);}
            elseif($feature==='js_delay')$explicit=get_option(RL6_JS_Delivery::DELAY,null)!==null;
            else{$prefs=get_option(RL6_Settings::PREF_OPTION,[]);$explicit=is_array($prefs)&&array_key_exists('defer_js',$prefs);}
            if($explicit)return false;
        }
        $c=self::config();
        if(is_array($c)&&strpos((string)($r['manifest']['revision']??''),'auto-')===0&&class_exists('RL6_Frontend')){
            // Inventory and browser analysis must see an unmodified advanced-plan
            // baseline, even when one independently validated plan is installed.
            if(!empty($_SERVER['HTTP_X_RABBITLOADER_INVENTORY'])||!empty($_SERVER['HTTP_X_RABBITLOADER_STATIC_ANALYSIS']))return false;
            $path=RL6_Frontend::current_path();
            if(!self::automatic_category_allowed($kind,$path,$c))return false;
        }
        return self::allows_record($kind,$r)&&is_array($c)&&($c['desired'][$feature]??false)===true;
    }
    /** Exact post-JS input matching is enforced by CSS delivery. Keep the
     * conservative guard for a separate manually installed approval. */
    private static function automatic_category_allowed($kind,$path,$c){
        if(empty($c['desired']['critical_css'])||!RL6_Optimization_Policy::permits('critical_css',$path))return true;
        $jsWanted=false;
        foreach(self::JS_FEATURES as $js)if(!empty($c['desired'][$js])&&RL6_Optimization_Policy::permits($js,$path)){$jsWanted=true;break;}
        if(!$jsWanted)return true;
        $other=get_option(self::plan_option($kind==='js'?'css':'js'),null);
        if(is_array($other)&&isset($other['manifest']['pages'][$path])&&(!self::marked($other)||strpos((string)($other['manifest']['revision']??''),'auto-')!==0))return false;
        // CSS runs after JS and checks the entire current HTML digest. An unchanged
        // document can use its independent approval; changed markup can only use
        // an explicitly joint-reviewed input digest in the CSS manifest.
        return true;
    }
    public static function cache_revision(){return hash('sha256',serialize(self::config()));}
    public static function inventory(){
        $rev=RL6_Optimization_Policy::remote_revision();if(!is_int($rev))return null;
        $css=[];$js=[];$jsTimes=[];$connection=self::connection();
        $c=get_option(RL6_CSS_Delivery::INVENTORY,[]);
        if(is_array($c)&&($c['connection']??null)===$connection){
            $paths=self::inventory_paths('css');
            foreach(array_slice((array)($c['pages']??[]),0,10,true) as $p=>$variants){
                if(!self::path($p)||!in_array($p,$paths,true)||!is_array($variants))continue;
                foreach(array_slice($variants,0,2) as $v){
                    if(!is_array($v)||!self::hex($v['html_sha256']??null)||!self::fresh_observation($v['captured_at']??null))continue;
                    $sources=[];foreach(array_slice((array)($v['sources']??[]),0,24) as $s){
                        if(!is_array($s)||!self::hex($s['tag_sha256']??null)||!self::hex($s['source_sha256']??null)||!is_string($s['href']??null))continue;
                        $sources[]=['tag_sha256'=>$s['tag_sha256'],'source_sha256'=>$s['source_sha256'],'url_sha256'=>hash('sha256',$s['href'])];
                    }
                    $css[$p][]=['html_sha256'=>$v['html_sha256'],'captured_at'=>$v['captured_at'],'sources'=>$sources];
                }
            }
        }
        if(get_option(self::JS_CONNECTION,'')===$connection){
            $paths=self::inventory_paths('js');
            foreach(array_slice((array)get_option(RL6_JS_Delivery::INVENTORY,[]),0,10,true) as $p=>$row){
                if(!self::path($p)||!in_array($p,$paths,true)||!is_array($row)||!self::fresh_observation($row['captured_at']??null))continue;
                $ss=[];foreach(array_slice((array)($row['scripts']??[]),0,128) as $s){
                    if(!is_array($s)||!self::handle($s['handle']??null)||!self::hex($s['fingerprint']??null)||!is_bool($s['protected']??null)||!in_array($s['group']??null,[0,1],true))continue;
                    $deps=self::handles($s['deps']??null);$dependents=self::handles($s['dependents']??null);if($deps===null||$dependents===null)continue;
                    $ss[]=['handle'=>$s['handle'],'fingerprint'=>$s['fingerprint'],'url_sha256'=>is_string($s['url']??null)?hash('sha256',$s['url']):'','deps'=>$deps,'dependents'=>$dependents,'group'=>$s['group'],'protected'=>$s['protected']];
                    if(is_bool($s['blocking']??null))$ss[count($ss)-1]['blocking']=$s['blocking'];
                    if(is_bool($s['preload_safe']??null))$ss[count($ss)-1]['preload_safe']=$s['preload_safe'];
                    if(is_bool($s['combine_safe']??null))$ss[count($ss)-1]['combine_safe']=$s['combine_safe'];
                }
                $js[$p]=$ss;$jsTimes[$p]=$row['captured_at'];
            }
        }
        $i=['schema'=>1,'js_joint'=>true,'exclusive_css_js'=>true,'js_blocking_actions'=>true,'js_leaf_actions'=>true,'css_joint_input'=>true,'policy_revision'=>$rev,'css'=>(object)$css,'js'=>(object)$js,'js_captured_at'=>(object)$jsTimes,'observations'=>(object)self::observations()];
        $raw=json_encode($i);return is_string($raw)&&strlen($raw)<=262144?$i:null;
    }
    private static function fresh_observation($t){return is_int($t)&&$t>=time()-86400&&$t<=time()+60;}
    /** Latest per-path emitted/requested state, not a visit log. No request IDs,
     * visitor identity, URL query, counts or browser-success assertions. */
    public static function capture_observation(){
        try{
            if(!RL6_Settings::is_connected()||!RL6_Frontend::is_page_request()||is_user_logged_in()||is_404())return;
            $req=RL6_Cache_Storage::request($_SERVER,$_COOKIE,$_GET);if(!$req||$req['method']!=='GET'||!self::path($req['path']))return;
            $path=$req['path'];if(RL6_Frontend::page_excluded($path))return;
            foreach(['is_cart','is_checkout','is_account_page','is_wc_endpoint_url','post_password_required'] as $f)if(function_exists($f)&&$f())return;
            if(function_exists('is_singular')&&is_singular()&&(get_post_status(get_queried_object_id())!=='publish'||(string)get_post_field('post_password',get_queried_object_id())!==''))return;
            $c=self::config();$rev=RL6_Optimization_Policy::remote_revision();if($c===null||!is_int($rev))return;
            $plans=[];$relevant=false;$discovery=false;
            foreach(['css','js'] as $kind){
                $r=get_option(self::plan_option($kind),null);if(self::marked($r)&&isset($r['manifest']['pages'][$path])){$relevant=true;$v=$r['manifest']['revision']??null;if(self::handle($v))$plans[$kind]=$v;}
                if(in_array($path,self::discovery_paths($kind),true)){$relevant=true;$discovery=true;}
            }
            if(!$relevant)return;
            $events=[];foreach(RL6_Optimization_Policy::request_observations() as $feature=>$data){$keys=array_keys($data);if($keys)$events[$feature]=$keys;}
            $state=$discovery?'discovery':($events?'request_observed':'not_observed');
            if(RL6_Optimization_Policy::emergency())$state='denied';
            $reason=['discovery'=>'discovery_mode','request_observed'=>'emitted_or_cached_evidence','not_observed'=>'no_delivery_evidence','denied'=>'local_or_remote_emergency'][$state];
            $row=['config_revision'=>$c['revision'],'policy_revision'=>$rev,'plans'=>$plans,'events'=>$events,'state'=>$state,'reason'=>$reason];
            $all=get_option(self::OBSERVATIONS,[]);$connection=self::connection();
            if(!is_array($all)||($all['connection']??null)!==$connection)$all=['connection'=>$connection,'pages'=>[]];
            $pages=$all['pages']??[];if(!is_array($pages))$pages=[];
            $old=$pages[$path]??[];$t=$old['observed_at']??0;unset($old['observed_at']);
            if($old===$row&&time()-$t<300)return;
            if(is_int($t)&&time()-$t<60)return;
            $row['observed_at']=time();unset($pages[$path]);$pages[$path]=$row;$all['pages']=array_slice($pages,-20,null,true);update_option(self::OBSERVATIONS,$all,false);
        }catch(\Throwable $e){ /* Reporting never affects page delivery. */ }
    }
    private static function observations(){
        $r=get_option(self::OBSERVATIONS,[]);$c=self::config();$p=RL6_Optimization_Policy::remote_revision();$out=[];
        if(!is_array($r)||($r['connection']??null)!==self::connection()||$c===null)return $out;
        foreach(array_slice((array)($r['pages']??[]),-20,null,true) as $path=>$row){
            if(!self::path($path)||!is_array($row)||!self::fresh_observation($row['observed_at']??null)||($row['policy_revision']??null)!==$p||($row['config_revision']??null)!==$c['revision'])continue;
            $row['plans']=(object)($row['plans']??[]);$row['events']=(object)($row['events']??[]);$out[$path]=$row;
        }
        return $out;
    }
    public static function js_status_label($feature,$path='/'){
        if(!in_array($feature,self::JS_FEATURES,true))return null;
        $c=self::config();if(!is_array($c)||empty($c['desired'][$feature]))return 'Off';
        if(!RL6_Optimization_Policy::permits($feature,$path))return 'Excluded';
        $observations=self::observations();$events=(array)($observations[$path]['events']??[]);$e=$events[$feature]??[];
        if(array_intersect($e,['markup_emitted','cached_markup_served']))return 'Applied (last observed)';
        if(in_array('strategy_requested',$e,true))return 'Strategy requested';
        $r=get_option(self::ANALYSIS_RESULTS,[]);$v=$r['summary']??null;
        if(($r['connection']??null)!==self::connection()||!is_array($v)||($v['config_revision']??null)!==$c['revision']||($v['policy_revision']??null)!==RL6_Optimization_Policy::remote_revision()||!is_int($v['checked_at']??null)||$v['checked_at']<time()-900||$v['checked_at']>time()+60)return 'Pending analysis';
        $labels=['off'=>'Off','excluded'=>'Excluded','awaiting_inventory'=>'Awaiting inventory','no_candidate'=>'Skipped · no eligible candidate','pending'=>'Pending analysis','validated'=>'Validated · awaiting delivery','incomplete'=>'Analysis incomplete','inconclusive'=>'Analysis inconclusive','not_selected'=>'Validated · not selected','performance_rejected'=>'Skipped · performance check','safety_rejected'=>'Rejected · validation evidence'];
        $state=$v['pages'][$path][$feature]??null;return is_string($state)?($labels[$state]??'Pending analysis'):'Pending analysis';
    }
    public static function allows_record($kind,$record){if(!is_array($record)||!isset($record['remote_managed']))return true;$r=get_option(self::RECEIPTS,[]);$receipt=is_array($r)?($r[$kind]??null):null;return self::owned($receipt,$record)&&($receipt['state']??null)==='stored_not_verified'&&self::config()!==null&&($receipt['connection']??null)===self::connection()&&($receipt['policy_revision']??null)===RL6_Optimization_Policy::remote_revision()&&!self::site_changed_since($kind,$receipt);}
    private static function plan_option($kind){return $kind==='css'?RL6_CSS_Delivery::PLAN:RL6_JS_Delivery::PLAN;}
    private static function digest($plan){return hash('sha256',serialize($plan));}
    private static function owned($receipt,$plan){return is_array($plan)&&isset($plan['remote_managed'])&&is_array($receipt)&&self::hex($receipt['digest']??null)&&hash_equals($receipt['digest'],self::digest($plan));}
    private static function marked($plan){return is_array($plan)&&isset($plan['remote_managed']);}
    /** A control-plane invalidation is not an explicit local clear. Retain the
     * revision watermark, but permit a fresh authorized download of that revision. */
    private static function invalidate_plan($kind,$plan){
        $key=self::plan_option($kind);$receipts=get_option(self::RECEIPTS,[]);
        $old=is_array($receipts)?($receipts[$kind]??null):null;
        delete_option($key);if(get_option($key,null)!==null)return false;
        if(self::owned($old,$plan)&&($old['state']??null)==='stored_not_verified'){
            $receipts[$kind]['state']='invalidated';
            update_option(self::RECEIPTS,$receipts,false);
            if(get_option(self::RECEIPTS,[])!==$receipts)return false;
        }
        return true;
    }
    /** Same-revision recovery. Control-plane invalidations, transient bundle
     * unavailability and plans that vanished or no longer match their receipt
     * (for example removed by an older plugin's structural hook) recover on a
     * normal sync. An explicit local clear of this revision needs a newer
     * revision or an administrator repair. A theme/plugin code change at or after
     * the revision's evidence always needs evidence collected after the change
     * (repair cannot override it). Installers fully revalidate. */
    private static function may_restore($old,$plan,$connection,$policyRevision,$repair,$kind){
        if(!is_array($old)||($old['connection']??null)!==$connection||($old['policy_revision']??null)!==$policyRevision)return false;
        if($plan!==null&&(!self::marked($plan)||self::owned($old,$plan)))return false; // Local plans win; an owned plan needs no restore.
        $state=$old['state']??null;
        // Repair may override an explicit local clear, never the site-change gate.
        if(self::site_changed_since($kind,$old)||(!$repair&&self::locally_cleared($kind,$old)))return false;
        if($state==='unavailable'||$state==='awaiting_fresh_evidence')return true;
        if(!self::hex($old['digest']??null))return false;
        return $state==='invalidated'||$state==='stored_not_verified';
    }
    /** Lower bound of when an automatic manifest's evidence was collected. Manual
     * (operator) manifests carry no such bound and never satisfy the gate. */
    private static function evidence_after($manifest){
        if(!is_array($manifest)||strpos((string)($manifest['revision']??''),'auto-')!==0||!is_int($manifest['expires_at']??null))return 0;
        return max(0,$manifest['expires_at']-self::EVIDENCE_WINDOW);
    }
    private static function marker($option,$kind){
        $m=get_option($option,[]);
        return is_array($m)&&($m['connection']??null)===self::connection()?($m[$kind]??null):null;
    }
    private static function set_marker($option,$kind,$value){
        $connection=self::connection();$m=get_option($option,[]);
        if(!is_array($m)||($m['connection']??null)!==$connection)$m=['connection'=>$connection];
        if($value===null)unset($m[$kind]);else $m[$kind]=$value;
        update_option($option,$m,true);
    }
    /** True when a theme/plugin code change happened at or after the earliest
     * moment the receipt's evidence can have been collected. */
    private static function site_changed_since($kind,$receipt){
        $at=self::marker(self::SITE_CHANGES,$kind);
        return is_int($at)&&$at>0&&$at>=(int)($receipt['evidence_after']??0);
    }
    private static function locally_cleared($kind,$receipt){
        $rev=self::marker(self::LOCAL_CLEARS,$kind);
        return is_int($rev)&&is_array($receipt)&&$rev===($receipt['revision']??null);
    }
    /** WordPress structural events. Exact document, source and fingerprint checks
     * gate every application of a remote plan, so content edits keep it installed;
     * document drift then requests fresh evidence. Theme/plugin code changes are
     * not fully described by those digests: a monotonic marker blocks every
     * approval whose evidence is not provably newer (also at runtime, so a
     * concurrent sync cannot reinstall it), and fresh analysis is requested even
     * when the plan is currently missing. Markers live outside the receipts
     * option, so a running sync can never lose them. Returns false when the
     * installed plan is a local one (the caller clears it). */
    public static function site_changed($kind,$code){
        if(!in_array($kind,['css','js'],true))return false;
        $key=self::plan_option($kind);$plan=get_option($key,null);$marked=self::marked($plan);
        if($plan!==null&&!$marked)return false;
        if(!$code)return $marked;
        if(function_exists('wp_cache_delete'))wp_cache_delete(self::SITE_CHANGES,'options');
        $previous=self::marker(self::SITE_CHANGES,$kind);
        self::set_marker(self::SITE_CHANGES,$kind,max(time(),is_int($previous)?$previous:0));
        $receipts=get_option(self::RECEIPTS,[]);$receipt=is_array($receipts)?($receipts[$kind]??null):null;
        $managed=$marked||(is_array($receipt)&&($receipt['connection']??null)===self::connection());
        if($marked)delete_option($key);
        if($managed&&class_exists('RL6_Analysis')){
            $pages=$marked?array_keys((array)($plan['manifest']['pages']??[])):[];
            RL6_Analysis::request_fresh_analysis($pages?$pages:self::inventory_paths($kind));
        }
        return $marked;
    }
    /** An explicit trusted local clear is respected for the same revision. */
    public static function local_clear($kind){
        if(!in_array($kind,['css','js'],true))return;
        $receipts=get_option(self::RECEIPTS,[]);$plan=get_option(self::plan_option($kind),null);$receipt=is_array($receipts)?($receipts[$kind]??null):null;
        if(!self::marked($plan)||!is_array($receipt)||!is_int($receipt['revision']??null)||($receipt['connection']??null)!==self::connection())return;
        self::set_marker(self::LOCAL_CLEARS,$kind,$receipt['revision']);
    }
    /** A RabbitLoader-only update changes neither site markup nor site scripts.
     * Updates name their plugins in $extra. Upload Plugin → "Replace current with
     * uploaded" runs Plugin_Upgrader::install(), whose $extra is only
     * ['type'=>'plugin','action'=>'install']; there the upgrader itself reports
     * the installed plugin. Anything unidentified stays a site code change. */
    public static function self_upgrade($extra,$upgrader=null){
        if(!is_array($extra)||($extra['type']??null)!=='plugin')return false;
        $self=defined('RL6_FILE')&&function_exists('plugin_basename')?plugin_basename(RL6_FILE):'rabbit-loader/rabbit-loader.php';
        $plugins=$extra['plugins']??(isset($extra['plugin'])?[$extra['plugin']]:[]);
        if(!$plugins&&($extra['action']??null)==='install'&&is_object($upgrader)&&method_exists($upgrader,'plugin_info')){
            try{$installed=$upgrader->plugin_info();}catch(\Throwable $e){$installed=null;}
            return is_string($installed)&&$installed===$self;
        }
        if(!is_array($plugins)||!$plugins)return false;
        foreach($plugins as $p)if($p!==$self)return false;
        return true;
    }
    private static function downloadable($kind,$remote,$receipt,$plan,$status){
        if(empty($status['delivery_allowed'])||!empty($status['paused'])||!is_array($remote)||($remote['available']??null)!==true||!is_int($remote['revision']??null)||$remote['revision']<1)return false;
        if($plan!==null&&!self::marked($plan))return false; // Local approval wins; never poll for it.
        $connection=self::connection();
        if(!is_array($receipt)||($receipt['connection']??null)!==$connection||$remote['revision']!==($receipt['revision']??null))return true;
        return self::may_restore($receipt,$plan,$connection,RL6_Optimization_Policy::remote_revision(),false,$kind);
    }
    /** One background sync instead of waiting for the periodic cron. Bounded by a
     * short backoff; never performs network calls in the visitor request. */
    public static function request_sync(){
        if(!function_exists('wp_schedule_single_event')||!function_exists('wp_next_scheduled')||!function_exists('get_transient'))return;
        if(get_transient(self::SYNC_NOW_BACKOFF)||wp_next_scheduled(self::SYNC_NOW))return;
        wp_schedule_single_event(time()+5,self::SYNC_NOW);
    }
    public static function expedited_sync(){
        if(!RL6_Settings::is_connected()||get_transient(self::SYNC_NOW_BACKOFF))return;
        set_transient(self::SYNC_NOW_BACKOFF,1,120);
        try{$s=RL6_Status::get(true,true);self::sync($s);}catch(\Throwable $e){}
    }
    /** Admin sync diagnostics: do not expose credentials, artifacts or raw HTML. */
    public static function sync_report($status,$ok){
        $receipts=get_option(self::RECEIPTS,[]);$out=['ok'=>(bool)$ok,'sync_ok'=>(bool)$ok,'policy_revision'=>RL6_Optimization_Policy::remote_revision(),'verified_status'=>!!RL6_Page_Cache::verified_until($status),'bundles'=>[]];
        foreach(['css','js'] as $kind){
            $meta=$status['optimization_bundles'][$kind]??[];$old=is_array($receipts)?($receipts[$kind]??null):null;
            $plan=get_option(self::plan_option($kind),null);
            $row=['published_revision'=>$meta['revision']??null,'available'=>$meta['available']??null,'receipt_revision'=>$old['revision']??null,'receipt_state'=>$old['state']??null,'plan_present'=>is_array($plan),'receipt_matches'=>self::owned($old,$plan),'allowed_record'=>is_array($plan)&&self::allows_record($kind,$plan),'expires_at'=>$plan['manifest']['expires_at']??null,'pages'=>array_keys((array)($plan['manifest']['pages']??[]))];
            if($row['available']!==true)$row['state']=$row['available']===false?'unavailable':'unknown';
            elseif(!$row['plan_present'])$row['state']=(is_array($old)&&self::locally_cleared($kind,$old)?'locally_cleared':(is_array($old)&&(self::site_changed_since($kind,$old)||($old['state']??null)==='awaiting_fresh_evidence')?'awaiting_reanalysis_after_site_change':(($old['state']??null)==='unavailable'?'temporarily_unavailable':'missing_plan')));
            elseif(!$row['receipt_matches'])$row['state']='receipt_mismatch_or_local_plan';
            elseif($row['published_revision']!==$row['receipt_revision'])$row['state']='revision_mismatch';
            elseif(!$row['allowed_record'])$row['state']=is_array($old)&&self::site_changed_since($kind,$old)?'awaiting_reanalysis_after_site_change':'record_not_allowed';
            elseif(!is_int($row['expires_at'])||$row['expires_at']<=time())$row['state']='expired';
            else $row['state']='installed_not_live_verified';
            if($row['available']===null||($row['available']===true&&$row['state']!=='installed_not_live_verified'))$out['ok']=false;
            $out['bundles'][$kind]=$row;
        }
        if(class_exists('RL6_Analysis'))$out['document_drift']=(object)RL6_Analysis::drift_report();
        return $out;
    }
    /** Only clear the exact remotely installed record; never delete a different local plan. */
    public static function clear_owned(){
        $receipts=get_option(self::RECEIPTS,[]);if(!is_array($receipts))return;
        foreach(['css','js'] as $kind){$key=self::plan_option($kind);$plan=get_option($key,null);if(self::marked($plan))self::invalidate_plan($kind,$plan);}
    }
    /** Read-only: would reconciling this status leave every installed plan and
     * the delivery config unchanged? Only then may a status be accepted while a
     * running sync holds the delivery lock. */
    private static function reconcile_noop($status){
        if(!is_array($status)||empty($status['delivery_allowed'])||!empty($status['paused'])||($status['account_state']??'')==='suspended'||RL6_Optimization_Policy::emergency())return false;
        $old=get_option(self::CONFIG,null);$connection=self::connection();
        $current=is_array($old)&&($old['connection']??null)===$connection&&!empty($old['available'])?self::normalize_config($old['config']??null):null;
        if(array_key_exists('optimization_config',$status)){$c=self::normalize_config($status['optimization_config']);if($c===null||$c!==$current)return false;}
        elseif($current!==null)return false;
        $receipts=get_option(self::RECEIPTS,[]);if(!is_array($receipts))return false;
        foreach(['css','js'] as $kind){
            $plan=get_option(self::plan_option($kind),null);if(!self::marked($plan))continue;
            $receipt=$receipts[$kind]??null;$remote=$status['optimization_bundles'][$kind]??null;
            if(!self::allows_record($kind,$plan)||!is_array($remote)||($remote['available']??null)!==true||($remote['revision']??null)!==($receipt['revision']??null))return false;
        }
        return true;
    }
    /** Every fresh authenticated status can invalidate an owned remote plan,
     * without downloading the bundle on a visitor request. Returns null when a
     * sync holds the delivery lock and reconciliation would be a no-op: the caller
     * accepts the status with a short lease instead of going offline. */
    public static function reconcile_status($status){
        $receipts=get_option(self::RECEIPTS,[]);if(!is_array($receipts))return false;
        global $wpdb;$lock='rl6_delivery_'.md5(DB_NAME.':'.$wpdb->options);
        // Defer only when reconciling would change nothing; any revocation,
        // suspension, pause, emergency, policy or config change fails closed.
        if((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)',$lock))!=='1')return self::reconcile_noop($status)?null:false;
        $download=false;
        try{
            wp_cache_delete(self::RECEIPTS,'options');wp_cache_delete(self::CONFIG,'options');wp_cache_delete('notoptions','options');
            $receipts=get_option(self::RECEIPTS,[]);if(!is_array($receipts)||!self::accept_config($status))return false;
            foreach(['css','js'] as $kind){
                $receipt=$receipts[$kind]??null;$key=self::plan_option($kind);$plan=get_option($key,null);
                $remote=$status['optimization_bundles'][$kind]??null;
                if(!self::marked($plan)){
                    if(self::config()!==null&&!RL6_Optimization_Policy::emergency()&&self::downloadable($kind,$remote,$receipt,$plan,$status))$download=true;
                    continue;
                }
                if(is_array($remote)&&is_int($remote['revision']??null)&&($receipt['connection']??null)===self::connection()&&$remote['revision']<($receipt['revision']??0))return false;
                if(!self::allows_record($kind,$plan)||empty($status['delivery_allowed'])||!empty($status['paused'])||RL6_Optimization_Policy::emergency()||($receipt['connection']??null)!==self::connection()||!is_array($remote)||($remote['available']??null)!==true||($remote['revision']??null)!==($receipt['revision']??null)||($receipt['policy_revision']??null)!==RL6_Optimization_Policy::remote_revision()){
                    if(!self::invalidate_plan($kind,$plan))return false;
                    $receipts=get_option(self::RECEIPTS,[]);
                    if(!RL6_Optimization_Policy::emergency()&&self::downloadable($kind,$remote,is_array($receipts)?($receipts[$kind]??null):null,null,$status))$download=true;
                }
            }
            return true;
        }finally{
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
            if($download)self::request_sync();
        }
    }
    public static function local_option_changed($option){if($option===self::OPT_IN)delete_option(self::OPT_IN);}
    /** Called under the remote-delivery sync lock. A local clear is respected for the same revision. */
    public static function accept($kind,$body,$connection,$policyRevision,$repair=false){
        if(!in_array($kind,['css','js'],true)||!is_array($body)||!array_key_exists('bundle',$body)||!is_int($body['revision']??null)||$body['revision']<0||$body['revision']>2147483647||($body['policy_revision']??null)!==$policyRevision||$connection!==self::connection()||$policyRevision!==RL6_Optimization_Policy::remote_revision())return false;
        $receipts=get_option(self::RECEIPTS,[]);if(!is_array($receipts))return false;
        $old=$receipts[$kind]??null;$key=self::plan_option($kind);$plan=get_option($key,null);$revision=$body['revision'];$bundle=$body['bundle'];
        $sameConnection=is_array($old)&&($old['connection']??null)===$connection;
        if($sameConnection&&$revision<($old['revision']??0))return false;
        if($bundle===null||(is_array($bundle)&&($bundle['revoke']??false)===true)){
            if(self::marked($plan)){delete_option($key);if(get_option($key,null)===$plan)return false;}
            // Only an explicit revoke record is final for this revision. A missing
            // bundle is temporary unavailability (quota, capability, expiry race)
            // and stays recoverable at the same revision once it is available.
            $state=is_array($bundle)?'revoked':'unavailable';
            if($state==='unavailable'&&$sameConnection&&$revision===($old['revision']??null)&&($old['state']??null)==='revoked')$state='revoked';
            $receipts[$kind]=['connection'=>$connection,'revision'=>$revision,'policy_revision'=>$policyRevision,'digest'=>'','state'=>$state,'js_contract'=>2];
            if($sameConnection&&is_int($old['evidence_after']??null))$receipts[$kind]['evidence_after']=$old['evidence_after']; // Evidence of the last installed revision.
            update_option(self::RECEIPTS,$receipts,false);
            return get_option(self::RECEIPTS,[])===$receipts;
        }
        if(!is_array($bundle)||($bundle['schema']??null)!==1||($bundle['kind']??null)!==$kind||($bundle['revoke']??null)!==false||($bundle['expected_revision']??null)!==$revision-1||!is_array($bundle['manifest']??null)||!is_array($bundle['artifacts']??null))return false;
        if($sameConnection&&$revision===($old['revision']??null)&&!(($old['state']??null)==='revoked'&&($old['js_contract']??0)<2&&$kind==='js')&&!self::may_restore($old,$plan,$connection,$policyRevision,$repair,$kind))return true; // Explicit local clears and site code changes remain respected unless the administrator requests recovery.
        if($plan!==null&&!self::marked($plan))return false; // Local approval wins.
        if(self::config()===null)return false;
        // Site code change: install only evidence provably collected after it. A
        // newer revision carrying older retained evidence is not enough.
        $evidence=self::evidence_after($bundle['manifest']);
        if(function_exists('wp_cache_delete'))wp_cache_delete(self::SITE_CHANGES,'options');
        if(self::site_changed_since($kind,['evidence_after'=>$evidence])){
            if(self::marked($plan)){delete_option($key);if(get_option($key,null)===$plan)return false;}
            $receipts[$kind]=['connection'=>$connection,'revision'=>$revision,'policy_revision'=>$policyRevision,'digest'=>'','state'=>'awaiting_fresh_evidence','js_contract'=>2,'evidence_after'=>$evidence];
            update_option(self::RECEIPTS,$receipts,false);
            return get_option(self::RECEIPTS,[])===$receipts;
        }
        $marker=['revision'=>$revision,'policy_revision'=>$policyRevision,'connection'=>$connection];
        if($kind==='css')$ok=RL6_CSS_Delivery::install($bundle['manifest'],$bundle['artifacts'],$marker);
        else $ok=!$bundle['artifacts']&&RL6_JS_Delivery::install($bundle['manifest'],$marker);
        if(!$ok)return false;
        $new=get_option($key,null);if(!is_array($new))return false;
        $receipts[$kind]=['connection'=>$connection,'revision'=>$revision,'policy_revision'=>$policyRevision,'digest'=>self::digest($new),'state'=>'stored_not_verified','js_contract'=>2,'evidence_after'=>$evidence];
        update_option(self::RECEIPTS,$receipts,false);
        RL6_Page_Cache::invalidate();
        if(get_option(self::RECEIPTS,[])!==$receipts){if(get_option($key,null)===$new)delete_option($key);return false;}
        if($repair)self::set_marker(self::LOCAL_CLEARS,$kind,null);
        // A local clear of this revision that raced with the download still wins.
        if(function_exists('wp_cache_delete'))wp_cache_delete(self::LOCAL_CLEARS,'options');
        if(!$repair&&self::locally_cleared($kind,$receipts[$kind])&&get_option($key,null)===$new)delete_option($key);
        return true;
    }
    public static function cron_sync(){
        if(!RL6_Settings::is_connected()||get_transient('rl6_remote_delivery_cron_backoff'))return;
        set_transient('rl6_remote_delivery_cron_backoff',1,900);
        try{$s=RL6_Status::get(true,true);self::sync($s);}catch(\Throwable $e){}
    }
    public static function sync($status,$repair=false){
        if(!RL6_Settings::is_connected()||!is_array($status)||!array_key_exists('optimization_bundles',$status)||!array_key_exists('optimization_policy',$status)||!RL6_Page_Cache::verified_until($status))return false;
        global $wpdb;$lock='rl6_delivery_'.md5(DB_NAME.':'.$wpdb->options);
        if((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)',$lock))!=='1')return false;
        try{
            wp_cache_delete(self::RECEIPTS,'options');wp_cache_delete(self::CONFIG,'options');wp_cache_delete('notoptions','options');
            if(empty($status['delivery_allowed'])||!empty($status['paused'])||RL6_Optimization_Policy::emergency()){self::clear_owned();return false;}
            $connection=self::connection();$token=RL6_Settings::api_token();$rev=RL6_Optimization_Policy::remote_revision();$api=new RL6_API();
            $ok=true;$inventory=self::inventory();if($inventory!==null){$res=$api->request('POST','/v2/plugin/optimization-inventory',$inventory,10,$token);$ok=!is_wp_error($res)&&($res['code']??null)===200;if($ok&&is_array($res['body']['js_analysis']??null)&&$connection===self::connection()&&$rev===RL6_Optimization_Policy::remote_revision())update_option(self::ANALYSIS_RESULTS,['connection'=>$connection,'summary'=>$res['body']['js_analysis']],false);}
            foreach(['css','js'] as $kind){
                if($connection!==self::connection()||$rev!==RL6_Optimization_Policy::remote_revision())return false;
                 $meta=$status['optimization_bundles'][$kind]??null;$receipts=get_option(self::RECEIPTS,[]);$old=is_array($receipts)?($receipts[$kind]??null):null;
                if(!is_array($meta)||!is_int($meta['revision']??null)||!is_bool($meta['available']??null)){$ok=false;continue;}
                $plan=get_option(self::plan_option($kind),null);
                $restore=$meta['available']===true&&self::may_restore($old,$plan,$connection,$rev,$repair,$kind);
                if($meta['revision']===0|| (is_array($old)&&($old['connection']??null)===$connection&&($old['revision']??null)===$meta['revision']&&!$restore&&!($kind==='js'&&($old['state']??null)==='revoked'&&($old['js_contract']??0)<2&&!empty($meta['available']))))continue;
                $res=$api->request('GET','/v2/plugin/optimization-bundles/'.$kind,null,15,$token);
                if(is_wp_error($res)||$res['code']!==200||($res['body']['revision']??null)!==($status['optimization_bundles'][$kind]['revision']??null)||(($meta['available']??false)!==true&&!empty($res['body']['bundle'])&&empty($res['body']['bundle']['revoke']))||!self::accept($kind,$res['body'],$connection,$rev,$repair))$ok=false;
            }
            return $ok;
        }finally{$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
    }
}
