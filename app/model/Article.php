<?php
declare(strict_types=1);

namespace app\model;

use think\Model;

class Article extends Model
{
    protected $table = 'articles';
    protected $autoWriteTimestamp = 'datetime';
    protected $createTime = 'created_at';
    protected $updateTime = 'updated_at';

    public function category()
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    /** 列表页专用：只取必要字段，避免查大字段（含双语字段） */
    public function scopeListField($query)
    {
        return $query->field('id,category_id,title,title_en,slug,summary,summary_en,cover,status,is_top,views,published_at,created_at');
    }
}
