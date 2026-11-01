<?php
declare(strict_types=1);

namespace app\model;

use think\Model;

class Media extends Model
{
    protected $table = 'media';
    protected $autoWriteTimestamp = 'datetime';
}
