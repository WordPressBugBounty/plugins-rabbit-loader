<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__.'/class-optimization-policy.php';

/** Phase 4C: explicitly approved, expiring CSS/font delivery; no remote code or public writes. */
final class RL6_CSS_Delivery
{
    const PLAN = 'rl6_css_delivery_plan';
    const DISCOVERY = 'rl6_css_discovery_paths';
    const INVENTORY = 'rl6_css_inventory';
    const CONTROLS = 'rl6_css_delivery_controls';
    const EXCLUSIONS = 'rl6_css_excluded_urls';
    const MAX_PAGES = 20;
    const MAX_VARIANTS = 2;
    const MAX_GROUPS = 8;
    const MAX_SOURCES = 12;
    const MAX_CRITICAL = 65536;
    const MAX_ASSET = 1048576;
    const MAX_ASSETS = 400; // Existing generated CSS/JS directory cap, not a new quota.
    const MAX_MANIFEST = 131072;
    const MAX_INSTALL_BYTES = 4194304;
    const MAX_READ_BYTES = 8388608;
    const MAX_HTML = 4194304;
    const MAX_LIFETIME = 604800;

    private static $cache_evidence = null;

    public static function init()
    {
        add_action('template_redirect', [__CLASS__, 'protect_cache'], 0);
        // Remote plans are bound to the exact input document and source bytes:
        // content edits keep them (drift detection requests fresh evidence);
        // theme/plugin code changes withdraw them. Local plans keep clearing.
        foreach (['save_post','deleted_post','trashed_post','untrashed_post','wp_update_nav_menu','customize_save_after','edited_term','delete_term'] as $hook) {
            add_action($hook, [__CLASS__, 'content_changed'], 10, 0);
        }
        foreach (['switch_theme','activated_plugin','deactivated_plugin'] as $hook) add_action($hook, [__CLASS__, 'code_changed'], 10, 0);
        add_action('upgrader_process_complete', [__CLASS__, 'upgraded'], 10, 2);
    }
    public static function content_changed()
    {
        if (!class_exists('RL6_Optimization_Delivery') || !RL6_Optimization_Delivery::site_changed('css',false)) self::clear();
    }
    public static function code_changed()
    {
        if (!class_exists('RL6_Optimization_Delivery') || !RL6_Optimization_Delivery::site_changed('css',true)) self::clear();
    }
    public static function upgraded($upgrader=null,$extra=[])
    {
        if (class_exists('RL6_Optimization_Delivery') && RL6_Optimization_Delivery::self_upgrade($extra,$upgrader) && RL6_Optimization_Delivery::site_changed('css',false)) return;
        self::code_changed();
    }
    private static function hex($s) { return is_string($s) && preg_match('/^[a-f0-9]{64}$/D',$s)===1; }
    private static function path_ok($path)
    {
        return is_string($path) && strlen($path)<=512 && preg_match('~^/[A-Za-z0-9_./-]*$~D',$path) && RL6_Cache_Storage::path_ok($path);
    }
    private static function connection()
    {
        return hash('sha256',RL6_Settings::did().'|'.RL6_Settings::api_token().'|'.home_url('/'));
    }
    private static function list_ok($a) { return is_array($a) && (!$a || array_keys($a)===range(0,count($a)-1)); }
    private static function discovering($path)
    {
        $paths=class_exists('RL6_Optimization_Delivery')?RL6_Optimization_Delivery::discovery_paths('css'):get_option(self::DISCOVERY,[]);
        return is_array($paths) && in_array($path,array_slice($paths,0,10),true);
    }
    public static function uncached_path($path)
    {
        $r=get_option(self::PLAN,[]);
        return self::discovering($path) || (is_array($r)&&isset($r['manifest']['pages'][$path]));
    }
    public static function protect_cache()
    {
        if (!self::uncached_path(RL6_Frontend::current_path())) return;
        // Only the explicit CSS-only late-cache contract can relax this guard.
        if (RL6_Page_Cache::key(RL6_Status::get()) !== null) return;
        if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE',true);
        if (!headers_sent() && function_exists('nocache_headers')) nocache_headers();
    }
    private static function eligible($html)
    {
        if (RL6_Optimization_Policy::advanced_reason()!==null||!is_string($html)||strlen($html)>self::MAX_HTML||$html===''||headers_sent()||!RL6_Settings::is_connected()||RL6_Status::paused()||!RL6_Frontend::is_page_request()||is_404()||is_user_logged_in() ) return false;
        if (function_exists('is_multisite') && is_multisite()) return false;
        $r=RL6_Cache_Storage::optimization_request($_SERVER,$_COOKIE,$_GET);
        if (!$r||$r['method']!=='GET'||!self::path_ok($r['path'])||$r['path']!==RL6_Frontend::current_path()||RL6_Frontend::page_excluded($r['path'])) return false;
        $home=wp_parse_url(home_url('/'));
        if (!is_array($home)||empty($home['host'])||strtolower($home['host'].(isset($home['port'])?':'.$home['port']:''))!==$r['host']||($home['scheme']??'')!==$r['scheme']) return false;
        foreach(['is_cart','is_checkout','is_account_page','is_wc_endpoint_url','post_password_required'] as $f) if(function_exists($f)&&$f())return false;
        if (is_singular()&&(get_post_status(get_queried_object_id())!=='publish'||(string)get_post_field('post_password',get_queried_object_id())!==''))return false;
        $status=RL6_Status::get();
        if (!is_array($status)||empty($status['delivery_allowed'])||!empty($status['paused'])||($status['account_state']??'')==='suspended'||RL6_Page_Cache::verified_until($status)<=time())return false;
        $code=http_response_code(); if (is_int($code)&&$code!==200)return false;
        // Do not change styles in the presence of any visible CSP or ambiguous base URL.
        if (preg_match('~<\s*(?:base|plaintext)\b|\bcontent-security-policy\b|<(?:script|style|link)\b[^>]*\bnonce\s*=~i',$html))return false;
        foreach(headers_list() as $h) {
            if(preg_match('~^(?:content-security-policy(?:-report-only)?|x-content-security-policy|x-webkit-csp):\s*(.*)$~i',$h,$m)){
                if(!preg_match('~^content-security-policy:~i',$h))return false;
                foreach(explode(';',$m[1]) as $directive)if(!in_array(strtolower(trim($directive)),['','upgrade-insecure-requests','block-all-mixed-content'],true))return false;
            }
            if(preg_match('~^(?:set-cookie|location):~i',$h))return false;
            if(stripos($h,'Content-Type:')===0&&!preg_match('~^Content-Type:\s*text/html(?:\s*;|\s*$)~i',$h))return false;
        }
        return true;
    }

