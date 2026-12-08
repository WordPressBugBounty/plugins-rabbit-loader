<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__.'/class-optimization-policy.php';

/** Browser cache is limited to immutable RabbitLoader-generated CSS/JS.
 * No root htaccess, wp-config, Nginx, or Bunny configuration edits.
 * The existing browser_cache switch permits a scoped, verified Apache probe. */
final class RL6_Browser_Cache
{
    const CRON = 'rl6_browser_cache_probe';
    const STATE = 'rl6_browser_cache_state';
    private static $running = false;

    public static function init() { add_action(self::CRON,[__CLASS__,'probe']); }
    public static function rules()
    {
        // Keep the exact existing managed format for safe ownership detection.
        return "# RabbitLoader generated asset caching v1\n<IfModule mod_headers.c>\n<FilesMatch \"^[a-f0-9]{64}\\.(css|js)$\">\nHeader set Cache-Control \"public, max-age=31536000, immutable\"\n</FilesMatch>\n</IfModule>\n";
    }
    private static function directory()
    {
        $u=wp_get_upload_dir();
        if (!empty($u['error']) || empty($u['basedir']) || empty($u['baseurl'])) return null;
        $dir=rtrim($u['basedir'],'/\\').'/rl6-assets';
        if (is_link($dir)) return null;
        $url=class_exists('RL6_Assets')?RL6_Assets::secure_upload_url($u['baseurl']):$u['baseurl'];
        return [$dir,rtrim($url,'/').'/rl6-assets'];
    }
    private static function managed($file)
    {
        return !is_link($file) && is_file($file) && @file_get_contents($file,false,null,0,4096)===self::rules();
    }
    private static function state($code,$effective=null,$reason=null)
    {
        $old=get_option(self::STATE,[]);
        $next=['status'=>$code,'checked_at'=>time()];
        if(is_array($effective))$next['effective']=$effective;
        if(is_string($reason))$next['reason']=$reason;
        if(is_array($old)){$before=$old;unset($before['checked_at']);$after=$next;unset($after['checked_at']);if($before===$after&&time()-(int)($old['checked_at']??0)<60)return;}
        update_option(self::STATE,$next,false);
    }
    /** Report only bounded observations, never raw headers, URLs or credentials. */
    public static function diagnostics()
    {
        $s=get_option(self::STATE,[]);if(!is_array($s))return null;
        $codes=['disabled','excluded_or_unsupported','uploads_unavailable','foreign_rules','pending_probe','verified','unsupported_server','probe_failed','status_unverified','host_managed'];
        $reasons=['existing_policy','server_not_supported','foreign_rules','child_probe_failed','rule_install_failed','root_probe_failed','probe_exception','invalid_origin'];
        if(!in_array($s['status']??null,$codes,true)||!is_int($s['checked_at']??null)||$s['checked_at']<=0)return null;
        $out=['status'=>$s['status'],'checked_at'=>$s['checked_at']];
        $e=$s['effective']??null;
        if(is_array($e)&&is_int($e['max_age']??null)&&$e['max_age']>=0&&$e['max_age']<=2147483647&&is_bool($e['immutable']??null))$out['effective']=['max_age'=>$e['max_age'],'immutable'=>$e['immutable']];
        if(in_array($s['reason']??null,$reasons,true))$out['reason']=$s['reason'];
        return $out;
    }
    private static function remove($dir)
    {
        $file=$dir.'/.htaccess'; if(self::managed($file))@unlink($file);
    }
    public static function cleanup()
    {
        $d=self::directory(); if($d)self::remove($d[0]);
        wp_clear_scheduled_hook(self::CRON); delete_option(self::STATE);
    }
    private static function allowed()
    {
        return RL6_Optimization_Policy::permits('browser_cache') && !is_multisite() && apply_filters('rl6_allow_asset_htaccess',true)===true;
    }
    public static function configure($enabled)
    {
        if (!$enabled || !self::allowed()) { self::cleanup(); self::state($enabled?'excluded_or_unsupported':'disabled'); return; }
        $d=self::directory(); if(!$d){self::state('uploads_unavailable');return;}
        $file=$d[0].'/.htaccess';
        $old=get_option(self::STATE,[]); $code=$old['status']??''; $age=time()-(int)($old['checked_at']??0);
        if ($code==='verified' && $age<86400 && self::managed($file) && isset($old['effective'])) return;
        if (in_array($code,['unsupported_server','probe_failed','foreign_rules','host_managed'],true)&&$age<21600&&isset($old['reason'])) return;
        if (!self::$running && !wp_next_scheduled(self::CRON)) wp_schedule_single_event(time()+5,self::CRON);
        if ($code!=='verified' && $code!=='pending_probe') self::state('pending_probe');
    }

