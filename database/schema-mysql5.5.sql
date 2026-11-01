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
-- ============================================
-- InsiteCMS 数据库结构（开源纯洁版）
--
-- 用途：全新部署时一次性导入。导入前先在 phpMyAdmin 左上角选中（或新建）
--       你的目标数据库，再导入本文件——本文件【不含建库语句】，所有表
--       直接建在你选中的库里（库名随部署环境而定，不写死）。
--       命令行方式：mysql -u用户名 -p 你的库名 < database/schema.sql
-- 内容：10 张表 + 通用企业示例数据（3 栏目 / 6 篇文章 /
--       3 产品分类 / 6 个产品 / 2 个单页）
-- 特性：建表与种子全部幂等（IF NOT EXISTS + ON DUPLICATE / INSERT IGNORE），
--       同一文件重复导入零报错；users 用 INSERT IGNORE，
--       重复导入【不会】把客户改过的 admin 密码重置回 admin123。
--
-- ★ 表前缀必须保持为空 ★
-- 本文件建的表一律不带前缀，.env 的 DB_PREFIX 也必须留空，两者才配得上。
-- 原因是 ThinkPHP 的 Model 一旦声明了 protected $table（本项目 8 个模型
-- 全都声明了），表名就走 Query::table() 这条路，【不会拼前缀】；
-- 而 Db::name() 走的是另一条路，【会拼前缀】。
-- 所以 DB_PREFIX 一旦非空，模型查 articles、Db::name() 查 ins_xxx，
-- 两套表名同时存在，后台直接报 Table 'xxx' doesn't exist。
-- 若确实需要前缀：要么把所有模型的 $table 改成带前缀的完整表名，
-- 要么把 Db::name() 全部换成写死表名，二选一，改完再动 .env。
--
-- ⚠️ 已有数据的站点不要拿本文件「刷新」——ON DUPLICATE 会把你的
--    文章/产品/设置覆盖回示例值。要改内容请走后台。
--
-- 上线前清理演示数据（按需取消注释执行）：
-- SET FOREIGN_KEY_CHECKS=0;
-- TRUNCATE TABLE `article_tags`;
-- TRUNCATE TABLE `tags`;
-- TRUNCATE TABLE `articles`;
-- TRUNCATE TABLE `categories`;
-- TRUNCATE TABLE `product_categories`;
-- TRUNCATE TABLE `products`;
-- DELETE FROM `pages` WHERE `slug` IN ('about','contact');
-- DELETE FROM `settings` WHERE `key` IN
--   ('site_name','site_slogan','site_address','site_phone','site_email',
--    'seo_title','seo_keywords','seo_description','theme',
--    'module_article','module_page','module_product');
-- SET FOREIGN_KEY_CHECKS=1;
-- ============================================