    /** Exact local URL, no external fetches or ambiguous filesystem paths. */
    private static function local_url($url,$extension=null)
    {
        if(!is_string($url)||$url===''||strlen($url)>2048||strpos($url,'//')===0||preg_match('~[\x00-\x20\x7f<>"\x27\\\\]~',$url))return null;
        $p=wp_parse_url($url);$home=wp_parse_url(home_url('/'));
        if(!is_array($p)||!is_array($home)||empty($home['host'])||empty($p['path'])||$p['path'][0]!=='/'||isset($p['fragment'])||isset($p['user'])||isset($p['pass'])||preg_match('~%|//|(?:^|/)\.{1,2}(?:/|$)~',$p['path'])||!preg_match('~^/[A-Za-z0-9_./@+\-]*$~D',$p['path']))return null;
        $scheme=strtolower($home['scheme']??'');if(!in_array($scheme,['http','https'],true))return null;
        if(isset($p['host'])||isset($p['scheme'])||isset($p['port'])) {
            if(strtolower($p['scheme']??'')!==$scheme||strcasecmp($p['host']??'',$home['host'])!==0||($p['port']??($scheme==='https'?443:80))!==($home['port']??($scheme==='https'?443:80)))return null;
        }
        if($extension!==null&&!preg_match('~\.'.preg_quote($extension,'~').'$~iD',$p['path']))return null;
        return $scheme.'://'.strtolower($home['host']).(isset($home['port'])?':'.$home['port']:'').$p['path'].(isset($p['query'])?'?'.$p['query']:'');
    }
    private static function google_font($url)
    {
        return is_string($url)&&strlen($url)<=512&&preg_match('~^https://fonts\.gstatic\.com/s/[A-Za-z0-9_./-]+\.woff2$~D',$url)&&!preg_match('~//|(?:^|/)\.{1,2}(?:/|$)~',substr($url,8));
    }
    private static function local_file($url,$ext)
    {
        $url=self::local_url($url,$ext); if(!$url)return null;
        $path=wp_parse_url($url,PHP_URL_PATH);$prefix=rtrim((string)wp_parse_url(home_url('/'),PHP_URL_PATH),'/').'/';
        if(strpos($path,$prefix)!==0)return null;
        $rel=substr($path,strlen($prefix));
        if(!preg_match('~^(?:wp-content|wp-includes)/~',$rel))return null;
        $root=realpath(ABSPATH);$file=realpath(rtrim(ABSPATH,'/\\').'/'.$rel);
        if(!$root||!$file||strpos($file,$root.DIRECTORY_SEPARATOR)!==0||!is_file($file)||!is_readable($file))return null;
        return $file;
    }
    private static function read_file($file,$limit,&$budget)
    {
        if(!$file||!is_file($file)||!is_readable($file))return null;
        clearstatcache(true,$file);$n=@filesize($file);if(!is_int($n)||$n<1||$n>$limit||$n>$budget)return null;
        $data=@file_get_contents($file,false,null,0,min($limit,$budget)+1);
        if(!is_string($data)||strlen($data)!==$n)return null;
        $budget-=$n;return $data;
    }
    private static function source_ok($s)
    {
        return is_array($s)&&!array_diff(array_keys($s),['href','tag_sha256','source_sha256'])&&self::local_url($s['href']??null,'css')!==null&&self::hex($s['tag_sha256']??null)&&self::hex($s['source_sha256']??null);
    }
    private static function font_ok($f)
    {
        if(!is_array($f)||array_diff(array_keys($f),['url','source_sha256'])||!is_string($f['url']??null))return false;
        if(self::google_font($f['url']))return !array_key_exists('source_sha256',$f); // External bytes are not locally attestable.
        return self::local_url($f['url'],'woff2')!==null&&self::hex($f['source_sha256']??null);
    }
    private static function requires_asset($mode) { return in_array($mode,['critical','critical_async','combine','reduce'],true); }
    private static function critical_mode($mode) { return $mode==='critical'||$mode==='critical_async'; }
    private static function valid_manifest($m)
    {
        if(!is_array($m)||array_diff(array_keys($m),['schema','did','revision','expires_at','pages'])||strlen(json_encode($m)?:str_repeat('x',self::MAX_MANIFEST+1))>self::MAX_MANIFEST||($m['schema']??null)!==1||($m['did']??null)!==RL6_Settings::did()||!is_string($m['revision']??null)||!preg_match('/^[A-Za-z0-9_.-]{1,100}$/D',$m['revision'])||!is_int($m['expires_at']??null)||$m['expires_at']<=time()||$m['expires_at']>time()+self::MAX_LIFETIME||!is_array($m['pages']??null)||!$m['pages']||count($m['pages'])>self::MAX_PAGES)return false;
        foreach($m['pages'] as $path=>$variants) {
            if(!self::path_ok($path)||!self::list_ok($variants)||!$variants||count($variants)>self::MAX_VARIANTS)return false;
            $variant_keys=[];
            foreach($variants as $v) {
                if(!is_array($v)||array_diff(array_keys($v),['html_sha256','joint_html_sha256','effective_csp_verified','groups','fonts','cache_safe'])||!self::hex($v['html_sha256']??null)||isset($variant_keys[$v['html_sha256']])||($v['effective_csp_verified']??null)!==true)return false;
                if (array_key_exists('cache_safe',$v) && !is_bool($v['cache_safe'])) return false;
                $variant_keys[$v['html_sha256']]=true;
                if(array_key_exists('joint_html_sha256',$v)){
                    $joint=$v['joint_html_sha256'];
                    if(!self::hex($joint)||isset($variant_keys[$joint])||!empty($v['cache_safe']))return false;
                    $variant_keys[$joint]=true;
                }
                $groups=$v['groups']??[];$fonts=$v['fonts']??[];
                if(!self::list_ok($groups)||count($groups)>self::MAX_GROUPS||!self::list_ok($fonts)||count($fonts)>2||(!$groups&&!$fonts))return false;
                $seen=[];$total=0;
                foreach($groups as $g) {
                    if(!is_array($g)||array_diff(array_keys($g),['mode','sources','output_sha256'])||!in_array($g['mode']??'', ['critical','critical_async','async','combine','reduce'],true)||!self::list_ok($g['sources']??null)||!$g['sources']||count($g['sources'])>self::MAX_SOURCES)return false;
                    $mode=$g['mode'];$n=count($g['sources']);$total+=$n;
                    if($total>self::MAX_SOURCES||($mode==='combine'&&$n<2)||($mode==='reduce'&&$n!==1))return false;
                    if(self::requires_asset($mode)?!self::hex($g['output_sha256']??null):array_key_exists('output_sha256',$g))return false;
                    foreach($g['sources'] as $s){if(!self::source_ok($s)||isset($seen[$s['tag_sha256']]))return false;$seen[$s['tag_sha256']]=true;}
                }
                $seen=[];foreach($fonts as $f){if(!self::font_ok($f))return false;$url=self::local_url($f['url'],'woff2')??$f['url'];if(isset($seen[$url]))return false;$seen[$url]=true;}
            }
        }
        return true;
    }

