<?php
if (!defined('ABSPATH')) exit;

final class RL6_Performance {
    const CRON = 'rl6_performance_cron';
    const KEY = 'rl6_psi_key';
    const STATE = 'rl6_performance_state';
    const CACHE = 'rl6_performance_cache';
    public static function bypass() { return isset($_GET) && array_key_exists('norl', $_GET); }
    public static function init() {
        if (self::bypass() && !defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
        add_action('send_headers', [__CLASS__, 'headers']);
        add_action('init', [__CLASS__, 'schedule']);
        add_action(self::CRON, [__CLASS__, 'run']);
        add_action('admin_post_rl6_psi_key', [__CLASS__, 'save_key']);
        add_action('admin_post_rl6_psi_refresh', [__CLASS__, 'refresh']);
        add_action('admin_post_rl6_page_sync', [__CLASS__, 'manual_sync']);
        add_action('wp_ajax_rl6_performance_panel', [__CLASS__, 'ajax_panel']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'panel_script']);
    }
    public static function headers() {
        if (self::bypass()) { nocache_headers(); header('Cache-Control: private, no-store, no-cache, max-age=0, must-revalidate', true); header('X-Robots-Tag: noindex', true); header('X-RabbitLoader-Bypass: 1', true); }
    }
    public static function schedule() {
        if (RL6_Settings::is_connected() && !wp_next_scheduled(self::CRON)) wp_schedule_event(time()+10, 'rl6_5min', self::CRON);
    }
    public static function has_key() { return self::key() !== ''; }
    private static function key() { return trim((string)get_option(self::KEY, '')); }
    private static function request($method,$path,$body=null) { return (new RL6_API())->request($method,$path,$body,15); }
    private static function ok($r) { return !is_wp_error($r) && $r['code'] >= 200 && $r['code'] < 300; }
    private static function state() { $s=get_option(self::STATE,[]); return is_array($s)?$s:[]; }
    private static function path_ok($p) { return is_string($p) && strlen($p)<=300 && substr($p,0,1)==='/' && substr($p,0,2)!=='//' && !preg_match('~[?#\\\\\x00-\x1f\x7f]~',$p) && preg_match('//u',$p); }
    private static function url($path) { $u=wp_parse_url(home_url('/')); return $u['scheme'].'://'.$u['host'].(isset($u['port'])?':'.$u['port']:'').$path; }
    private static function verify_bypass($path='/') {
        $u=self::url($path).'?norl';
        $r=wp_remote_get($u,['timeout'=>15,'redirection'=>0,'limit_response_size'=>1024,'headers'=>['Cache-Control'=>'no-cache']]);
        return !is_wp_error($r) && wp_remote_retrieve_response_code($r)===200 && wp_remote_retrieve_header($r,'x-rabbitloader-bypass')==='1' && strpos((string)wp_remote_retrieve_header($r,'cache-control'),'no-store')!==false;
    }
    public static function run($test=true) {
        if (!RL6_Settings::is_connected() || !add_option('rl6_perf_lock',time()+600,'','no')) {
            $lock=(int)get_option('rl6_perf_lock',0); if ($lock && $lock<time()) delete_option('rl6_perf_lock'); return false;
        }
        try {
            $s=self::state(); $did=RL6_Settings::did(); if (($s['did']??'')!==$did) { $s=[]; delete_option(self::CACHE); }
            $rows=array_values(array_filter(RL6_Pages::rows(200),function($r){return self::path_ok($r['path']) && $r['seen']>0;}));
            $prefs=[]; foreach (['cdn','lazy','dims','preload','iframes','fonts','cssbg','preconnect','wpextras'] as $k) $prefs[$k]=RL6_Settings::pref($k);
            if (array_key_exists('html_minify', RL6_Status::get())) $prefs['html_minify']=RL6_Settings::pref('html_minify');
            $hash=hash('sha256',wp_json_encode([$rows,$prefs]));
            if (($s['hash']??'')!==$hash || time()-(int)($s['synced']??0)>86400) {
                $r=self::request('POST','/v2/plugin/pages/sync',['pages'=>$rows,'settings'=>$prefs]);
                if (!self::ok($r)) { $s['error']='Page sync failed'; update_option(self::STATE,$s,false); return false; }
                $s['hash']=$hash; $s['synced']=time();
            }
            $paths=array_column($rows,'path');
            // Advisory worker reports and parser results are fetched only in background sync.
            try {
                $analysisPaths=$paths;
                if(class_exists('RL6_Optimization_Delivery')){
                    $selected=array_values(array_intersect($paths,array_merge(RL6_Optimization_Delivery::discovery_paths('css'),RL6_Optimization_Delivery::discovery_paths('js'))));
                    if($selected){
                        $cursor=(int)get_option('rl6_delivery_analysis_cursor',0);$target=$selected[$cursor%count($selected)];$analysisPaths=[$target];
                        // Keep the homepage in the normal refresh even while advanced
                        // inventory discovery rotates through secondary pages.
                        if(!empty(RL6_Status::get()['static_cdn_base'])&&in_array('/',$paths,true)&&$target!=='/')array_unshift($analysisPaths,'/');
                        update_option('rl6_delivery_analysis_cursor',($cursor+1)%1000000,false);
                        // One bounded anonymous render collects current dependency and
                        // asset identities; discovery paths already bypass page cache.
                        wp_remote_get(self::url($target),['timeout'=>15,'redirection'=>0,'limit_response_size'=>1024,'headers'=>['Cache-Control'=>'no-cache','X-RabbitLoader-Inventory'=>'1']]);
                    }
                }
                RL6_Analysis::refresh($analysisPaths,$paths);
            } catch (\Throwable $e) { /* original assets remain available */ }
            if($test&&class_exists('RL6_Optimization_Delivery'))RL6_Optimization_Delivery::cron_sync();
            $key=self::key(); $kh=hash('sha256',$key); $ph=hash('sha256',wp_json_encode(RL6_Settings::prefs()));
            $active=in_array(true,$prefs,true) || RL6_Settings::pref('defer_js'); $ready=$active && !RL6_Status::paused() && !RL6_Frontend::page_excluded('/') && wp_parse_url(home_url('/'),PHP_URL_PATH)==='/' && self::verify_bypass();
            $event='periodic';
            if ($key!=='' && ($s['key_hash']??'')!==$kh) $event='key_connected';
            elseif (empty($s['did'])) $event='connected';
            elseif ($ready && empty($s['ready'])) $event='optimization_active';
            elseif (($s['prefs_hash']??'')!==$ph) $event='settings_changed';
            elseif (array_diff($paths,$s['paths']??[])) $event='new_page';
            $r=self::request('POST','/v2/plugin/performance/touch',['ready'=>$ready,'customer_key'=>$key!=='','event'=>$event,'paths'=>$paths]);
            if (self::ok($r)) { $s['did']=$did; $s['key_hash']=$kh; $s['prefs_hash']=$ph; $s['ready']=$ready; $s['paths']=$paths; $s['error']=$ready?'':'PageSpeed paused: optimization or bypass not verified'; }
            else $s['error']='Performance synchronization failed';
            update_option(self::STATE,$s,false);
            if ($ready && $test && $key!=='' && self::ok($r)) self::customer_job($key);
            self::fetch(); return self::ok($r);
        } finally { delete_option('rl6_perf_lock'); }
    }
    private static function customer_job($key) {
        if (function_exists('set_time_limit')) @set_time_limit(500);
        $r=self::request('POST','/v2/plugin/performance/claim',(object)[]); if (!self::ok($r) || empty($r['body']['job'])) return;
        $j=$r['body']['job']; $path=$j['path']??''; $lease=$j['lease']??'';
        if (!self::path_ok($path) || $path==='/' || !preg_match('/^[a-f0-9]{24}$/',$lease)) return;
        $out=['path'=>$path,'lease'=>$lease,'failed'=>true];
        if (!RL6_Frontend::page_excluded($path) && self::verify_bypass($path)) {
            $scores=[]; foreach (['before_mobile','before_desktop','after_mobile','after_desktop'] as $kind) {
                list($phase,$device)=explode('_',$kind); $sample=self::google($key,self::url($path).($phase==='before'?'?norl':''),$device,$phase==='before');
                if ($sample===null) break; $scores[$kind]=$sample;
            }
            if (count($scores)===4) $out=['path'=>$path,'lease'=>$lease,'scores'=>$scores];
        }
        self::request('POST','/v2/plugin/performance/result',$out);
    }
    private static function google($key,$url,$device,$before) {
        $endpoint='https://www.googleapis.com/pagespeedonline/v5/runPagespeed?'.http_build_query(['url'=>$url,'strategy'=>$device,'category'=>'performance','key'=>$key],'','&',PHP_QUERY_RFC3986);
        $r=wp_remote_get($endpoint,['timeout'=>100,'redirection'=>0,'limit_response_size'=>24*1024*1024]);
        if (is_wp_error($r)||wp_remote_retrieve_response_code($r)!==200) return null;
        $d=json_decode(wp_remote_retrieve_body($r),true); $l=$d['lighthouseResult']??[]; $score=$l['categories']['performance']['score']??null;
        if (!empty($l['runtimeError'])||!is_numeric($score)||$score<0||$score>1) return null;
        if ($before) { parse_str((string)wp_parse_url($l['finalUrl']??'',PHP_URL_QUERY),$q); if (!array_key_exists('norl',$q)) return null; }
        $out=['score'=>(int)round($score*100)]; foreach (['lcp_ms'=>'largest-contentful-paint','fcp_ms'=>'first-contentful-paint','cls'=>'cumulative-layout-shift','tbt_ms'=>'total-blocking-time','speed_index_ms'=>'speed-index','bytes'=>'total-byte-weight'] as $field=>$audit) { $v=$l['audits'][$audit]['numericValue']??null; if (is_numeric($v)&&is_finite((float)$v)&&$v>=0) $out[$field]=(float)$v; }
        return $out;
    }
    private static function fetch() {
        $map=[]; for($p=1;$p<=10;$p++){ $r=self::request('GET','/v2/plugin/performance?limit=100&page='.$p); if(!self::ok($r)) return; $rows=$r['body']['results']??[]; if(!is_array($rows)) return; foreach($rows as $row) { if(isset($row['path'])) { unset($row['lease']); $map[$row['path']]=$row; } } if(count($rows)<100) break; }
        $old=self::results();
        foreach ($map as $path=>&$row) { if (empty($row['scores']) && !empty($old[$path]['scores'])) { $row['scores']=$old[$path]['scores']; $row['tested_at']=$old[$path]['tested_at']??''; } } unset($row);
        update_option(self::CACHE,$map+$old,false);
    }
    public static function results() { $s=self::state(); if (($s['did']??'')!==RL6_Settings::did()) return []; $v=get_option(self::CACHE,[]); return is_array($v)?$v:[]; }
    private static function guard($action) { if (!current_user_can('manage_options')) wp_die('Not allowed',403); check_admin_referer($action); }
    private static function back($msg,$tab='overview') { wp_safe_redirect(add_query_arg(['page'=>'rabbitloader','tab'=>$tab,'rl6_msg'=>$msg],admin_url('admin.php'))); exit; }
    public static function save_key() { self::guard('rl6_psi_key'); $key=isset($_POST['remove'])?'':trim(sanitize_text_field(wp_unslash($_POST['psi_key']??''))); if ($key!==''&&!preg_match('/^[A-Za-z0-9_-]{20,150}$/',$key)) self::back('Invalid API key format.','pages'); update_option(self::KEY,$key,false); self::back($key===''?'API key removed.':'API key saved. Testing starts on the next scheduled run.','pages'); }
    public static function refresh() { self::guard('rl6_psi_refresh'); $path=sanitize_text_field(wp_unslash($_POST['path']??'/')); if (!self::path_ok($path)) self::back('Invalid page.'); $r=self::request('POST','/v2/plugin/performance/refresh',['path'=>$path]); self::back(self::ok($r)?'PageSpeed refresh queued.':'Refresh unavailable: test not ready, already running or rate limited.',$path==='/'?'overview':'pages'); }
    public static function manual_sync() { self::guard('rl6_page_sync'); self::back(self::run(false)?'Pages synchronized.':'Synchronization unavailable; see PageSpeed status.','pages'); }
    public static function refresh_form($path) { echo '<form class="rl6-inline" method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="rl6_psi_refresh"><input type="hidden" name="path" value="'.esc_attr($path).'">'; wp_nonce_field('rl6_psi_refresh'); echo '<button class="rl6-btn rl6-btn--outline" type="submit">Refresh score</button></form>'; }
    public static function settings_ui() { echo '<section class="rl6-card rl6-pane"><h2 class="rl6-h2">PageSpeed API key</h2><p class="rl6-label">Homepage tests are included. Connect your Google PageSpeed Insights API key for internal pages. The key stays in WordPress.</p><form class="rl6-psi-key" method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="rl6_psi_key">'; wp_nonce_field('rl6_psi_key'); echo '<input type="password" name="psi_key" autocomplete="new-password" placeholder="'.(self::key()!==''?'Key saved — enter to replace':'Enter Google API key').'" required><button class="rl6-btn rl6-btn--primary">Save key</button>'; if(self::key()!=='') echo '<button class="rl6-btn rl6-btn--outline" name="remove" value="1" formnovalidate>Remove key</button>'; echo '</form><a href="https://developers.google.com/speed/docs/insights/v5/get-started" target="_blank" rel="noopener">Get an API key ↗</a> · <a href="https://console.cloud.google.com/apis/credentials" target="_blank" rel="noopener">Google Cloud credentials ↗</a></section>'; }
    public static function status_label($j) {
        $state=$j['state']??'';
        $labels=['queued'=>'Waiting for PageSpeed test','running'=>'Google PageSpeed analysis running','testing'=>'Google PageSpeed analysis running','retry'=>'Test failed — retry scheduled','ready'=>'Analysis complete','paused'=>'Testing paused','pending'=>'Waiting for PageSpeed test'];
        return $labels[$state]??($state!==''?ucfirst($state):'Waiting for first test');
    }
    public static function panel_script($hook) {
        if ($hook!=='toplevel_page_rabbitloader' || !RL6_Settings::is_connected()) return;
        wp_enqueue_script('rl6-performance-panel',RL6_URL.'admin/performance-panel.js',[],RL6_VERSION,true);
        wp_localize_script('rl6-performance-panel','RL6Panel',['url'=>admin_url('admin-ajax.php'),'nonce'=>wp_create_nonce('rl6_performance_panel')]);
    }
    public static function ajax_panel() {
        if (!current_user_can('manage_options') || !RL6_Settings::is_connected()) wp_send_json_error(null,403);
        check_ajax_referer('rl6_performance_panel','nonce');
        // Read only: no Google test or upload is initiated by polling.
        $s=self::state(); $did=RL6_Settings::did();
        if (($s['did']??'')===$did) self::fetch();
        ob_start(); self::overview_ui(); $html=ob_get_clean();
        wp_send_json_success(['html'=>$html]);
    }
    public static function overview_ui() {
        $rows=self::results(); $j=$rows['/']??[]; $s=self::state(); echo '<section id="rl6-performance-panel" class="rl6-card rl6-pane"><div class="rl6-head"><h2 class="rl6-h2">Homepage performance</h2>'; self::refresh_form('/'); echo '</div><div class="rl6-psi-grid">';
        foreach(['mobile'=>'Mobile','desktop'=>'Desktop'] as $device=>$label){ $b=$j['scores']['before_'.$device]['score']??null; $a=$j['scores']['after_'.$device]['score']??null; echo '<div class="rl6-psi-card"><strong>'.esc_html($label).'</strong><div class="rl6-psi-ring" style="--score:'.esc_attr($a===null?0:(int)$a).';--ring:'.esc_attr($a===null?'#dce7ee':($a>=90?'#159b70':($a>=50?'#e6a23c':'#d64e45'))).'"><span>'.esc_html($a===null?'—':$a).'</span></div><p>Before <b>'.esc_html($b===null?'—':$b).'</b> · After <b>'.esc_html($a===null?'—':$a).'</b></p></div>'; }
        echo '</div><p class="rl6-label">'.esc_html(!empty($j['tested_at'])?'Last tested: '.wp_date('M j, Y H:i',strtotime($j['tested_at'])):'No completed measurement yet').'</p>';
        echo '<div class="rl6-progress-panel" aria-live="polite"><h3>Homepage optimization &amp; analysis</h3>';
        $home=null; foreach(RL6_Pages::rows(200) as $row) { if ($row['path']==='/') { $home=$row; break; } }
        $found=(int)($home['found']??0); $on=(int)($home['on']??0); $pct=$found?min(100,round(100*$on/$found)):0;
        echo '<div class="rl6-progress-line"><strong>Homepage images on CDN</strong><span>'.esc_html($found?$on.' / '.$found:'Waiting for discovery').'</span></div><progress max="100" value="'.esc_attr($pct).'"></progress>';
        echo '<p class="rl6-test-state"><strong>'.esc_html(self::status_label($j)).'</strong></p>';
        if (($j['state']??'')!=='ready') echo '<p class="rl6-label">Scores appear automatically when Google finishes. Previously measured scores remain visible while refreshing.</p>';
        if (!empty($s['error'])) echo '<p class="rl6-label">'.esc_html($s['error']).'</p>';
        if (!empty($j['scores'])) { echo '<div class="rl6-perf-metrics">'; foreach(['mobile'=>'Mobile','desktop'=>'Desktop'] as $d=>$label) {
            $b=$j['scores']['before_'.$d]??[]; $a=$j['scores']['after_'.$d]??[];
            echo '<div><strong>'.esc_html($label).'</strong>';
            if(isset($b['bytes'],$a['bytes'])) echo '<p>Page weight: '.esc_html(size_format($b['bytes'],1).' → '.size_format($a['bytes'],1)).'</p>';
            if(isset($b['lcp_ms'],$a['lcp_ms'])) echo '<p>LCP: '.esc_html(number_format($b['lcp_ms']/1000,2).'s → '.number_format($a['lcp_ms']/1000,2).'s').'</p>';
            echo '</div>'; } echo '</div>'; }
        echo '</div></section>';
    }
}
