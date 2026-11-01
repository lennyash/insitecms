<?php
declare(strict_types=1);

namespace app\model;

use think\Model;

/**
 * 产品分类
 *
 * 注意与 Product 的关系是「按名称匹配」而非外键：
 * products.cat 存的是分类名字符串，所以这里用
 * products.cat = product_categories.name 建立 hasMany。
 */
class ProductCategory extends Model
{
    protected $table = 'product_categories';
    protected $autoWriteTimestamp = 'datetime';
    protected $createTime = 'created_at';
    protected $updateTime = 'updated_at';

    public function products()
    {
        return $this->hasMany(Product::class, 'cat', 'name');
    }
}