    private static function local_resource($url)
    {
        $canonical=self::local_url($url);if(!$canonical)return false;
        $path=wp_parse_url($canonical,PHP_URL_PATH);
        // CSS is a delivery artifact, not a mechanism for arbitrary same-site requests.
        return is_string($path)&&preg_match('~\.(?:jpg|jpeg|png|webp|avif|gif|svg|ico|bmp|apng|cur|woff2?|ttf|otf|eot)$~iD',$path)===1;
    }
    /**
     * The current image cdn_base first (same format as before), then at most two
     * server-sent aliases that must be plain https origins. Only values from the
     * authenticated status response; nothing derived from CSS or page content.
     */
    public static function image_cdn_bases($s)
    {
        if(!is_array($s))return [];
        $current=rtrim((string)($s['cdn_base']??''),'/');
        if(!preg_match('~^https://[A-Za-z0-9.-]+(?::443)?(?:/[A-Za-z0-9_./-]+)?$~D',$current))return [];
        $out=[$current];
        $aliases=isset($s['cdn_base_aliases'])&&is_array($s['cdn_base_aliases'])?array_slice(array_values($s['cdn_base_aliases']),0,2):[];
        foreach($aliases as $alias){
            if(!is_string($alias))continue;$alias=strtolower(rtrim(trim($alias),'/'));
            if(preg_match('~^https://[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$~D',$alias)===1&&!in_array($alias,$out,true))$out[]=$alias;
        }
        return $out;
    }
    private static function cdn_url($url)
    {
        // Only the authenticated site-specific image prefix; never arbitrary external URLs.
        // The bases are the current cdn_base plus the server-configured aliases that
        // serve the same files (image_cdn_bases), so approved CSS naming the other
        // image CDN hostname survives a pilot switch or rollback.
        $did=RL6_Settings::did();
        if(!preg_match('/^[a-f0-9]{24}$/iD',$did)||!is_string($url)||strlen($url)>2048)return false;
        $matched=false;
        foreach(self::image_cdn_bases(RL6_Status::get()) as $base){if(strpos($url,$base.'/'.$did.'/')===0){$matched=true;break;}}
        if(!$matched)return false;
        $p=wp_parse_url($url);$path=$p['path']??'';
        if(!is_array($p)||isset($p['query'])||isset($p['fragment'])||preg_match('~[\x00-\x20\x7f<>"\x27\\\\]|//|(?:^|/)\.{1,2}(?:/|$)|%(?:2e|2f|5c|[01][a-f0-9]|7f|25|3f|23)|%(?![a-f0-9]{2})~i',$path))return false;
        return preg_match('~\.(?:jpg|jpeg|png|webp|avif|gif|svg|ico)$~iD',$path)===1;
    }

