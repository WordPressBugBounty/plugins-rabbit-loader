<?php
if (!defined('ABSPATH')) exit;

/** Conservative HTML markup minification. Preserve body text, comments, quoted
 * attributes and raw/foreign/template content; only exact cached inline CSS may
 * be replaced when separately enabled. Fail open. */
final class RL6_HTML
{
    public static function minify($html, $markup = true, $inline_css = false)
    {
        if (!is_string($html) || strlen($html) > 4 * 1024 * 1024 || stripos($html, '<html') === false) return $html;
        $out = ''; $pos = 0; $length = strlen($html); $protected = []; $in_head=false; $previous_meta=false; $body_seen=false;
        $raw = ['script','style','textarea','title','noscript','xmp','iframe','noembed','noframes'];
        $containers = ['pre','listing','svg','math','template'];
        while (($start = strpos($html, '<', $pos)) !== false) {
            $gap=substr($html,$pos,$start-$pos);
            // Only remove whitespace between standard metadata tags in the head;
            // body whitespace can affect layout, inline text and hydration.
            if (!($markup && $in_head && !$protected && $previous_meta && trim($gap," \t\r\n\f")==='' && preg_match('~\G<(?:meta|link|title|style|script|base|/head)\b~i',$html,$next,0,$start))) $out.=$gap;
            $previous_meta=false;
            if (substr($html, $start, 4) === '<!--') {
                // Keep all comments: hydration markers and conditional comments can be functional.
                $end = strpos($html, '-->', $start + 4);
                $alternate = strpos($html, '--!>', $start + 4);
                if ($end === false || ($alternate !== false && $alternate < $end) || substr($html,$start,5)==='<!-->' || substr($html,$start,6)==='<!--->') return $html;
                $end += 3;
            } elseif (preg_match('~\G<!DOCTYPE[ \t\r\n\f]+html[ \t\r\n\f]*>~i', $html, $m, 0, $start)) {
                $end = $start + strlen($m[0]);
            } elseif (preg_match('~\G<(/?)([a-z][a-z0-9:_-]*)(?=[\t\n\f\r />])(?:"[^"]*"|\x27[^\x27]*\x27|[^<>"\x27])*+>~i', $html, $m, 0, $start)) {
                $end = $start + strlen($m[0]);
                $name = strtolower($m[2]);
                if ($name==='head' && !$body_seen) $in_head=$m[1]==='';
                if ($name==='body') { $in_head=false; $body_seen=true; }
                $previous_meta=$in_head && !$protected && in_array($name,['meta','link','title','style','script','base'],true);
                if ($m[1] === '' && $name === 'plaintext') return $html;
                if ($m[1] === '' && in_array($name, $raw, true)) {
                    // Raw text terminates at its own closing tag, not tags inside strings.
                    // Script escaped/double-escaped HTML requires a full parser: leave it alone.
                    if (!preg_match('~</'.preg_quote($name,'~').'[\t\n\f\r ]*>~i', $html, $close, PREG_OFFSET_CAPTURE, $end)) return $html;
                    $inside = substr($html,$end,$close[0][1]-$end);
                    if (($name==='script' && strpos($inside,'<!--')!==false) || (strpos($inside,'</'.$name)!==false && $name==='noscript')) return $html;
                    $end = $close[0][1] + strlen($close[0][0]);
                    if ($inline_css && !$protected && $name==='style' && class_exists('RL6_Analysis') && !preg_match('~\b(?:nonce|data-no-optimize|rl-skip)\b|\btype\s*=\s*(?!["\x27]?text/css(?:["\x27\s>]))~i',$m[0])) {
                        $out.=$m[0].RL6_Analysis::inline_css($inside).$close[0][0]; $pos=$end; continue;
                    }
                } elseif (in_array($name,$containers,true)) {
                    // Track protected containers through actual tokens, not a closing-tag substring
                    // that might appear inside an attribute, script, or nested template.
                    if ($m[1] === '') {
                        $protected[]=$name;
                    } else {
                        if (!$protected || end($protected)!==$name) return $html;
                        array_pop($protected);
                    }
                } elseif (!$protected && $markup) {
                    // Collapse only whitespace outside quoted values in ordinary, well-formed tags.
                    // Refuse ambiguous/malformed attribute syntax, rather than guessing.
                    if (!preg_match('~^</?[a-z][a-z0-9:_-]*(?:[\t\n\f\r ]+[^\x00-\x20"\x27<>/=]+(?:[\t\n\f\r ]*=[\t\n\f\r ]*(?:"[^"]*"|\x27[^\x27]*\x27|[^\x00-\x20"\x27`=<>]+))?)*[\t\n\f\r ]*/?>$~iD',$m[0])) return $html;
                    $tag = preg_replace_callback('~"[^"]*"|\x27[^\x27]*\x27|[\t\n\f\r ]+~', static function($part) {
                        return $part[0][0] === '"' || $part[0][0] === "'" ? $part[0] : ' ';
                    }, $m[0]);
                    if (!is_string($tag)) return $html;
                    $out .= preg_replace('~[ \t\r\n\f]+>$~D', '>', $tag); $pos = $end; continue;
                }
            } else {
                // Unknown declaration, malformed markup or ambiguous token: do not risk changing it.
                return $html;
            }
            $out .= substr($html, $start, $end-$start); $pos=$end;
            if ($pos > $length) return $html;
        }
        if ($protected) return $html;
        $out .= substr($html,$pos);
        return strlen($out) < $length ? $out : $html;
    }
}
