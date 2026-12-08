<?php
if (!defined('ABSPATH')) exit;
final class RL6_Remote_Sync {
    public static function init() { add_action('rest_api_init', [__CLASS__, 'routes']); }
    public static function routes() {
        register_rest_route('rabbitloader/v1', '/remote-sync', [
            'methods'=>'POST', 'permission_callback'=>[__CLASS__,'authorize'], 'callback'=>[__CLASS__,'run'],
        ]);
    }
    public static function authorize($request) {
        $ts=(string)$request->get_header('x-rl-sync-time'); $sig=(string)$request->get_header('x-rl-sync-signature');
        if (!RL6_Settings::is_connected() || !preg_match('/^[0-9]{10}$/D',$ts) || abs(time()-(int)$ts)>120 || !preg_match('/^[a-f0-9]{64}$/D',$sig)) return false;
        $expected=hash_hmac('sha256','rabbitloader-remote-sync-v1:'.RL6_Settings::did().':'.$ts,hash('sha256',RL6_Settings::api_token()));
        return hash_equals($expected,$sig);
    }
    public static function run($request) {
        global $wpdb;
        $ts=(int)$request->get_header('x-rl-sync-time');
        // Serialize replay checks across PHP workers, independently of object caching.
        $lock='rl6_remote_'.md5(DB_NAME . ':' . $wpdb->options);
        if ((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)',$lock))!=='1') return new WP_Error('busy','Sync busy.',['status'=>409]);
        try {
            $last=(int)$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",'rl6_remote_sync_last'));
            if ($ts <= $last || time()-$last < 60) return new WP_Error('replayed','Sync already requested.',['status'=>409]);
            if (!update_option('rl6_remote_sync_last',$ts,false)) return new WP_Error('sync_state_failed','Could not record sync request.',['status'=>503]);
            // Fetch current controls before any upload; do not execute on a revoked credential.
            $status=RL6_Status::get(true, true);
            if (!RL6_Settings::is_connected() || !array_key_exists('html_minify',$status) || in_array('token_invalid',$status['reasons']??[],true)) return new WP_Error('not_connected','Sync unavailable.',['status'=>403]);
            $lastRun=get_option(RL6_Sync::LAST_RUN,[]);
            if (!RL6_Status::paused() && time()-(int)($lastRun['ts']??0)>=120) RL6_Sync::run();
            // Reuse existing page reporting, without running customer PageSpeed tests.
            RL6_Performance::run(false);
            // Best-effort, bounded control-plane report; no visitor telemetry.
            try { RL6_Optimization_Delivery::sync($status); } catch (\Throwable $e) { /* Existing sync remains independent. */ }
            try { RL6_Optimization_Policy::send_snapshot(); } catch (\Throwable $e) { /* Leave prior report unchanged. */ }
            $response=new WP_REST_Response(['ok'=>true],200);$response->header('Cache-Control','no-store, private');return $response;
        } finally { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock)); }
    }
}