    /** Reject moved relative/ambiguous URLs, imports, executable legacy CSS and HTML end tags.
     * Artifacts are trusted-worker CSS bytes, not a general CSS sanitizer for hostile input. */
    public static function safe_css($css)
    {
        if(!is_string($css)||$css===''||strlen($css)>self::MAX_ASSET||preg_match('//u',$css)!==1||preg_match('~[\x00-\x08\x0b\x0e-\x1f\x7f<]|^\xEF\xBB\xBF|\bexpression\s*\(|(?:^|[;{\s])(?:behavior|-moz-binding)\s*:~i',$css)||!RL6_Assets::movable_css($css))return false;
        preg_match_all('~\burl\([ \t\r\n\f]*(?:"([^"\r\n]*)"|\x27([^\x27\r\n]*)\x27|([^\s)"\x27]+))[ \t\r\n\f]*\)~i',$css,$matches,PREG_SET_ORDER|PREG_UNMATCHED_AS_NULL);
        foreach($matches as $m){
            $url=$m[1]??$m[2]??$m[3]??'';
            if(preg_match('~^https?://~i',$url)&&(self::local_resource($url)||self::google_font($url)||self::cdn_url($url)))continue;
            // No arbitrary remote URL, protocol-relative URL, or embedded SVG.
            if(preg_match('~^data:image/(?:png|jpeg|gif|webp|avif);base64,[A-Za-z0-9+/]+={0,2}$~iD',$url))continue;
            return false;
        }
        return true;
    }
    private static function directory($create=false)
    {
        $u=wp_get_upload_dir();if(!empty($u['error'])||empty($u['basedir'])||empty($u['baseurl']))return null;
        $base=rtrim($u['basedir'],'/\\');$root=realpath(ABSPATH);$real=realpath($base);
        if(!$root||!$real||is_link($base)||strpos($real,$root.DIRECTORY_SEPARATOR)!==0)return null;
        $url=rtrim(RL6_Assets::secure_upload_url($u['baseurl']),'/');$url=self::local_url($url);
        if(!$url||wp_parse_url($url,PHP_URL_QUERY)!==null)return null;
        $relative=str_replace(DIRECTORY_SEPARATOR,'/',substr($real,strlen($root)+1));
        $prefix=rtrim((string)wp_parse_url(home_url('/'),PHP_URL_PATH),'/').'/';
        if(strpos($relative,'wp-content/')!==0||wp_parse_url($url,PHP_URL_PATH)!==$prefix.$relative)return null;
        $dir=$real.DIRECTORY_SEPARATOR.RL6_Assets::DIR;
        if(is_link($dir)||(!is_dir($dir)&&(!$create||!wp_mkdir_p($dir)))||is_link($dir)||realpath($dir)!==$dir)return null;
        return [$dir,$url.'/'.RL6_Assets::DIR];
    }
    private static function asset($hash,$limit,&$budget)
    {
        if(!self::hex($hash)||!($d=self::directory()))return null;
        $file=$d[0].'/'.$hash.'.css';if(is_link($file))return null;
        $data=self::read_file($file,$limit,$budget);
        if($data===null||!hash_equals($hash,hash('sha256',$data))||!self::safe_css($data))return null;
        return ['bytes'=>$data,'url'=>$d[1].'/'.$hash.'.css'];
    }
    private static function store_asset($hash,$data)
    {
        if(!self::hex($hash)||!self::safe_css($data)||!hash_equals($hash,hash('sha256',$data))||!($d=self::directory(true)))return false;
        $file=$d[0].'/'.$hash.'.css';$budget=self::MAX_ASSET;
        if(file_exists($file)||is_link($file))return self::asset($hash,self::MAX_ASSET,$budget)!==null;
        if(count(glob($d[0].'/*.css')?:[])+count(glob($d[0].'/*.js')?:[])>=self::MAX_ASSETS)return false;
        $tmp=@tempnam($d[0],'.rl6-css-');if(!$tmp||dirname($tmp)!==$d[0]){if($tmp)@unlink($tmp);return false;}
        $ok=@file_put_contents($tmp,$data,LOCK_EX)===strlen($data)&&@chmod($tmp,0644);
        if($ok)@link($tmp,$file); // Exclusive publication, never overwrite immutable assets.
        @unlink($tmp);return $ok&&self::asset($hash,self::MAX_ASSET,$budget)!==null;
    }
    /** Aggregate retention pressure only. Old immutable URLs may still be referenced. */
    public static function retention_status()
    {
        $out=['policy'=>'retain_immutable','limit'=>self::MAX_ASSETS,'state'=>'directory_unavailable','files'=>null,'bytes'=>null];
        try {
            $d=self::directory();if(!$d)return $out;
            $count=0;$bytes=0;$scanned=0;
            foreach(new DirectoryIterator($d[0]) as $file){
                if(++$scanned>2048){$out['state']='scan_limit';return $out;}
                if($file->isDot()||!preg_match('~\.(?:css|js)$~iD',$file->getFilename()))continue;
                ++$count;if(!$file->isLink()&&$file->isFile())$bytes+=$file->getSize();
            }
            $out['files']=$count;$out['bytes']=$bytes;$out['state']=$count>=self::MAX_ASSETS?'at_capacity':'below_capacity';
        } catch (\Throwable $e) { $out['state']='scan_failed'; }
        return $out;
    }
    /** Trusted local PHP integration point. All artifacts must exist and verify before activation.
     * $artifacts is a hash => exact CSS bytes map, not URLs or executable instructions. */
    public static function install($manifest,$artifacts=[],$remote=null)
    {
        if(!RL6_Settings::is_connected()||!self::valid_manifest($manifest)||!is_array($artifacts))return false;
        $needed=[];foreach($manifest['pages'] as $variants)foreach($variants as $v)foreach($v['groups']??[] as $g)if(self::requires_asset($g['mode'])){
            $h=$g['output_sha256'];$limit=self::critical_mode($g['mode'])?self::MAX_CRITICAL:self::MAX_ASSET;$needed[$h]=min($needed[$h]??$limit,$limit);
        }
        if(count($artifacts)>count($needed)||array_diff(array_keys($artifacts),array_keys($needed)))return false;
        $total=0;foreach($artifacts as $h=>$css){if(!is_string($css)||strlen($css)>$needed[$h]||!self::safe_css($css)||!hash_equals($h,hash('sha256',$css)))return false;$total+=strlen($css);if($total>self::MAX_INSTALL_BYTES)return false;}
        foreach($artifacts as $h=>$css)if(!self::store_asset($h,$css))return false;
        $budget=self::MAX_READ_BYTES;foreach($needed as $h=>$limit)if(self::asset($h,$limit,$budget)===null)return false;
        $record=['connection'=>self::connection(),'manifest'=>$manifest];if($remote!==null)$record['remote_managed']=$remote;
        update_option(self::PLAN,$record,false);
        return get_option(self::PLAN)===$record;
    }
    /** Explicit trusted local clear; a remote revision is not silently reinstalled. */
    public static function clear()
    {
        if (class_exists('RL6_Optimization_Delivery')) RL6_Optimization_Delivery::local_clear('css');
        delete_option(self::PLAN);
    }
    private static function variant($path,$html_hash)
    {
        $r=get_option(self::PLAN,[]);
        if(class_exists('RL6_Optimization_Delivery')&&!RL6_Optimization_Delivery::allows_record('css',$r))return null;
        if(!is_array($r)||!is_string($r['connection']??null)||!hash_equals(self::connection(),$r['connection'])||!self::valid_manifest($r['manifest']??null))return null;
        foreach($r['manifest']['pages'][$path]??[] as $v)if(hash_equals($v['html_sha256'],$html_hash)||(isset($v['joint_html_sha256'])&&hash_equals($v['joint_html_sha256'],$html_hash)))return $v;
        return null;
    }