    /** Only accept a single, unambiguous public max-age. No private or revalidation policy. */
    public static function effective_policy($value)
    {
        if(!is_string($value)||strlen($value)>2048)return null;
        $tokens=array_map('trim',explode(',',strtolower($value)));
        if(!in_array('public',$tokens,true))return null;
        $age=null;
        foreach($tokens as $token){
            if(preg_match('~^(?:private|no-store|no-cache|must-revalidate|proxy-revalidate)(?:\s*=|$)~',$token))return null;
            if(preg_match('~^max-age(?:\s*=|$)~',$token)){
                if($age!==null||!preg_match('~^max-age\s*=\s*([0-9]{1,10})$~',$token,$m)||(float)$m[1]>2147483647)return null;
                $age=(int)$m[1];
            }
        }
        return $age===null?null:['max_age'=>$age,'immutable'=>in_array('immutable',$tokens,true)];
    }
    public static function header_ok($value)
    {
        $p=self::effective_policy($value);return $p!==null&&$p['max_age']===31536000&&$p['immutable'];
    }
    private static function same_origin($url)
    {
        $a=wp_parse_url(home_url('/'));$b=wp_parse_url($url);
        return is_array($a)&&is_array($b)&&!empty($a['host'])&&!empty($b['host'])&&in_array($b['scheme']??'',['http','https'],true)&&($a['scheme']??'')===($b['scheme']??'')&&strcasecmp($a['host'],$b['host'])===0&&($a['port']??null)===($b['port']??null)&&!isset($b['user'])&&!isset($b['pass'])&&!isset($b['query'])&&!isset($b['fragment']);
    }
    private static function install($dir)
    {
        $file=$dir.'/.htaccess'; if(self::managed($file))return true;
        if(file_exists($file)||is_link($file))return false;
        $tmp=@tempnam($dir,'.rl6-rules-');if(!$tmp)return false;
        $bytes=self::rules();$ok=@file_put_contents($tmp,$bytes)===strlen($bytes);
        if($ok){@chmod($tmp,0644);$ok=@link($tmp,$file);}
        @unlink($tmp);return $ok&&self::managed($file);
    }
    private static function fetch_probe($dir,$url,$measure=false)
    {
        $body='/* RabbitLoader immutable probe '.bin2hex(random_bytes(16)).' */';
        $name=hash('sha256',$body).'.css';$file=$dir.'/'.$name;
        $fp=@fopen($file,'x');if(!$fp)return $measure?null:false;
        $written=@fwrite($fp,$body);@fclose($fp);@chmod($file,0644);
        try {
            if($written!==strlen($body))return $measure?null:false;
            $r=wp_safe_remote_get($url.'/'.$name,['timeout'=>5,'redirection'=>0,'limit_response_size'=>2048,'headers'=>['Cache-Control'=>'no-cache']]);
            $ok=!is_wp_error($r)&&wp_remote_retrieve_response_code($r)===200&&wp_remote_retrieve_body($r)===$body&&stripos((string)wp_remote_retrieve_header($r,'content-type'),'text/css')===0&&!wp_remote_retrieve_header($r,'set-cookie');
            $p=$ok?self::effective_policy(wp_remote_retrieve_header($r,'cache-control')):null;
            return $measure?$p:($p!==null&&$p['max_age']===31536000&&$p['immutable']);
        } finally { @unlink($file); }
    }

    /** First probe in a child directory so invalid AllowOverride cannot break existing assets. */
    public static function probe()
    {
        if(self::$running)return;self::$running=true;
        $installed_here=false;$verified=false;$dir=null;
        register_shutdown_function(function()use(&$installed_here,&$verified,&$dir){if($installed_here&&!$verified&&is_string($dir))self::remove($dir);});
        try {
            if (!RL6_Settings::is_connected() || !self::allowed()) { self::configure(false); return; }
            $s=RL6_Status::get();
            if(empty($s['browser_cache'])||!empty($s['paused'])){self::configure(false);return;}
            if(!RL6_Page_Cache::verified_until($s)){self::state('status_unverified');return;}
            $d=self::directory();if(!$d){self::state('uploads_unavailable');return;}
            [$dir,$url]=$d;
            if(!self::same_origin($url)){self::remove($dir);self::state('unsupported_server',null,'invalid_origin');return;}
            if(!is_dir($dir)&&!wp_mkdir_p($dir)){self::state('uploads_unavailable');return;}
            if((file_exists($dir.'/.htaccess')||is_link($dir.'/.htaccess'))&&!self::managed($dir.'/.htaccess')){
                self::state('foreign_rules',self::fetch_probe($dir,$url,true),'foreign_rules');return;
            }
            if(!preg_match('~apache|litespeed~i',(string)($_SERVER['SERVER_SOFTWARE']??''))){
                self::remove($dir);self::state('unsupported_server',self::fetch_probe($dir,$url,true),'server_not_supported');return;
            }
            if(!self::managed($dir.'/.htaccess')){
                // Measure the real public response before modifying any rule. Do not downgrade a stronger host policy.
                $baseline=self::fetch_probe($dir,$url,true);
                if($baseline!==null&&$baseline['max_age']>=31536000){self::state('host_managed',$baseline,'existing_policy');return;}
                $name='rl6-probe-'.bin2hex(random_bytes(12));$child=$dir.'/'.$name;
                if(!@mkdir($child,0755)){self::state('probe_failed',$baseline,'child_probe_failed');return;}
                try { $ok=self::install($child)&&self::fetch_probe($child,$url.'/'.$name); }
                finally { self::remove($child);@rmdir($child); }
                if(!$ok){self::state('probe_failed',$baseline,'child_probe_failed');return;}
                $installed_here=self::install($dir);
                if(!$installed_here){self::state('probe_failed',$baseline,'rule_install_failed');return;}
            }
            // Verify the actual public asset directory. If the CDN overrides the rule, restore and measure fallback.
            if(!self::fetch_probe($dir,$url)){
                self::remove($dir);self::state('probe_failed',self::fetch_probe($dir,$url,true),'root_probe_failed');return;
            }
            $verified=true;self::state('verified',['max_age'=>31536000,'immutable'=>true]);
        } catch(\Throwable $e) {
            $d=self::directory();if($d)self::remove($d[0]);self::state('probe_failed',null,'probe_exception');
        } finally { self::$running=false; }
    }
}
