<?php
declare(strict_types=1);

namespace app\model;

use think\Model;

class Product extends Model
{
    protected $table = 'products';
    protected $autoWriteTimestamp = 'datetime';
    protected $createTime = 'created_at';
    protected $updateTime = 'updated_at';

    /**
     * 图集 JSON 字符串 → 数组（空/损坏返回空数组）
     */
    public function getGalleryListAttr(): array
    {
        $raw = (string)($this->getAttr('gallery') ?: '');
        if ($raw === '') {
            return [];
        }
        $arr = json_decode($raw, true);
        return is_array($arr) ? array_values(array_filter($arr, 'is_string')) : [];
    }

    /**
     * 规格参数文本 → [['k'=>键,'v'=>值], ...]
     * 每行一条，支持「键:值」或「键：值」（中文冒号）；
     * 空行与不含冒号的行跳过。模板渲染成参数表。
     */
    public function getSpecListAttr(): array
    {
        return self::parseSpecs((string)($this->getAttr('specs') ?: ''));
    }

    /** 与访问器同规则的静态解析（后台保存前校验也用） */
    public static function parseSpecs(string $text): array
    {
        $list = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            // 先按中文冒号切，再按英文冒号切（取先出现的那个）
            $posCn = mb_strpos($line, '：');
            $posEn = mb_strpos($line, ':');
            $pos  = min($posCn === false ? PHP_INT_MAX : $posCn, $posEn === false ? PHP_INT_MAX : $posEn);
            if ($pos === PHP_INT_MAX || $pos === 0) {
                continue;
            }
            $k = trim(mb_substr($line, 0, $pos));
            $v = trim(mb_substr($line, $pos + 1));
            if ($k === '') {
                continue;
            }
            $list[] = ['k' => $k, 'v' => $v];
        }
        return $list;
    }
}