    /** Explicit trusted approval of anonymous HTML invariance for one CSS representation.
     * Only cache-approved delay-only JS plans may coexist; no font plans or early hits.
     * Approval is not inferred from a matching hash or a successful analysis experiment.
     */
    public static function late_cache_context($path)
    {
        try {
            $request=RL6_Cache_Storage::request($_SERVER,$_COOKIE,$_GET);
            if (!$request || $request['method']!=='GET' || $request['path']!==$path ||
                $path!==RL6_Frontend::current_path() || headers_sent() ||
                (http_response_code() && http_response_code()!==200) || !RL6_Cache_Storage::headers_ok(headers_list())) return null;
            $home=wp_parse_url(home_url('/'));
            if(!is_array($home)||empty($home['host'])||strtolower($home['host'].(isset($home['port'])?':'.$home['port']:''))!==$request['host']||($home['scheme']??'')!==$request['scheme'])return null;
            // Custom veto callbacks may depend on template-time state; keep those pages fresh.
            if(function_exists('has_filter')&&has_filter('rl6_css_delivery_url'))return null;
            $status=RL6_Status::get();
            if (!is_array($status)||empty($status['delivery_allowed'])||!empty($status['paused'])||
                ($status['account_state']??'')==='suspended'||RL6_Page_Cache::verified_until($status)<=time()) return null;
            if (self::discovering($path) || !self::uncached_path($path) ||
                !class_exists('RL6_JS_Delivery') || (RL6_JS_Delivery::uncached_path($path)&&RL6_JS_Delivery::late_cache_context($path)===null) ||
                RL6_Optimization_Policy::advanced_reason()!==null ||
                !RL6_Optimization_Policy::permits('page_cache',$path)) return null;
            $record=get_option(self::PLAN,[]);
            if(class_exists('RL6_Optimization_Delivery')&&!RL6_Optimization_Delivery::allows_record('css',$record))return null;
            if (!is_array($record)||!is_string($record['connection']??null)||!hash_equals(self::connection(),$record['connection'])||!self::valid_manifest($record['manifest']??null)) return null;
            $manifest=$record['manifest']; $variants=$manifest['pages'][$path]??[];
            if(count($variants)!==1) return null;
            $v=$variants[0];
            if(($v['cache_safe']??false)!==true || empty($v['groups']) || !empty($v['fonts'])) return null;
            $budget=self::MAX_READ_BYTES;$features=[];
            foreach($v['groups'] as $g){
                $mode=$g['mode'];if(!self::controls($mode))return null;
                foreach(['critical'=>['critical_css'],'critical_async'=>['critical_css','async_css'],'async'=>['async_css'],'combine'=>['css_combine'],'reduce'=>['remove_unused_css']][$mode] as $feature)$features[$feature]=true;
                foreach($g['sources'] as $source){
                    if(self::excluded($source['href'],$mode))return null;
                    $data=self::read_file(self::local_file($source['href'],'css'),self::MAX_ASSET,$budget);
                    if($data===null||!hash_equals($source['source_sha256'],hash('sha256',$data)))return null;
                }
                if(self::requires_asset($mode)&&self::asset($g['output_sha256'],self::critical_mode($mode)?self::MAX_CRITICAL:self::MAX_ASSET,$budget)===null)return null;
            }
            $loaders=[];
            foreach(['css-delivery-loader.js','css-delivery-observer.js'] as $file){
                $data=self::read_file(__DIR__.'/'.$file,8192,$budget);
                if($data===null)return null;$loaders[]=hash('sha256',$data);
            }
            return ['revision'=>hash('sha256',serialize([$record,$path,$loaders])),'expires'=>$manifest['expires_at'],'features'=>array_keys($features)];
        } catch (\Throwable $e) { return null; }
    }
    public static function cache_output_verified($context,$html)
    {
        return is_array($context)&&self::$cache_evidence!==null&&self::$cache_evidence['context']===$context&&
            is_string($html)&&hash_equals(self::$cache_evidence['output'],hash('sha256',$html));
    }

