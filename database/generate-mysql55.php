<?php
/**
 * 从 schema.sql 生成 MySQL 5.5 兼容版 schema-mysql5.5.sql
 *
 * MySQL 5.5（西部数码等虚拟主机常见）的三个硬限制：
 * 1. DATETIME 列不允许 DEFAULT CURRENT_TIMESTAMP（5.6.5+ 才放开），
 *    且每表只允许一列 TIMESTAMP/DATETIME 带 CURRENT_TIMESTAMP
 *    → 改为 DEFAULT NULL，由 ThinkPHP 模型 autoWriteTimestamp 自己填，
 *      种子数据的时间在文件末尾统一回填
 * 2. InnoDB 索引键上限 767 字节（innodb_large_prefix 默认关），
 *    utf8mb4 下 VARCHAR(200) 的 UNIQUE KEY = 800 字节直接报 1071
 *    → slug 从 VARCHAR(200) 收窄到 VARCHAR(191)（191*4=764 ≤ 767）
 * 3. 建表未指定字符集会继承库默认（虚拟主机上常是 latin1，中文直接乱码）
 *    → 每张表显式 DEFAULT CHARSET=utf8mb4（5.5.3+ 支持）
 */

$src = __DIR__ . '/schema.sql';
$dst = __DIR__ . '/schema-mysql5.5.sql';

$sql = file_get_contents($src);

// 1. 时间戳默认值 → DEFAULT NULL（含 ON UPDATE 的先替换，避免被短模式截断）
$sql = str_replace(
    'DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
    'DATETIME DEFAULT NULL',
    $sql
);
$sql = str_replace(
    'DATETIME DEFAULT CURRENT_TIMESTAMP',
    'DATETIME DEFAULT NULL',
    $sql
);

// 2. VARCHAR(200) 的 slug 收窄到 191（仅 articles / products 两表的 slug 是 200）
$sql = str_replace(
    "`slug` VARCHAR(200) NOT NULL COMMENT 'URL别名，唯一'",
    "`slug` VARCHAR(191) NOT NULL COMMENT 'URL别名，唯一'",
    $sql
);

// 3. 显式字符集
$sql = str_replace(
    ") ENGINE=InnoDB COMMENT=",
    ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT=",
    $sql
);

// 4. 末尾追加种子数据时间回填
$backfill = <<<'SQL'

-- ============================================
-- MySQL 5.5 兼容：时间戳回填
-- 5.5 的 DATETIME 不支持 DEFAULT CURRENT_TIMESTAMP（5.6.5+ 才放开），
-- 建表时已改为 DEFAULT NULL；写入走 ThinkPHP 模型的 autoWriteTimestamp，
-- 种子数据不带时间，这里统一补齐。articles 用各自的 published_at 更自然。
-- ============================================
UPDATE `categories`         SET `created_at` = NOW(), `updated_at` = NOW()          WHERE `created_at` IS NULL;
UPDATE `articles`           SET `created_at` = `published_at`, `updated_at` = `published_at` WHERE `created_at` IS NULL;
UPDATE `products`           SET `created_at` = NOW(), `updated_at` = NOW()          WHERE `created_at` IS NULL;
UPDATE `product_categories` SET `created_at` = NOW(), `updated_at` = NOW()          WHERE `created_at` IS NULL;
UPDATE `pages`              SET `created_at` = NOW(), `updated_at` = NOW()          WHERE `created_at` IS NULL;
UPDATE `media`              SET `created_at` = NOW()                                WHERE `created_at` IS NULL;
UPDATE `users`              SET `created_at` = NOW(), `updated_at` = NOW()          WHERE `created_at` IS NULL;
UPDATE `tags`               SET `created_at` = NOW()                                WHERE `created_at` IS NULL;
SQL;

$sql .= $backfill;

// 5. 头部说明
$header = <<<'SQL'
-- ============================================
-- ★ MySQL 5.5 专用版（由 schema.sql 自动生成，勿手改）
--
-- 主机数据库是 MySQL 5.5（如西部数码部分老虚拟主机）时导入本文件，
-- 5.6.5+ / MariaDB / MySQL 8 请导 database/schema.sql。
--
-- 与主版的差异（MySQL 5.5 三个硬限制所致）：
-- 1. DATETIME 列改 DEFAULT NULL：5.5 不支持 DATETIME DEFAULT CURRENT_TIMESTAMP；
--    写入时间由 ThinkPHP 模型 autoWriteTimestamp 负责，种子数据在文末回填
-- 2. articles/products 的 slug 收窄 VARCHAR(200)→(191)：5.5 InnoDB
--    索引键上限 767 字节，utf8mb4 下 200*4=800 会报 1071
-- 3. 每表显式 DEFAULT CHARSET=utf8mb4：避免继承库默认字符集导致中文乱码
-- ============================================

SQL;

// 插到原有注释头之前
file_put_contents($dst, $header . $sql);

echo "已生成 $dst\n";
echo "校验残留：\n";
echo "  CURRENT_TIMESTAMP: " . substr_count($sql, 'CURRENT_TIMESTAMP') . " 处（应仅剩文末注释与回填无、应为 0）\n";
echo "  VARCHAR(200) slug: " . substr_count($sql, "`slug` VARCHAR(200)") . " 处（应为 0）\n";
echo "  DEFAULT CHARSET=utf8mb4: " . substr_count($sql, 'DEFAULT CHARSET=utf8mb4') . " 处（应为 8 张表）\n";
