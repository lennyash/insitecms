<?php
declare(strict_types=1);

namespace app\common;

/**
 * 富文本白名单过滤（XSS 防护）
 * 保留语义标签，剔除 script/style/iframe/事件属性
 */
class HtmlFilter
{
    private const ALLOWED_TAGS = '<p><br><strong><b><em><i><u><s><h1><h2><h3><h4><h5><h6><ul><ol><li><blockquote><pre><code><a><img><table><thead><tbody><tr><th><td><figure><figcaption><hr><div><span>';

    public static function clean(string $html): string
    {
        $html = strip_tags($html, self::ALLOWED_TAGS);
        // 移除 on* 事件属性与 javascript: 伪协议
        $html = preg_replace('/\son\w+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html) ?? '';
        $html = preg_replace('/(href|src)\s*=\s*(?:"|\'|\s)?\s*javascript:[^"\'>\s]+/i', '$1="#"', $html) ?? '';
        // style 属性中剔除 expression / url()
        $html = preg_replace('/style\s*=\s*"[^"]*(expression|url)\([^"]*"/i', '', $html) ?? '';
        return $html;
    }
}