    public static function cache_input_hash($context)
    {
        return is_array($context)&&self::$cache_evidence!==null&&self::$cache_evidence['context']===$context?self::$cache_evidence['input']:null;
    }

    /** Strict attribute tokenizer. Unusual or duplicate attributes are never guessed. */
    private static function attrs($tag,$name)
    {
        $pos=1+strlen($name);$out=[];$n=strlen($tag);
        while($pos<$n){
            if(preg_match('~\G[\t\r\n\f ]*/?>$~D',$tag,$m,0,$pos))return $out;
            if(!preg_match('~\G[\t\r\n\f ]+([a-z_:][a-z0-9_:.-]*)(?:[\t\r\n\f ]*=[\t\r\n\f ]*(?:"([^"\x00]*)"|\x27([^\x27\x00]*)\x27|([^\x00-\x20"\x27`=<>]+)))?~i',$tag,$m,PREG_UNMATCHED_AS_NULL,$pos))return null;
            $k=strtolower($m[1]);if(array_key_exists($k,$out))return null;
            $value=$m[2]??$m[3]??$m[4]??null;
            $out[$k]=$value===null?null:html_entity_decode($value,ENT_QUOTES|ENT_HTML5,'UTF-8');
            $pos+=strlen($m[0]);
        }
        return null;
    }
    /** Parse only the explicit document head. No replacement in raw text, comments or templates. */
    private static function head($html)
    {
        $pos=0;$phase=0;$links=[];$raw=['title','style','script','noscript'];$allowed=['meta','link','title','style','script','noscript'];
        while(($start=strpos($html,'<',$pos))!==false){
            if(trim(substr($html,$pos,$start-$pos)," \t\r\n\f")!=='')return null;
            if(substr($html,$start,4)==='<!--'){
                $end=strpos($html,'-->',$start+4);$alt=strpos($html,'--!>',$start+4);
                if($end===false||($alt!==false&&$alt<$end)||substr($html,$start,5)==='<!-->'||substr($html,$start,6)==='<!--->')return null;
                $pos=$end+3;continue;
            }
            if($phase===0&&preg_match('~\G<!DOCTYPE[ \t\r\n\f]+html[ \t\r\n\f]*>~i',$html,$m,0,$start)){$pos=$start+strlen($m[0]);continue;}
            if(!preg_match('~\G<(/?)([a-z][a-z0-9:_-]*)(?=[\t\n\f\r />])(?:"[^"]*"|\x27[^\x27]*\x27|[^<>"\x27])*+>~i',$html,$m,0,$start))return null;
            $tag=$m[0];$name=strtolower($m[2]);$closing=$m[1]==='/';$end=$start+strlen($tag);
            if($phase===0){if($closing||$name!=='html'||substr($tag,-2)==='/>'||self::attrs($tag,$name)===null)return null;$phase=1;}
            elseif($phase===1){if($closing||$name!=='head'||substr($tag,-2)==='/>'||self::attrs($tag,$name)===null)return null;$phase=2;}
            elseif($phase===2){
                if($closing&&$name==='head'){
                    // Require explicit body start after the head; reject duplicate/implicit heads.
                    if(!preg_match('~\G[ \t\r\n\f]*(?:<!--[\s\S]*?-->[ \t\r\n\f]*)*<body(?=[ \t\r\n\f>])~i',$html,$body,0,$end))return null;
                    return ['links'=>$links,'end'=>$start];
                }
                if($closing||!in_array($name,$allowed,true))return null;
                if(in_array($name,$raw,true)){
                    $a=self::attrs($tag,$name);if($a===null||array_key_exists('nonce',$a))return null;
                    if(!preg_match('~</'.preg_quote($name,'~').'[\t\n\f\r ]*>~i',$html,$c,PREG_OFFSET_CAPTURE,$end))return null;
                    $inside=substr($html,$end,$c[0][1]-$end);
                    if(($name==='script'&&strpos($inside,'<!--')!==false)||($name==='noscript'&&stripos($inside,'<noscript')!==false))return null;
                    $end=$c[0][1]+strlen($c[0][0]);
                }elseif($name==='meta'){
                    $a=self::attrs($tag,'meta');if($a===null)return null;
                    $equiv=strtolower(trim((string)($a['http-equiv']??'')));
                    if(in_array($equiv,['content-security-policy','content-security-policy-report-only','refresh'],true))return null;
                }elseif($name==='link'){
                    $a=self::attrs($tag,'link');if($a===null)return null;
                    $links[]=['offset'=>$start,'tag'=>$tag,'attrs'=>$a,'tag_sha256'=>hash('sha256',$tag)];
                    if(count($links)>256)return null;
                }
            }
            $pos=$end;
        }
        return null;
    }
    private static function plain_sheet($t)
    {
        $a=$t['attrs'];
        if(array_diff(array_keys($a),['rel','href','id','type','media'])||strtolower((string)($a['rel']??''))!=='stylesheet'||!is_string($a['href']??null)||!self::local_url($a['href'],'css'))return false;
        if(array_key_exists('type',$a)&&strtolower((string)$a['type'])!=='text/css')return false;
        if(array_key_exists('media',$a)&&strtolower(trim((string)$a['media']))!=='all')return false;
        if(array_key_exists('id',$a)&&(!is_string($a['id'])||!preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D',$a['id'])))return false;
        return true;
    }
    private static function excluded($href,$mode)
    {
        if(RL6_Optimization_Policy::exact_excluded(self::EXCLUSIONS,$href,self::local_url($href)))return true;
        return apply_filters('rl6_css_delivery_url',true,$href,$mode)!==true;
    }
    private static function source_bytes($t,&$budget)
    {
        return self::read_file(self::local_file($t['attrs']['href'],'css'),self::MAX_ASSET,$budget);
    }
    private static function inventory($path,$hash,$head)
    {
        $budget=self::MAX_READ_BYTES;$sources=[];$seen=[];
        foreach($head['links'] as $t){
            if(count($sources)>=24)break;
            if(!self::plain_sheet($t)||isset($seen[$t['tag_sha256']]))continue;
            $seen[$t['tag_sha256']]=true;$data=self::source_bytes($t,$budget);if($data===null)continue;
            $sources[]=['href'=>$t['attrs']['href'],'tag_sha256'=>$t['tag_sha256'],'source_sha256'=>hash('sha256',$data)];
        }
        $old=get_option(self::INVENTORY,[]);
        if(!is_array($old)||($old['connection']??'')!==self::connection())$old=['connection'=>self::connection(),'pages'=>[]];
        $rows=$old['pages']??[];if(!is_array($rows))$rows=[];
        $variants=$rows[$path]??[];if(!is_array($variants))$variants=[];
        $entry=['html_sha256'=>$hash,'sources'=>$sources];
        $oldEntry=$variants[$hash]??[];$captured=$oldEntry['captured_at']??0;unset($oldEntry['captured_at']);
        if($oldEntry===$entry&&is_int($captured)&&time()-$captured<300)return;
        $entry['captured_at']=time();
        $variants[$hash]=$entry;$rows[$path]=array_slice($variants,-self::MAX_VARIANTS,null,true);$rows=array_slice($rows,-10,null,true);
        $record=['connection'=>self::connection(),'pages'=>$rows];
        if(strlen(json_encode($record)?:str_repeat('x',self::MAX_MANIFEST+1))<=self::MAX_MANIFEST)update_option(self::INVENTORY,$record,false);
    }
    private static function wanted($key,$c){$local=($c[$key]??false)===true;return class_exists('RL6_Optimization_Delivery')?RL6_Optimization_Delivery::remote_preference('css',$key,$local):$local;}
    private static function controls($mode)
    {
        $c=get_option(self::CONTROLS,[]);if(!is_array($c))return false;
        $key=['critical'=>'critical_css','async'=>'async_css','combine'=>'css_combine','reduce'=>'remove_unused_css'];
        if($mode==='critical_async')return RL6_Optimization_Policy::permits('critical_css')&&RL6_Optimization_Policy::permits('async_css')&&self::wanted('critical_css',$c)&&self::wanted('async_css',$c);
        return isset($key[$mode])&&RL6_Optimization_Policy::permits($key[$mode])&&self::wanted($key[$mode],$c);
    }
    private static function markup($t,$marker,$mode,$asset,$originals,$loader)
    {
        $a=$t['attrs'];$esc=static function($s){return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');};
        $href=$mode==='async'?$a['href']:$asset['url'];
        $tag='<link rel="stylesheet" href="'.$esc($href).'"';
        if(!empty($a['id']))$tag.=' id="'.$esc($a['id']).'"';
        if(isset($a['type']))$tag.=' type="'.$esc($a['type']).'"';
        if($mode==='async')$tag.=' media="not all"';
        else $tag.=' media="all" integrity="sha256-'.base64_encode(hash('sha256',$asset['bytes'],true)).'" crossorigin="anonymous"';
        $tag.=' data-rl6-css="'.$marker.'">';
        $args=json_encode([$marker,$mode,array_map(static function($r){return $r['attrs'];},$originals)],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES);
        if(!is_string($args))return null;
        $fallback=implode('',array_column($originals,'tag'));
        // The noscript copies are only parsed when JS is disabled. Keep their exact ordering.
        $prefix='';
        if($mode!=='async'){
            $observer=@file_get_contents(__DIR__.'/css-delivery-observer.js');
            if(!is_string($observer)||$observer===''||strlen($observer)>8192||stripos($observer,'</script')!==false)return null;
            $prefix='<script>('.$observer.')('.json_encode($marker).');</script>';
        }
        return $prefix.$tag.'<script>('.$loader.').apply(null,'.$args.');</script><noscript>'.$fallback.'</noscript>';
    }
    private static function font_markup($fonts,$head,&$budget)
    {
        if(!RL6_Optimization_Policy::pref('font_preload','font_preload'))return '';
        $existing=[];$google=false;$preloads=0;
        foreach($head['links'] as $t){
            $a=$t['attrs'];$href=$a['href']??'';if(!is_string($href))continue;
            $rel=preg_split('/\s+/',strtolower(trim((string)($a['rel']??''))));
            if(strpos($href,'//')===0)$href=(string)wp_parse_url(home_url('/'),PHP_URL_SCHEME).':'.$href;
            if(in_array('stylesheet',$rel,true)&&preg_match('~^https://fonts\.googleapis\.com/css2?\?~D',$href))$google=true;
            if(in_array('preload',$rel,true)&&strtolower((string)($a['as']??''))==='font'){$existing[self::local_url($href,'woff2')??$href]=true;++$preloads;}
        }
        $out='';foreach($fonts as $f){
            if($preloads>=2)break;
            $url=self::local_url($f['url'],'woff2')??$f['url'];
            if(isset($existing[$url])||self::excluded($url,'font_preload'))continue;
            if(self::google_font($url)){if(!$google)continue;}
            else{$data=self::read_file(self::local_file($url,'woff2'),self::MAX_ASSET,$budget);if($data===null||substr($data,0,4)!=='wOF2'||!hash_equals($f['source_sha256'],hash('sha256',$data)))continue;}
            $out.='<link rel="preload" as="font" type="font/woff2" href="'.htmlspecialchars($url,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'" crossorigin="anonymous">';$existing[$url]=true;++$preloads;
        }
        return $out;
    }
    public static function apply($html,$inventory_html=null)
    {
        self::$cache_evidence=null;
        $path=RL6_Frontend::current_path();if(!self::uncached_path($path)||!self::eligible($html))return $html;
        $hash=hash('sha256',$html);$head=self::head($html);if(!$head)return $html;
        $discover=self::discovering($path);
        if($discover||(class_exists('RL6_Optimization_Delivery')&&in_array($path,RL6_Optimization_Delivery::inventory_paths('css'),true))){
            $base=is_string($inventory_html)?$inventory_html:$html;
            $baseHead=$base===$html?$head:(self::eligible($base)?self::head($base):null);
            if($baseHead)self::inventory($path,hash('sha256',$base),$baseHead);
        }
        if($discover)return $html;
        $v=self::variant($path,$hash);if(!$v)return $html;
        $budget=self::MAX_READ_BYTES;$replacements=[];$emitted=[];
        $loader=@file_get_contents(__DIR__.'/css-delivery-loader.js');if(!is_string($loader)||strlen($loader)>8192||stripos($loader,'</script')!==false)return $html;
        $by_hash=[];foreach($head['links'] as $t)$by_hash[$t['tag_sha256']][]=$t;
        foreach($v['groups']??[] as $g){
            $mode=$g['mode'];if(!self::controls($mode))continue;
            $originals=[];$last=null;
            foreach($g['sources'] as $s){
                $matches=$by_hash[$s['tag_sha256']]??[];
                if(count($matches)!==1)return $html;
                $t=$matches[0];
                if(!self::plain_sheet($t)||$t['attrs']['href']!==$s['href']||self::excluded($s['href'],$mode)||substr_count($html,$t['tag'])!==1)return $html;
                // Strict contiguous run: no inline styles, other links, scripts or comments in between.
                if($last!==null&&($t['offset']<$last||trim(substr($html,$last,$t['offset']-$last)," \t\r\n\f")!==''))return $html;
                $last=$t['offset']+strlen($t['tag']);
                $data=self::source_bytes($t,$budget);if($data===null||!hash_equals($s['source_sha256'],hash('sha256',$data)))return $html;
                $originals[]=$t;
            }
            $first=$originals[0];$start=$first['offset'];$length=$last-$start;$replacement='';$asset=null;
            if(self::requires_asset($mode)){
                $asset=self::asset($g['output_sha256'],self::critical_mode($mode)?self::MAX_CRITICAL:self::MAX_ASSET,$budget);if(!$asset)return $html;
            }
            if(self::critical_mode($mode))$replacement='<style data-rl6-critical="'.$g['output_sha256'].'">'.$asset['bytes'].'</style>';
            if($mode==='critical')$replacement.=substr($html,$start,$length);
            elseif($mode==='critical_async'||$mode==='async'){
                foreach($originals as $t){
                    $marker=hash('sha256',$hash.'|'.$t['offset'].'|async');if(strpos($html,$marker)!==false)return $html;
                    $m=self::markup($t,$marker,'async',null,[$t],$loader);if($m===null)return $html;$replacement.=$m;
                }
            }else{
                $marker=hash('sha256',$hash.'|'.$start.'|'.$mode);if(strpos($html,$marker)!==false)return $html;
                $m=self::markup($first,$marker,$mode,$asset,$originals,$loader);if($m===null)return $html;$replacement.=$m;
            }
            $replacements[]=[$start,$length,$replacement];
            foreach(['critical'=>['critical_css'],'critical_async'=>['critical_css','async_css'],'async'=>['async_css'],'combine'=>['css_combine'],'reduce'=>['remove_unused_css']][$mode] as $feature)$emitted[$feature]=($emitted[$feature]??0)+1;
        }
        $fonts=self::font_markup($v['fonts']??[],$head,$budget);
        if($fonts!==''){$replacements[]=[$head['end'],0,$fonts];$emitted['font_preload']=substr_count($fonts,'<link ');}
        usort($replacements,static function($a,$b){return $b[0]<=>$a[0];});
        $limit=strlen($html);$new_length=$limit;
        foreach($replacements as $r){if($r[0]+$r[1]>$limit)return $html;$limit=$r[0];$new_length+=strlen($r[2])-$r[1];if($new_length>self::MAX_HTML)return $html;}
        foreach($replacements as $r)$html=substr_replace($html,$r[2],$r[0],$r[1]);
        foreach($emitted as $feature=>$count)RL6_Optimization_Policy::observe($feature,'markup_emitted',$count);
        if ($emitted && ($v['cache_safe']??false)===true) {
            $context=self::late_cache_context($path);
            if($context!==null)self::$cache_evidence=['context'=>$context,'input'=>$hash,'output'=>hash('sha256',$html)];
        }
        return $html;
    }
}