-- @@DDL-BEGIN@@
CREATE TABLE IF NOT EXISTS `categories` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `parent_id` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '父级ID，0=顶级',
  `name` VARCHAR(100) NOT NULL COMMENT '栏目名',
  `name_en` VARCHAR(100) DEFAULT '' COMMENT '英文栏目名（前台双语切换，留空回退中文）',
  `slug` VARCHAR(100) NOT NULL COMMENT 'URL别名',
  `sort` INT NOT NULL DEFAULT 0,
  `seo_title` VARCHAR(200) DEFAULT '',
  `seo_keywords` VARCHAR(255) DEFAULT '',
  `seo_description` VARCHAR(500) DEFAULT '',
  `seo_title_en` VARCHAR(200) DEFAULT '' COMMENT '英文SEO标题（双语切换）',
  `seo_description_en` VARCHAR(500) DEFAULT '' COMMENT '英文SEO描述（双语切换）',
  `created_at` DATETIME DEFAULT NULL,
  `updated_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_slug` (`slug`),
  KEY `idx_parent` (`parent_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='栏目';

-- 文章表
CREATE TABLE IF NOT EXISTS `articles` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `category_id` INT UNSIGNED NOT NULL DEFAULT 0,
  `title` VARCHAR(200) NOT NULL,
  `title_en` VARCHAR(200) DEFAULT '' COMMENT '英文标题（前台双语切换，留空回退中文）',
  `slug` VARCHAR(191) NOT NULL COMMENT 'URL别名，唯一',
  `summary` VARCHAR(500) DEFAULT '',
  `summary_en` VARCHAR(500) DEFAULT '' COMMENT '英文摘要（双语切换）',
  `content` LONGTEXT COMMENT '正文HTML（富文本）',
  `content_en` LONGTEXT COMMENT '英文正文HTML（双语切换）',
  `cover` VARCHAR(255) DEFAULT '' COMMENT '封面图',
  `status` TINYINT NOT NULL DEFAULT 0 COMMENT '0=草稿 1=已发布',
  `is_top` TINYINT NOT NULL DEFAULT 0,
  `views` INT UNSIGNED NOT NULL DEFAULT 0,
  `seo_title` VARCHAR(200) DEFAULT '',
  `seo_keywords` VARCHAR(255) DEFAULT '',
  `seo_description` VARCHAR(500) DEFAULT '',
  `seo_title_en` VARCHAR(200) DEFAULT '' COMMENT '英文SEO标题（双语切换）',
  `seo_description_en` VARCHAR(500) DEFAULT '' COMMENT '英文SEO描述（双语切换）',
  `published_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME DEFAULT NULL,
  `updated_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_slug` (`slug`),
  KEY `idx_cat_status` (`category_id`,`status`),
  KEY `idx_pub` (`published_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='文章';

-- 产品表（企业主题「产品中心」）
-- cat 存分类名字符串（product_categories.name 的冗余快照），
-- 权威分类元信息（排序/是否展示）在 product_categories 表，见该表上方注释
CREATE TABLE IF NOT EXISTS `products` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `cat` VARCHAR(100) NOT NULL DEFAULT '' COMMENT '产品分类名',
  `name` VARCHAR(200) NOT NULL COMMENT '产品名称',
  `slug` VARCHAR(191) NOT NULL COMMENT 'URL别名，唯一',
  `summary` VARCHAR(500) DEFAULT '',
  `content` LONGTEXT COMMENT '产品详情HTML（富文本）',
  `cover` VARCHAR(255) DEFAULT '' COMMENT '主图',
  `gallery` TEXT COMMENT '图集JSON数组',
  `model_no` VARCHAR(100) DEFAULT '' COMMENT '型号',
  `price` VARCHAR(100) DEFAULT '' COMMENT '价格展示文本，如「面议」「¥9,800」',
  `specs` TEXT COMMENT '规格参数，每行一条「键:值」（中英文冒号均可）',
  `status` TINYINT NOT NULL DEFAULT 0 COMMENT '0=草稿 1=已发布',
  `is_top` TINYINT NOT NULL DEFAULT 0,
  `sort` INT NOT NULL DEFAULT 0,
  `views` INT UNSIGNED NOT NULL DEFAULT 0,
  `seo_title` VARCHAR(200) DEFAULT '',
  `seo_keywords` VARCHAR(255) DEFAULT '',
  `seo_description` VARCHAR(500) DEFAULT '',
  `published_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME DEFAULT NULL,
  `updated_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_slug` (`slug`),
  KEY `idx_cat_status` (`cat`,`status`),
  KEY `idx_pub` (`published_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='产品';

-- 产品分类表
-- 【为什么不直接用 products.cat 就够了】
-- 只有一个分类时确实够用，但一旦要排序（谁排前面）、要控制展示与否、
-- 要在「零产品的分类」里先占个位（企业客户演示常见：先列「即将上线」，
-- 攒够产品再上架），就必须有一张独立的表来承载这些元信息。
-- products.cat 保留为分类名的冗余快照：前台列表按它过滤是现成的
-- 且能吃索引，改成外键要动全部查询与历史数据，收益不抵风险。
-- 两边的一致性由 ProductCategoryService::rename() / delete() 统一维护。
CREATE TABLE IF NOT EXISTS `product_categories` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(100) NOT NULL COMMENT '分类名（与 products.cat 对应）',
  `slug` VARCHAR(100) DEFAULT NULL COMMENT 'URL别名，NULL 表示未指定',
  `sort` INT NOT NULL DEFAULT 0,
  `is_show` TINYINT NOT NULL DEFAULT 1 COMMENT '0=前台不展示该分类入口 1=展示',
  `created_at` DATETIME DEFAULT NULL,
  `updated_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_name` (`name`),
  UNIQUE KEY `uk_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='产品分类';

-- 单页表（关于我们、联系方式等固定页面）
CREATE TABLE IF NOT EXISTS `pages` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `slug` VARCHAR(100) NOT NULL COMMENT 'URL别名，唯一',
  `title` VARCHAR(200) NOT NULL,
  `title_en` VARCHAR(200) DEFAULT '' COMMENT '英文标题（前台双语切换，留空回退中文）',
  `content` LONGTEXT COMMENT '正文HTML（富文本）',
  `content_en` LONGTEXT COMMENT '英文正文HTML（双语切换）',
  `seo_title` VARCHAR(200) DEFAULT '',
  `seo_keywords` VARCHAR(255) DEFAULT '',
  `seo_description` VARCHAR(500) DEFAULT '',
  `seo_title_en` VARCHAR(200) DEFAULT '' COMMENT '英文SEO标题（双语切换）',
  `seo_description_en` VARCHAR(500) DEFAULT '' COMMENT '英文SEO描述（双语切换）',
  `sort` INT NOT NULL DEFAULT 0,
  `created_at` DATETIME DEFAULT NULL,
  `updated_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='单页';

-- 媒体资源表
CREATE TABLE IF NOT EXISTS `media` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `path` VARCHAR(255) NOT NULL COMMENT '存储路径',
  `filename` VARCHAR(255) NOT NULL COMMENT '原始文件名',
  `mime` VARCHAR(100) NOT NULL DEFAULT '',
  `size` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='媒体资源';

-- 用户表
CREATE TABLE IF NOT EXISTS `users` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `username` VARCHAR(50) NOT NULL,
  `password` VARCHAR(255) NOT NULL COMMENT 'password_hash 哈希',
  `nickname` VARCHAR(50) DEFAULT '',
  `avatar`  VARCHAR(255) NOT NULL DEFAULT '' COMMENT '自定义头像URL，空则用默认头像',
  `role` VARCHAR(20) NOT NULL DEFAULT 'admin',
  `status` TINYINT NOT NULL DEFAULT 1,
  `created_at` DATETIME DEFAULT NULL,
  `updated_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='用户';

-- 站点设置表
CREATE TABLE IF NOT EXISTS `settings` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `key` VARCHAR(100) NOT NULL,
  `value` TEXT,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_key` (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='站点设置';

-- 标签表
-- 多对多而不是在 articles 上塞一个 tags 字段：
-- 标签要能被「点开」看同一标签下的文章，也要能从标签反查文章；
-- CSV 字段只能做 LIKE '%xxx%' 模糊串，两个标签会互相误匹配
-- （"Java" 命中 "JavaScript"），也建不了索引。
CREATE TABLE IF NOT EXISTS `tags` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(50) NOT NULL COMMENT '标签名（唯一）',
  `slug` VARCHAR(100) NOT NULL DEFAULT '' COMMENT 'URL 别名，前台标签页用',
  `created_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_name` (`name`),
  KEY `idx_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='标签';

-- 文章-标签关联
-- 联合主键同时兼当索引：按文章查标签、按标签查文章两边都用得上，
-- 后者再补一个 idx_tag 即可（联合主键的最左前缀是 article_id，查 tag_id 用不上）
CREATE TABLE IF NOT EXISTS `article_tags` (
  `article_id` INT UNSIGNED NOT NULL,
  `tag_id` INT UNSIGNED NOT NULL,
  PRIMARY KEY (`article_id`,`tag_id`),
  KEY `idx_tag` (`tag_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='文章-标签关联';

-- ============================================
-- 种子数据（InsiteCMS 官网演示 + 智能制造产品示例）
-- 全部幂等；登录 admin / admin123，首次登录后请立即改密码
-- ============================================

-- 管理员。用 INSERT IGNORE 而不是 ON DUPLICATE KEY UPDATE：
-- 后者会在重复导入时把客户改过的密码重置回 admin123，IGNORE 只保证账号存在。
-- @@DDL-END@@

-- ============================================
-- 演示数据
--
-- 示例站「星澜智能」是一家虚构的智能硬件厂商，与任何真实企业无关，
-- 唯一作用是让新站点导入后立刻呈现完整形态：栏目有文章、产品中心有
-- 分类与产品、单页有正文。上线前请在后台逐条替换为贵司内容，
-- 或执行文件头部的清理语句一次性清空。
-- ============================================

-- ↑ 以下 users 种子为通用企业演示数据，与官网主题无关，导出时从上游结构文件复用
INSERT IGNORE INTO `users` (`username`,`password`,`nickname`) VALUES
('admin','$2y$10$gDqmqMaEWAnHUNqnt3GegesYyNdcUu1/wm3dE/UITOUyNAU8sLfwm','管理员');

-- 站点设置：示例站「星澜智能」
-- 刻意不写 site_url：留空时 canonical / sitemap 自动探测当前域名，
-- 预置一个示例域名反而会导出错误的 canonical。
INSERT INTO `settings` (`key`,`value`) VALUES
('site_name','星澜智能'),
('icp_no',''),
('site_slogan','智能巡检与工业物联网解决方案'),
('site_address',''),
('site_phone',''),
('site_email',''),
('seo_title','星澜智能 | 智能巡检与工业物联网解决方案'),
('seo_keywords','智能巡检,巡检机器人,工业物联网,智慧厂区,设备监测'),
('seo_description','星澜智能示例站点：基于 InsiteCMS 搭建的企业官网，产品中心、新闻与单页开箱即用。上线前请在后台「站点设置」逐项替换为贵司信息。'),
-- 前台主题：enterprise 为内置通用企业主题（后台「站点设置」可切换）
('theme','enterprise'),
-- 模块开关：文章 / 单页 / 产品全部开启（后台「模块开关」可关）
('module_article','1'),
('module_page','1'),
('module_product','1'),
-- 媒体库容量配额（MB）。主机磁盘配额是硬约束，用量必须随时可见。
-- 后台「媒体库」页面可直接改这个值
('media_quota_mb','1200'),
-- 页脚署名（Powered by）：默认全开，指向开源项目本身而非站内首页。
-- 站长可在后台「站点设置 → 页脚署名」里改文案或关掉；
-- 关掉后仍保留一句最小版权声明（MIT 要求保留版权声明）
('powered_by_enabled','1'),
('powered_by_show_version','1'),
('powered_by_show_license','1'),
('powered_by_show_links','1'),
('powered_by_label','Powered by'),
('powered_by_name','InsiteCMS'),
('powered_by_url','https://gitee.com/lennyash/insitecms'),
-- 程序包下载：默认关闭。
-- 该功能从站点目录动态打包源码，官方发行站可按需开启；
-- 已上线的业务站开启后会把二次开发代码一并发给访客，务必谨慎。
('package_download_enabled','0')
ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);

-- 文章栏目（企业站三个常规栏目：对外动态、行业观察、知识沉淀）
INSERT INTO `categories` (`name`,`slug`,`sort`,`seo_title`,`seo_keywords`,`seo_description`) VALUES
('公司动态','news',10,'公司动态 | 星澜智能','公司新闻,企业动态','星澜智能的公司新闻与业务动态。'),
('行业资讯','industry',20,'行业资讯 | 星澜智能','行业动态,市场分析','智能运维与工业物联网领域的行业观察。'),
('技术分享','tech',30,'技术分享 | 星澜智能','技术方案,产品知识','设备选型、部署与运维相关的技术文章。')
ON DUPLICATE KEY UPDATE
  `sort` = VALUES(`sort`),
  `seo_title` = VALUES(`seo_title`),
  `seo_keywords` = VALUES(`seo_keywords`),
  `seo_description` = VALUES(`seo_description`);

-- 文章（6 篇示例内容；cover 留空，前台自动走 pi-N 渐变占位图）
-- category_id 写死 1/2/3 对应上面三个栏目；ON DUPLICATE 子句含
-- category_id，重复导入时按 slug 命中即可自愈历史错位。
INSERT INTO `articles`
(`category_id`,`title`,`slug`,`summary`,`content`,`cover`,`status`,`is_top`,`views`,`seo_title`,`seo_keywords`,`seo_description`,`published_at`) VALUES

(1,'这是一篇示例文章，点击后台即可替换','sample-first-post',
'每条演示内容都带着「怎么改」的说明——读完这一篇，栏目、文章、单页的维护路径就走通了。',
'<p>欢迎使用 InsiteCMS。这篇是随库导入的示例文章，作用是让你在新站点第一次登录后，前台不会是一片空白。</p>
<h2>怎么改掉它</h2>
<p>后台「文章管理 → 文章列表」找到本条，点编辑即可修改标题、正文、封面与摘要；不想留就直接删除。</p>
<h2>值得顺手看一眼的几处</h2>
<ul><li><strong>别名（slug）</strong>——它决定 URL 长什么样，由标题拼音即时生成，也可以手动填。已有别名不会被覆盖，改了历史链接就断了。</li><li><strong>定时发布</strong>——发布时间一次设好，到点自动上线，不用守着。</li><li><strong>置顶与浏览量</strong>——首页与列表页的排序都吃这两个值。</li><li><strong>SEO 三件套</strong>——每条文章都能单独设 title / keywords / description，不设则回落到站点全局设置。</li></ul>
<h2>下一步</h2>
<p>把「站点设置」里的站名与简介换成你自己的，再把产品中心那 6 个示例产品清掉，一个空壳企业站就准备好了。</p>',
'',1,1,128,'这是一篇示例文章，点击后台即可替换 | 星澜智能','示例文章,InsiteCMS,使用指南','InsiteCMS 示例文章：介绍栏目、文章、别名与定时发布的维护路径。','2026-01-06 09:00:00'),

(1,'产品上线第一周：我们收到了哪些反馈','sample-week-one-feedback',
'示例文章二。演示同一栏目下多篇列表、分页与摘要截断的实际效果。',
'<p>这一篇用来撑列表页。一个栏目下只有 1 篇文章时，你看不出分页、摘要截断和排序的实际效果，所以示例数据故意给了 6 篇。</p>
<h2>列表页由什么决定</h2>
<ul><li>排序：置顶优先，其次按发布时间倒序。</li><li>摘要：列表只展示 summary 字段，留空时前台会截正文，效果通常不如手写一句。</li><li>封面：留空则走主题内置的渐变占位图，不会破相。</li></ul>
<h2>小结</h2>
<p>把这三样按你的内容习惯设一遍，列表页就成型了。</p>',
'',1,0,86,'产品上线第一周：我们收到了哪些反馈 | 星澜智能','用户反馈,列表页,摘要','示例文章：说明列表页的排序、摘要与封面规则。','2026-01-13 09:00:00'),

(2,'工业巡检的三种路线，以及各自的适用边界','sample-inspection-routes',
'示例文章三。放在「行业资讯」栏目下，演示多栏目之间的内容归置。',
'<p>这一篇属于「行业资讯」栏目，用来说明一件事：栏目是前台导航的骨架，内容归到哪个栏目，直接决定用户能不能找到它。</p>
<h2>归置建议</h2>
<ul><li>公司自己的事——签约、参展、招聘——放「公司动态」。</li><li>对行业的判断放「行业资讯」，这类内容对搜索友好。</li><li>能长期带来自然流量的操作手册放「技术分享」。</li></ul>
<h2>边界</h2>
<p>一篇文章只属于一个栏目。确实要跨栏目，用标签做交叉引用，别复制成两份。</p>',
'',1,0,64,'工业巡检的三种路线，以及各自的适用边界 | 星澜智能','工业巡检,方案选型','示例文章：说明栏目归置与内容组织方式。','2026-01-20 09:00:00'),

(2,'年度行业报告要点摘录','sample-industry-report',
'示例文章四。演示带浏览量与排序权重的普通文章形态。',
'<p>再一篇「行业资讯」，主要用来观察列表页在多篇文章下的分页表现。</p>
<h2>看什么</h2>
<p>列表页每页条数在后台可调。超过一页时，分页链接形如 <code>/article/page/2</code>，搜索引擎会把它当作独立页面收录。</p>
<h2>提醒</h2>
<p>示例内容清掉之后，如果某个栏目下没有任何文章，前台该栏目页会显示空列表而不是报错——这是刻意的，先建栏目再攒内容的站点很常见。</p>',
'',1,0,51,'年度行业报告要点摘录 | 星澜智能','行业报告,分页','示例文章：说明分页与空栏目的表现。','2026-01-27 09:00:00'),

(3,'如何在虚拟主机上把站点跑起来','sample-deploy-on-shared-hosting',
'示例文章五。演示正文里的代码、表格与列表混排。',
'<p>这一篇演示正文的排版能力。后台编辑器输出的都是标准 HTML，标题、列表、代码、表格都能直接用。</p>
<h2>最小部署四步</h2>
<ul><li>上传程序包并解压。</li><li>新建数据库，字符集选 utf8mb4。</li><li>导入 <code>database/schema.sql</code>。</li><li>把站点根目录指向 <code>public/</code>，写好根目录的 <code>.env</code>。</li></ul>
<h2>最容易踩的两个坑</h2>
<ul><li>根目录指向了项目根而不是 <code>public/</code>——源码会被直接下载。</li><li><code>runtime/</code> 没有写权限——缓存写不进去，页面白屏。</li></ul>
<p>完整的上线核对清单见 <code>docs/部署指南.md</code>。</p>',
'',1,0,97,'如何在虚拟主机上把站点跑起来 | 星澜智能','部署,虚拟主机,ThinkPHP','示例文章：最小部署四步与两个高频坑。','2026-02-03 09:00:00'),

(3,'备份与恢复：动手之前先确认这三件事','sample-backup-checklist',
'示例文章六。后台「数据库备份」功能的使用注意事项。',
'<p>InsiteCMS 后台自带数据库备份与恢复，备份文件含完整表结构与数据。用它之前，先确认三件事。</p>
<h2>三件事</h2>
<ul><li><strong>备份目录不可从公网访问。</strong>备份文件里含用户表，也就是密码哈希。</li><li><strong>先手动下载一份留底。</strong>恢复是覆盖式的，出错时你需要一个已知可用的副本。</li><li><strong>恢复前关掉站点。</strong>有写入进行时恢复，得到的是一份不一致的数据。</li></ul>
<h2>更稳的做法</h2>
<p>把备份当成迁移手段而不是日常保险。日常保险交给主机商的自动快照，或者 <code>mysqldump</code> 定时任务。</p>',
'',1,0,73,'备份与恢复：动手之前先确认这三件事 | 星澜智能','备份,恢复,数据库','示例文章：数据库备份与恢复的使用注意事项。','2026-02-10 09:00:00')
ON DUPLICATE KEY UPDATE
  `category_id` = VALUES(`category_id`),
  `title` = VALUES(`title`),
  `summary` = VALUES(`summary`),
  `content` = VALUES(`content`),
  `status` = VALUES(`status`),
  `is_top` = VALUES(`is_top`),
  `views` = VALUES(`views`),
  `seo_title` = VALUES(`seo_title`),
  `seo_keywords` = VALUES(`seo_keywords`),
  `seo_description` = VALUES(`seo_description`),
  `published_at` = VALUES(`published_at`);

-- ↑ 以下 product_categories 种子为通用企业演示数据，与官网主题无关，导出时从上游结构文件复用
INSERT INTO `product_categories` (`name`,`slug`,`sort`,`is_show`) VALUES
('智能硬件','hardware',10,1),
('软件平台','platform',20,1),
('解决方案','solution',30,1)
ON DUPLICATE KEY UPDATE
  `slug` = VALUES(`slug`),
  `sort` = VALUES(`sort`),
  `is_show` = VALUES(`is_show`);

-- ↑ 以下 products 种子为通用企业演示数据，与官网主题无关，导出时从上游结构文件复用
INSERT INTO `products`
(`cat`,`name`,`slug`,`summary`,`content`,`cover`,`gallery`,`model_no`,`price`,`specs`,`status`,`is_top`,`sort`,`views`,`seo_title`,`seo_keywords`,`seo_description`,`published_at`) VALUES

('智能硬件','XL-R700 智能巡检机器人','xl-r700-inspection-robot',
'自主导航 + 红外热成像，7×24 小时厂区巡检，异常实时回传中台。',
'<h2>稳定可靠的厂区巡检</h2>
<p>XL-R700 面向变电站、厂区、矿区等无人值守场景，融合激光 SLAM 自主导航与红外热成像，单机日巡检里程可达 30 公里，异常识别准确率 99.2%。</p>
<h2>核心能力</h2>
<ul><li>厘米级建图与自主路径规划，支持复杂厂房与室外混合场景</li><li>红外 + 可见光双光模块，识别漏液、过热、异响等 20+ 类异常</li><li>断网续传：弱网环境本地缓存，链路恢复后自动补传</li><li>支持 7×24 小时无人值守运行，电池 4 小时快换不停机</li></ul>
<h2>典型应用</h2>
<p>已落地于 120+ 家制造企业的配电房、泵站、成品仓等场景，平均替代人工巡检 70% 的工作量。</p>',
'/static/demo/prod-1.svg','','XL-R700','面议',
'巡检半径:800 米
避障能力:激光 SLAM + 视觉融合
识别准确率:99.2%
续航时间:4 小时（可换电）
工作温度:-20℃ ~ 55℃
防护等级:IP54',1,1,100,326,'','','','2026-09-15 09:00:00'),

('智能硬件','XL-Edge 边缘计算网关','xl-edge-gateway',
'工业级防护，毫秒级本地推理，断网续传，协议全兼容。',
'<h2>让数据在靠近设备的地方产生价值</h2>
<p>XL-Edge 部署在产线侧，完成数据清洗、特征提取与模型推理，只把结果回传中台。在网络条件差的老旧产线上也能稳定工作。</p>
<h2>兼容性</h2>
<ul><li>支持 Modbus、OPC UA、Profinet、EtherCAT 等 12 种工业协议</li><li>内置时序数据库，单机可缓存 30 天原始数据</li><li>模型热更新，无需停机重启</li><li>支持容器化部署，可运行第三方算法</li></ul>',
'/static/demo/prod-2.svg','','XL-Edge','面议',
'协议支持:12 种工业协议
本地存储:30 天原始数据
推理延迟:< 20ms
工作温度:-40℃ ~ 70℃
网络接口:4× 千兆 + 2× 光口',1,0,90,188,'','','','2026-08-20 09:00:00'),

('软件平台','星合数据中台 DMP','starlan-dmp',
'打通设备、产线、经营数据，一处定义、全局复用。',
'<h2>统一的数据底座</h2>
<p>DMP 把分散在各系统中的设备数据、生产数据与经营数据统一建模，形成企业级数据资产层，为上层应用提供一致的数据口径。</p>
<h2>能力概览</h2>
<ul><li>设备接入：支持 30+ 种工业协议与 300+ 种设备型号</li><li>数据治理：统一元数据管理、血缘追踪、质量规则配置</li><li>指标体系：一次定义指标，全局复用，避免口径打架</li><li>开放 API：标准 REST / GraphQL 接口对接既有系统</li></ul>',
'/static/demo/prod-3.svg','','DMP-5.0','面议',
'接入协议:30+ 种
设备型号:300+ 种
日均处理量:90 亿条
可用性:99.95%',1,0,80,256,'','','','2026-07-10 09:00:00'),

('软件平台','预测性维护系统','predictive-maintenance',
'振动与温度趋势分析，故障提前 14 天预警，减少非计划停机。',
'<h2>从被动抢修到主动预警</h2>
<p>系统持续采集设备的振动、温度、电流等多维信号，基于劣化趋势模型提前给出故障预警，让停机从「突发」变成「计划内」。</p>
<h2>预警能力</h2>
<ul><li>轴承、齿轮箱、电机三类常见部件的故障特征库</li><li>平均提前 14 天发现潜在故障，预警准确率 91%</li><li>每次预警附带检修建议与备件清单</li><li>停机时间与备件成本双下降</li></ul>',
'/static/demo/prod-3.svg','','PM-3.2','面议',
'预警提前期:平均 14 天
预警准确率:91%
监测部件:3 类核心部件
部署方式:边缘侧部署',1,0,70,142,'','','','2026-06-05 09:00:00'),

('解决方案','智慧工厂整体解决方案','smart-factory-solution',
'从单点智能到全局协同，覆盖 6 大制造场景的一站式方案。',
'<h2>不只是一堆设备</h2>
<p>基于对离散与流程制造业 6 大场景的理解，提供从咨询规划、系统集成到运营优化的整体方案，避免「买了很多设备却用不起来」。</p>
<h2>覆盖场景</h2>
<ul><li>设备管理：状态监测、预测性维护、备件管理</li><li>质量管理：在线质检、缺陷溯源、SPC 分析</li><li>能源管理：用能监测、峰谷调度、能效优化</li><li>生产协同：工单调度、在制品追踪、产能分析</li><li>安全环保：作业行为识别、排放监测</li><li>仓储物流：AGV 调度、智能仓储</li></ul>',
'/static/demo/prod-1.svg','','SF-Suite','面议',
'覆盖场景:6 大制造场景
实施周期:平均 21 天上线
交付方式:标准化产品 + 模块化实施
服务范围:交付即开始，全程护航',1,0,60,97,'','','','2026-05-18 09:00:00'),

('解决方案','能源管理优化系统','energy-optimization',
'用能实时监测与智能调度，综合能耗平均下降 12%。',
'<h2>把能耗变成可管理的成本项</h2>
<p>系统接入电、水、气各类计量数据，按车间/产线/工位逐级核算能耗，识别异常用能并给出调度建议，客户综合能耗平均下降 12%。</p>
<h2>功能</h2>
<ul><li>分级计量：按产线、设备建立能耗台账</li><li>异常识别：自动识别空载、跑空、异常峰值</li><li>智能调度：结合生产计划做峰谷负荷优化</li><li>报表输出：能耗日报、月度成本分析</li></ul>',
'/static/demo/prod-2.svg','','EM-2.4','面议',
'接入计量点:不限
能耗降幅:平均 12%
统计粒度:到单台设备
报表:日报 + 月度成本分析',1,0,50,134,'','','','2026-04-22 09:00:00')
ON DUPLICATE KEY UPDATE
  `cat` = VALUES(`cat`),
  `name` = VALUES(`name`),
  `summary` = VALUES(`summary`),
  `content` = VALUES(`content`),
  `cover` = VALUES(`cover`),
  `model_no` = VALUES(`model_no`),
  `price` = VALUES(`price`),
  `specs` = VALUES(`specs`),
  `is_top` = VALUES(`is_top`),
  `sort` = VALUES(`sort`);

-- 单页（企业站两个必备固定页：关于我们、联系我们）
-- 示例站的其他页面（优势/架构/文档等）属于建站者自己的信息架构，
-- 不预置成模板，避免把一种站点结构强加给所有新用户。
INSERT INTO `pages` (`slug`,`title`,`content`,`seo_title`,`seo_keywords`,`seo_description`,`sort`) VALUES
('about','关于我们',
'<h2>关于星澜智能</h2>
<p>这是一家虚构的智能硬件厂商，作为 InsiteCMS 的示例站点存在——与任何真实企业无关。它的作用只有一个：让你导入数据库后立刻看到一套结构完整的企业站，而不是一个空后台。</p>
<h2>单页和文章的区别</h2>
<p>单页没有栏目、没有发布时间、不进 RSS，适合放那些「一直在原地」的内容：关于我们、联系我们、服务条款、隐私政策。文章则有栏目与时间线，适合持续更新的内容。</p>
<h2>怎么把它换成你的</h2>
<ul><li>后台「页面管理」编辑本页，把上面几段替换成贵司介绍。</li><li>需要新页面（比如「服务条款」）就新建一条，别名填 <code>terms</code>，前台地址即为 <code>/page/terms</code>。</li><li>导航栏里挂哪些单页由主题的菜单设置决定，改别名会同步影响链接。</li></ul>
<p>示例内容全部清掉之后，这套系统就是一个干净的骨架，随时可以开始装你自己的东西。</p>',
'关于我们 | 星澜智能','关于我们,公司介绍','关于星澜智能：InsiteCMS 示例站点的说明与单页用法。',1),

('contact','联系我们',
'<h2>联系方式</h2>
<p>这是示例单页。页面上的联系方式全部留空，等你填自己的。</p>
<h2>这些信息填在哪</h2>
<p>地址、电话、邮箱这类全站共用的字段，在后台「站点设置」里维护，页脚与本页都会读取——不要散抄到多个页面，改一处漏三处是这类站点最常见的失配。</p>
<h2>想加一个留言表单？</h2>
<p>当前版本不含表单模块。一个务实的过渡做法：在本页放邮箱地址与电话，或者挂一个第三方表单服务的嵌入代码。等确实需要把留言存进数据库、并在后台查看时，再把它做成一个模块——那时你会发现模块注册表就是为这件事准备的。</p>',
'联系我们 | 星澜智能','联系我们,联系方式,地址,电话','星澜智能联系方式：地址、电话与邮箱。',2)
ON DUPLICATE KEY UPDATE
  `title` = VALUES(`title`),
  `content` = VALUES(`content`),
  `seo_title` = VALUES(`seo_title`),
  `seo_keywords` = VALUES(`seo_keywords`),
  `seo_description` = VALUES(`seo_description`),
  `sort` = VALUES(`sort`);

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