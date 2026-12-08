<?php
if (!defined('ABSPATH')) exit;

/** Static CDN pilot. Only immutable, locally available, server-published JavaScript and CSS.
 * All network work occurs in the existing analysis refresh cron. */
final class RL6_Static_CDN
{
    const OPTION = 'rl6_static_cdn_receipts';
    const MAX_BYTES = 1048576;
    const MAX_LEASE = 3600;
    private static $lastPublicationStart = 0;
    private static function hex($s) { return is_string($s) && preg_match('/^[a-f0-9]{64}$/D',$s); }
    private static function base($status)
    {
        $base=$status['static_cdn_base']??'';
        if (!is_string($base)||!preg_match('~^https://[a-z0-9.-]+\.[a-z0-9-]+$~D',$base)||$base===rtrim((string)($status['cdn_base']??''),'/')||empty($status['delivery_allowed'])||!empty($status['paused'])||empty($status['browser_analysis'])||!RL6_Settings::is_connected()) return '';
        return $base;
    }
    private static function identity($base)
    {
        return ['did'=>RL6_Settings::did(),'connection'=>hash('sha256',RL6_Settings::api_token()),'base'=>$base];
    }
    private static function rows($base)
    {
        $state=get_option(self::OPTION,[]); $id=self::identity($base);
        if (!is_array($state)||($state['identity']??null)!==$id||!is_array($state['pages']??null)) return [];
        return $state['pages'];
    }
    private static function file($name,$kind='js')
    {
        if (!self::hex($name)||!in_array($kind,['js','css'],true))return null;
        $u=wp_get_upload_dir(); $base=RL6_Assets::secure_upload_url($u['baseurl']??'');
        if (!empty($u['error'])||empty($u['basedir'])||rtrim($base,'/')!==rtrim(home_url('/wp-content/uploads'),'/'))return null;
        $parent=realpath($u['basedir']);$dir=realpath(rtrim($u['basedir'],'/\\').'/rl6-assets');
        if (!$parent||!$dir||strpos($dir,$parent.DIRECTORY_SEPARATOR)!==0)return null;
        $file=$dir.'/'.$name.'.'.$kind;if(is_link($file)||!is_file($file)||!is_readable($file))return null;
        return ['path'=>$file,'url'=>rtrim($base,'/').'/rl6-assets/'.$name.'.'.$kind];
    }
    private static function valid_local($name,$sha,$size,$kind='js')
    {
        if (!self::hex($sha)||!is_int($size)||$size<1||$size>self::MAX_BYTES)return null;
        $file=self::file($name,$kind);
        return $file&&@filesize($file['path'])===$size&&hash_equals($sha,(string)@hash_file('sha256',$file['path']))?$file:null;
    }
    /** Original scripts must resolve to public WordPress static files under ABSPATH.
     * No HTTP fetches, arbitrary uploads, encoded paths, symlinks outside the tree,
     * or query parameters other than a conventional version token. */
    private static function original_file($url,$source,$sha,$size,$kind='js')
    {
        if(!is_string($url)||strlen($url)>2048||!self::hex($source)||!hash_equals($source,hash('sha256',$url))||!self::hex($sha)||!is_int($size)||$size<1||$size>self::MAX_BYTES)return null;
        $u=parse_url($url);$home=parse_url(home_url('/'));
        if(!is_array($u)||!is_array($home)||($u['scheme']??'')!=='https'||($home['scheme']??'')!=='https'||strtolower($u['host']??'')!==strtolower($home['host']??'')||($u['port']??443)!==($home['port']??443)||isset($u['user'])||isset($u['pass'])||isset($u['fragment'])||!in_array($home['path']??'/', ['', '/'],true))return null;
        $path=$u['path']??'';
        if($kind==='css'&&preg_match('~^/wp-content/uploads/rl6-assets/([a-f0-9]{64})\.css$~D',$path,$m)){
            if(isset($u['query']))return null;
            $f=self::valid_local($m[1],$sha,$size,'css');return $f&&$f['url']===$url?$f:null;
        }
        $pattern=$kind==='css'?'~^/wp-(?:includes|content/(?:plugins|themes)/[A-Za-z0-9_-]+)/(?:[A-Za-z0-9_.-]+/)*[A-Za-z0-9_.-]+\.css$~D':'~^/wp-(?:includes/js|content/(?:plugins|themes)/[A-Za-z0-9_-]+)/(?:[A-Za-z0-9_.-]+/)*[A-Za-z0-9_.-]+\.js$~D';
        if(!preg_match($pattern,$path)||strpos($path,'..')!==false||($kind==='js'&&preg_match('~payment|checkout|stripe|paypal|analytics|tracking|recaptcha|consent|captcha|woocommerce|contact-form|elementor|webpack~i',$path))||isset($u['query'])&&!preg_match('~^(?:ver|v)=[A-Za-z0-9._-]{1,100}$~D',$u['query']))return null;
        $root=realpath(ABSPATH);$file=realpath(rtrim(ABSPATH,'/\\').$path);
        if(!$root||!$file||strpos($file,$root.DIRECTORY_SEPARATOR)!==0||!is_file($file)||!is_readable($file)||@filesize($file)!==$size||!hash_equals($sha,(string)@hash_file('sha256',$file)))return null;
        return ['path'=>$file,'url'=>$url];
    }
    private static function receipt_file($name,$r)
    {
        $mode=$r['mode']??'';
        return in_array($mode,['original','css'],true)?self::original_file($r['url']??null,$r['source']??null,$r['sha']??null,$r['bytes']??null,$mode==='css'?'css':'js'):self::valid_local($name,$r['sha']??null,$r['bytes']??null);
    }
    private static function target($base,$sha,$kind='js')
    {
        return $base.'/static/v1/'.RL6_Settings::did().'/'.$sha.'.'.$kind;
    }
    private static function feature_allowed($mode,$status,$path)
    {
        // Pilot uses existing minification permissions; independent CDN switches are a separate change.
        if($mode==='css')return !empty($status['css_minify'])&&RL6_Optimization_Policy::permits('css_minify',$path);
        if(in_array($mode,['minify','original'],true))return !empty($status['js_minify'])&&RL6_Optimization_Policy::permits('js_minify',$path);
        if($mode==='combine')return RL6_Optimization_Policy::permits('js_combine',$path)&&class_exists('RL6_Optimization_Delivery')&&RL6_Optimization_Delivery::remote_preference('js','js_combine',false);
        return false;
    }
    private static function safe_report($report)
    {
        return ($report['profiles']['desktop']['static_cdn_safe']??false)===true&&($report['profiles']['mobile']['static_cdn_safe']??false)===true;
    }
    /** A policy/configuration update can revoke the authorization lease while
     * the status transient is still cached. Refresh only in the background.
     * The normal visitor path remains network-free. */
    public static function refresh_status($status)
    {
        if(self::base($status)!==''&&!RL6_Page_Cache::verified_until($status))return RL6_Status::get(true,true);
        return $status;
    }
    /** An immutable object belongs to the site, not a page. Reuse its still-valid
     * receipt only after this page's own fresh report and local bytes independently
     * identify the exact same asset. Never extend the verification lease here. */
    private static function shared_receipt($pages,$path,$name,$candidate,$now)
    {
        $best=null;
        foreach($pages as $other=>$items){
            if($other===$path||!is_array($items))continue;
            $r=$items[$name]??null;
            if(!is_array($r)||array_intersect_key($r,$candidate)!==$candidate||!is_int($r['until']??null)||$r['until']<=$now+60||$r['until']>$now+self::MAX_LEASE)continue;
            if($best===null||$r['until']>$best['until'])$best=$r;
        }
        return $best;
    }
    /** At most three network operations per page per normal analysis sync.
     * Return bounded diagnostic codes, never credentials, paths on disk or response bodies. */
    public static function refresh($api,$path,$report,$assets,$status,$timeout,&$details=null)
    {
        $details=['css_report'=>min(6,count((array)($report['static_css']??[]))), 'css_enabled'=>self::feature_allowed('css',$status,$path), 'css_local'=>0, 'css_due'=>0, 'css_attempted'=>0, 'css_published'=>0, 'css_cooldown'=>0, 'css_last_result'=>'not_attempted'];
        $base=self::base($status);
        if($base==='')return 'cdn_not_enabled_or_site_unavailable';
        if($timeout<2)return 'analysis_budget_exhausted';
        if(!RL6_Page_Cache::verified_until($status))return 'authorization_lease_unavailable';
        $pages=self::rows($base);$old=is_array($pages[$path]??null)?$pages[$path]:[];$rows=$old;
        $candidates=[];$now=time();
        $result=!self::safe_report($report)?'cdn_safety_evidence_missing':(!self::feature_allowed('minify',$status,$path)&&!self::feature_allowed('combine',$status,$path)&&!self::feature_allowed('css',$status,$path)?'no_enabled_static_asset_feature':'no_matching_local_asset');
        $originals=[];
        if(self::safe_report($report)&&($report['validation_schema']??0)>=8&&self::feature_allowed('original',$status,$path))foreach(array_slice((array)($report['static_original_js']??[]),0,6) as $a){
            if(!is_array($a)||!self::hex($a['url_sha256']??null)||!self::hex($a['sha256']??null)||!is_string($a['url']??null)||!is_int($a['bytes']??null))continue;
            $name=hash('sha256','original|'.$a['url']);
            $r=['mode'=>'original','source'=>$a['url_sha256'],'sha'=>$a['sha256'],'bytes'=>$a['bytes'],'url'=>$a['url']];
            if(self::receipt_file($name,$r))$originals[$name]=$r;
        }
        if(self::safe_report($report)&&($report['validation_schema']??0)>=9&&self::feature_allowed('css',$status,$path))foreach(array_slice((array)($report['static_css']??[]),0,6) as $a){
            if(!is_array($a)||!self::hex($a['url_sha256']??null)||!self::hex($a['sha256']??null)||!is_string($a['url']??null)||!is_int($a['bytes']??null))continue;
            $name=hash('sha256','css|'.$a['url']);
            $r=['mode'=>'css','source'=>$a['url_sha256'],'sha'=>$a['sha256'],'bytes'=>$a['bytes'],'url'=>$a['url']];
            if(self::receipt_file($name,$r)){$originals[$name]=$r;++$details['css_local'];}
        }
        foreach($originals as $name=>$candidate){
            $shared=self::shared_receipt($pages,$path,$name,$candidate,$now);
            if($shared!==null&&($rows[$name]['until']??0)<$shared['until']){
                $rows[$name]=$shared;$result='verified_cdn_receipt';
            }
        }
        foreach($rows as $name=>$r){
            if (!is_array($r)||!self::hex($name)||!self::hex($r['sha']??null)||!self::feature_allowed($r['mode']??'',$status,$path)||!self::safe_report($report)) {unset($rows[$name]);continue;}
            if(in_array($r['mode']??'',['original','css'],true)&&(!isset($originals[$name])||array_intersect_key($r,$originals[$name])!==$originals[$name])){unset($rows[$name]);continue;}
            if(($r['until']??0)<=$now+900)$candidates[$name]=$r;else $result='verified_cdn_receipt';
        }
        if(self::safe_report($report)){
            $observed=[];foreach((array)($report['static_local_js']??[]) as $a)if(is_array($a)&&self::hex($a['name']??null))$observed[$a['name']]=$a['sha256']??'';
            $outputs=[];foreach((array)($report['assets']??[]) as $a)if(is_array($a)&&($a['kind']??'')==='js'&&self::hex($a['source_sha256']??null))$outputs[$a['source_sha256']]=$a['output_sha256']??'';
            if(self::feature_allowed('minify',$status,$path))foreach($assets as $k=>$a){
                if(strpos($k,'js:')!==0||!is_array($a))continue;$source=substr($k,3);$name=$a['name']??'';$sha=$a['output']??'';
                if(!self::hex($source)||!self::hex($name)||!self::hex($sha)||hash('sha256','rl-parser-v1|js|'.$source.'|'.$sha)!==$name||(($outputs[$source]??null)!==$sha&&($observed[$name]??null)!==$sha)||isset($rows[$name]))continue;
                $candidates[$name]=['mode'=>'minify','source'=>$source,'sha'=>$sha,'bytes'=>(int)($a['bytes']??0)];
            }
            if(self::feature_allowed('combine',$status,$path))foreach(array_merge((array)($report['static_js_bundles']??[]),array_filter((array)($report['static_local_js']??[]),static function($a){return is_array($a)&&($a['name']??null)===($a['sha256']??'');})) as $a){
                if(!is_array($a)||!self::hex($a['sha256']??null)||isset($rows[$a['sha256']]))continue;
                $candidates[$a['sha256']]=['mode'=>'combine','source'=>'','sha'=>$a['sha256'],'bytes'=>(int)($a['bytes']??0)];
            }
        }
        foreach($originals as $name=>$r)if(!isset($rows[$name]))$candidates[$name]=$r;
        // Do not put the same failed assets ahead of untouched candidates.
        // Legacy rows have retry_after but no last_attempt; rank them as retries.
        uasort($candidates,static function($a,$b)use($now){
            $rank=static function($r)use($now){
                if(($r['until']??0)>$now)return 2;
                return !empty($r['last_attempt'])||!empty($r['retry_after'])?1:0;
            };
            return ($rank($a)<=>$rank($b))?:((int)($a['last_attempt']??$a['retry_after']??0)<=>(int)($b['last_attempt']??$b['retry_after']??0));
        });
        // The per-page batch has only three slots. Interleave CSS and JS instead
        // of letting a large stream of newly observed scripts consume all slots.
        // Keep the existing retry ranking within each category; cooling-down
        // candidates are excluded here, not allowed to consume a reserved slot.
        $cssQueue=[];$jsQueue=[];$cooling=[];
        foreach($candidates as $name=>$r){
            if(($r['retry_after']??0)>$now){$cooling[$name]=$r;if(($r['mode']??'')==='css')++$details['css_cooldown'];continue;}
            if(($r['mode']??'')==='css'){$cssQueue[$name]=$r;++$details['css_due'];}else $jsQueue[$name]=$r;
        }
        $ordered=[];$cssKeys=array_keys($cssQueue);$jsKeys=array_keys($jsQueue);
        for($i=0;$i<max(count($cssKeys),count($jsKeys));++$i){
            if(isset($cssKeys[$i]))$ordered[$cssKeys[$i]]=$cssQueue[$cssKeys[$i]];
            if(isset($jsKeys[$i]))$ordered[$jsKeys[$i]]=$jsQueue[$jsKeys[$i]];
        }
        $candidates=$ordered+$cooling;
        $deadline=microtime(true)+$timeout;$attempts=0;
        foreach($candidates as $name=>$r){
            if(!isset($r['mode'],$r['source'])||!self::receipt_file($name,$r)){unset($rows[$name]);$result='local_asset_missing_or_checksum_mismatch';continue;}
            // Avoid hammering an unavailable CDN. A later ordinary cron retries.
            if(($r['retry_after']??0)>$now){$result='publication_retry_cooldown';continue;}
            if($attempts>=3)break;
            $wait=max(0,2.1-(microtime(true)-self::$lastPublicationStart));
            if(microtime(true)+$wait+2>$deadline)break;
            if($wait>0)usleep((int)ceil($wait*1000000));
            self::$lastPublicationStart=microtime(true);++$attempts;
            $isCSS=$r['mode']==='css';if($isCSS)++$details['css_attempted'];
            $r['last_attempt']=time();
            $requestTimeout=max(1,(int)floor($deadline-self::$lastPublicationStart));
            $reply=$api->request('POST','/v2/plugin/analysis/static-cdn' ,['path'=>$path,'mode'=>$r['mode'],'source_sha256'=>$r['source'],'output_sha256'=>$r['sha'],'bytes'=>$r['bytes']],$requestTimeout);
            $b=!is_wp_error($reply)&&($reply['code']??0)===200?($reply['body']??[]):[];
            $lease=$b['lease_seconds']??0;
            if(is_array($b)&&($b['url']??null)===self::target($base,$r['sha'],$r['mode']==='css'?'css':'js')&&($b['sha256']??null)===$r['sha']&&($b['bytes']??null)===$r['bytes']&&is_int($lease)&&$lease>=60&&$lease<=self::MAX_LEASE){
                $r['until']=time()+$lease;$r['retry_after']=0;$rows[$name]=$r;$result='verified_cdn_receipt';
                if($isCSS){++$details['css_published'];$details['css_last_result']=$result;}
            }else{
                $code=!is_wp_error($reply)?(int)($reply['code']??0):0;
                if($code===429){$result='publication_rate_limited';if($isCSS)$details['css_last_result']=$result;break;}
                $r['until']=0;$r['retry_after']=time()+($code===503||$code===0?120:900);$rows[$name]=$r;
                $result=$code===200?'publication_receipt_invalid':($code>=100&&$code<=599?'publication_http_'.$code:'publication_transport_failed');
                if($isCSS)$details['css_last_result']=$result;
            }
        }
        $rows=array_slice($rows,-26,null,true);$pages[$path]=$rows;
        if($rows!==$old){
            update_option(self::OPTION,['identity'=>self::identity($base),'pages'=>array_slice($pages,-50,null,true)],false);
            RL6_Sync::purge_page_cache(home_url($path));
        }
        return $result;
    }
    private static function active_rows($status,$path)
    {
        $base=self::base($status);if($base===''||RL6_Page_Cache::verified_until($status)<=time())return [];
        $out=[];foreach((array)(self::rows($base)[$path]??[]) as $name=>$r){
            if(is_array($r)&&self::hex($name)&&self::hex($r['sha']??null)&&is_int($r['until']??null)&&$r['until']>time()&&$r['until']<=time()+self::MAX_LEASE&&self::feature_allowed($r['mode']??'',$status,$path))$out[$name]=$r;
        }
        return $out;
    }
    /** Admin-only readout: publication receipts are not proof of HTML delivery. */
    public static function receipt_summary($status,$path)
    {
        $counts=['original'=>0,'css'=>0,'minify'=>0,'combine'=>0];
        foreach(self::active_rows($status,$path) as $name=>$r){
            $mode=$r['mode']??'';
            if(isset($counts[$mode])&&self::receipt_file($name,$r))++$counts[$mode];
        }
        return $counts;
    }
    public static function lease_until($status,$path)
    {
        $until=PHP_INT_MAX;foreach(self::active_rows($status,$path) as $r)$until=min($until,$r['until']);return $until;
    }
    private static function safe_document($html)
    {
        if(headers_sent()||preg_match('~<\s*base\b|\bcontent-security-policy\b|<script\b[^>]*\bnonce\s*=~i',$html))return false;
        foreach(headers_list() as $header){
            if(preg_match('~^(?:cross-origin-embedder-policy|x-content-security-policy|x-webkit-csp|content-security-policy-report-only):~i',$header))return false;
            if(preg_match('~^content-security-policy:\s*(.*)$~i',$header,$m))foreach(explode(';',$m[1]) as $v)if(!in_array(strtolower(trim($v)),['','upgrade-insecure-requests','block-all-mixed-content'],true))return false;
        }
        return true;
    }
    /** Last HTML pass, after reviewed local JS/CSS transformations. Preserve tag
     * order, and never change a URL that also has a separate preload/reference. */
    public static function apply($html,$status,$path)
    {
        if(!is_string($html)||strlen($html)>4194304||!class_exists('WP_HTML_Tag_Processor')||!empty($_SERVER['HTTP_X_RABBITLOADER_INVENTORY'])||!empty($_SERVER['HTTP_X_RABBITLOADER_STATIC_ANALYSIS'])||!empty($_SERVER['HTTP_AUTHORIZATION'])||!empty($_SERVER['QUERY_STRING'])||!empty($_GET)||is_user_logged_in()||!self::safe_document($html))return $html;
        $rows=self::active_rows($status,$path);if(!$rows)return $html;
        $base=self::base($status);$targets=[];$budget=4194304;
        foreach($rows as $name=>$r){
            if(($r['bytes']??0)>$budget)continue;
            $file=self::receipt_file($name,$r);if(!$file||substr_count($html,$file['url'])!==1)continue;
            $budget-=$r['bytes'];$targets[$file['url']]=$r;
        }
        if(!$targets)return $html;
        $tags=new WP_HTML_Tag_Processor($html);
        while($tags->next_tag('SCRIPT')){
            $src=$tags->get_attribute('src');if(!is_string($src)||!isset($targets[$src])||($targets[$src]['mode']??'')==='css')continue;
            $type=$tags->get_attribute('type');if($type!==null&&!in_array(strtolower(trim((string)$type)),['','text/javascript','application/javascript'],true))continue;
            foreach(['integrity','crossorigin','nonce','onload','onerror','referrerpolicy','data-no-optimize'] as $attr)if($tags->get_attribute($attr)!==null)continue 2;
            if(strpos((string)$tags->get_attribute('class'),'rl-skip')!==false)continue;
            $r=$targets[$src];
            if(($r['mode']??'')==='original'){
                if(!method_exists($tags,'get_attribute_names_with_prefix'))continue;
                $names=$tags->get_attribute_names_with_prefix('');
                if(!is_array($names)||array_diff($names,['src','type','id','class','async','defer','fetchpriority','data-wp-strategy']))continue;
            }
            $tags->set_attribute('src',self::target($base,$r['sha']));
            $tags->set_attribute('integrity','sha256-'.base64_encode(hex2bin($r['sha'])));$tags->set_attribute('crossorigin','anonymous');
        }
        $html=$tags->get_updated_html();
        $tags=new WP_HTML_Tag_Processor($html);
        while($tags->next_tag('LINK')){
            $href=$tags->get_attribute('href');if(!is_string($href)||!isset($targets[$href])||($targets[$href]['mode']??'')!=='css')continue;
            if(strtolower(trim((string)$tags->get_attribute('rel')))!=='stylesheet'||!in_array(strtolower(trim((string)$tags->get_attribute('type'))),['','text/css'],true)||strpos((string)$tags->get_attribute('class'),'rl-skip')!==false)continue;
            // Keep preloads, async loaders, disabled sheets, alternate sheets and custom attributes local.
            if(!method_exists($tags,'get_attribute_names_with_prefix'))continue;
            $names=$tags->get_attribute_names_with_prefix('');
            if(!is_array($names)||array_diff($names,['rel','href','id','class','type','media']))continue;
            $r=$targets[$href];
            $tags->set_attribute('href',self::target($base,$r['sha'],'css'));
            $tags->set_attribute('integrity','sha256-'.base64_encode(hex2bin($r['sha'])));$tags->set_attribute('crossorigin','anonymous');
        }
        return $tags->get_updated_html();
    }
}
