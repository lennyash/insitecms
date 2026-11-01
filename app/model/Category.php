<?php
declare(strict_types=1);

namespace app\model;

use think\Model;

class Category extends Model
{
    protected $table = 'categories';
    protected $autoWriteTimestamp = 'datetime';

    public function articles()
    {
        return $this->hasMany(Article::class, 'category_id');
    }
}
