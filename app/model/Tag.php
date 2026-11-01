<?php
declare(strict_types=1);

namespace app\model;

use think\Model;

class Tag extends Model
{
    protected $table = 'tags';
    // 只有 created_at，没有 updated_at：标签改名等于新建另一个标签，
    // 不开这个口子，避免悄悄把老文章的标签含义改掉
    protected $autoWriteTimestamp = 'datetime';
    protected $createTime = 'created_at';
    protected $updateTime = false;

    /** URL 别名：小写、连字符分词。中文保留原样（UTF-8 的 URL 可读，浏览器会自动百分号编码） */
    public static function slugify(string $name): string
    {
        $s = strtolower(trim($name));
        // 空格、下划线、斜杠、加号都当分词符
        $s = preg_replace('/[\s_\/\+\.]+/u', '-', $s) ?? '';
        // 去掉保留不住的符号：URL 里会百分号编码成一串乱码，不如直接删
        $s = preg_replace('/[^\p{L}\p{N}\-]+/u', '', $s) ?? '';
        return trim($s, '-');
    }
}
