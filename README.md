# InsiteCMS

> 轻量级可扩展内容管理系统 · 虚拟主机友好：上传、解压、导入即拥有一套完整官网。
> PHP 8.1+ · ThinkPHP 8 多应用（home / admin / api）· MySQL 5.7+ · 无 SSH、无 Composer 也可部署

**Gitee**：<https://gitee.com/lennyash/insitecms> · **官网 / 在线演示**：[cms.insightyouth.cn](https://cms.insightyouth.cn)

## 它是什么

InsiteCMS 面向「要一个能长期维护的企业站，但不想为此维护一套工程」的人。判断标准很直接：

- 主机只给了 FTP + phpMyAdmin，没有命令行 —— 能装
- 装完不需要写一行代码就能上线 —— 能装
- 三年后接手的人只看后台就懂 —— 能装

技术上它是一台 ThinkPHP 8 多应用骨架：前台、后台、接口三端分离，业务逻辑全部沉在 `service/` 这一层，换框架时这一整层是可以整体带走的资产。

## 默认模板预览

导入 `database/schema.sql` 后无需额外配置，前台即为内置的 `enterprise` 企业模板（演示数据「星澜智能」，上线前可在后台逐条替换）：

**首屏**

![InsiteCMS 默认 enterprise 模板首页首屏](docs/screenshots/enterprise-home.png)

**完整首页**

![InsiteCMS 默认 enterprise 模板完整首页](docs/screenshots/enterprise-home-full.jpg)

**后台概览 / 文章管理**（`/admin`，默认账号 `admin / admin123`，首次登录后请立即修改）

![InsiteCMS 后台概览](docs/screenshots/enterprise-admin-dashboard.png)

![InsiteCMS 文章管理](docs/screenshots/enterprise-admin-article.png)

## 特性

| | |
|---|---|
| **内容模型** | 文章 + 栏目 + 标签、单页、产品中心（含产品分类）、媒体库 |
| **写作体验** | 富文本服务端白名单过滤、别名由标题拼音即时生成、定时发布 |
| **SEO** | 语义化 URL、每页独立 title/keywords/description、JSON-LD、自动站点地图 |
| **运维** | 数据库一键备份 / 恢复、媒体库容量配额与未引用图片识别 |
| **扩展** | 模块注册表（功能按模块开关，零代码启停）、主题即目录（放一个目录进去就能换整站样子） |
| **部署** | `vendor/` 随仓库分发，主机上不需要 Composer |

## 快速开始

### 方式一：虚拟主机 / 无命令行环境

1. 上传程序包并在线解压
2. 主机面板新建 MySQL 数据库（字符集 **utf8mb4**）并授权用户
3. phpMyAdmin 里选中该库，导入 `database/schema.sql`
4. 站点根目录指向 **`public/`**
5. 项目根目录放一个 `.env`（复制 `.env.example` 改）
6. `runtime/` 设为可写

主机数据库是 **MySQL 5.5**（部分老虚拟主机）时改导 `database/schema-mysql5.5.sql`——
5.5 不支持 `DATETIME DEFAULT CURRENT_TIMESTAMP`，且 InnoDB 索引键上限 767 字节，
导主版会直接报错。两份文件建的表完全一致，差异仅在时间戳默认值与 slug 长度。

### 方式二：本地 phpstudy

```bash
# 1. 启动 Apache/Nginx + MySQL，PHP 切到 8.1+
# 2. phpMyAdmin 导入 database/schema.sql
# 3. 项目根目录建 .env：
```

```ini
APP_DEBUG = true
DB_NAME = 你的库名
DB_USER = 你的用户名
DB_PASS = 你的密码
```

```bash
# 4. 站点根目录指向本项目的 public/
```

访问 `http://localhost/` 是前台，`http://localhost/admin` 是后台。
默认账号 **admin / admin123**，登录后请立刻在「个人中心」改掉。

> 数据库密码只从 `.env` 读取。`config/database.php` 里没有任何默认密码，
> 也没有默认的库名与用户名——缺配置会直接报错，而不是连到一个猜出来的库。

## 目录结构

```
app/home        前台
app/admin       后台（URL 前缀 /admin，响应带 X-Robots-Tag: noindex, nofollow，禁止收录且不暴露路径）
app/api         接口（预留）
app/model       数据模型——控制器保持轻薄，业务逻辑一律进 service
service         业务层，三端共用，本项目真正的核心资产
themes/         前台主题，内置 enterprise 一套
public/         Web 根目录，唯一对外暴露的目录
runtime/        缓存与日志，需要可写
database/       表结构与演示数据
docs/           部署指南
```

主题机制不设注册表：在 `themes/` 下放一个目录，里面写 `theme.json` 与
`layout.html`、`index/index.html`、`article/list.html`、`article/detail.html`，
后台「站点设置」就能选它。缺必备模板的主题不会被激活。

## 演示数据

导入 `schema.sql` 后站点不是空的——里面有一套「星澜智能」示例站（3 栏目 /
6 文章 / 3 产品分类 / 6 产品 / 2 单页），虚构企业，与任何真实厂商无关。
它存在的唯一理由，是让你第一次进后台时就能看见完整的站点形态，
而不是对着空列表猜每个字段填出来长什么样。

上线前逐条替换，或执行 `schema.sql` 头部注释里的清理语句一次性清空。

> 建表与种子都是幂等的（`IF NOT EXISTS` + `ON DUPLICATE` / `INSERT IGNORE`），
> 同一文件重复导入零报错。但**已有数据的站点不要拿它刷新**——
> `ON DUPLICATE` 会把你的文章、产品与设置覆盖回示例值。
> 管理员账号用 `INSERT IGNORE`，重复导入不会重置你改过的密码。

## 关于中英双语

数据层已经预留：`articles` / `pages` / `categories` / `settings` 都带 `*_en` 列，
留空时前台自动回退中文。但**内置的 enterprise 主题没有接这套字段**，
语言切换的前端实现在官网主题里，未随本仓库发布。

也就是说：字段是通的，界面是缺的。要做双语站，需要自己写主题侧的切换逻辑。

## 安全清单

- [x] 密码 `password_hash` 存储
- [x] 富文本服务端白名单过滤（`app/common/HtmlFilter.php`）
- [x] 上传类型白名单 + 5MB 大小限制
- [x] 后台路由统一 Auth 中间件
- [x] 登录失败锁定（`service/LoginGuard.php`，账号 + IP 双维度窗口计数）
- [x] `public/` 为唯一 Web 根，`runtime/` 天然不可达
- [x] 数据库凭据只走 `.env`，配置文件里无默认值
- [x] slug 已有值时绝不被覆盖
- [ ] 上线后按 `docs/部署指南.md`「上线后必做清单」逐项核对
      （改 admin 密码、填站点网址、关 `APP_DEBUG`）

**关于后台入口**：本项目不把后台路径当作安全手段。`/admin` 是常规路径，
真正的防线是密码强度、登录失败限制与 `password_hash`。
把路径改成 `/whatever` 只能挡住扫描器，挡不住有针对性的攻击——
如果你确实需要多一层，改 `config/app.php` 的 `app_map` 即可，
代码里对后台的判定同时接受 `admin` 与别名。

## 开源协议

InsiteCMS 本体采用 **MIT 协议**（见 [LICENSE.txt](LICENSE.txt)）——可自由使用、
修改、分发，包括商业用途与闭源二次开发，仅需保留版权与许可声明。
`LICENSE.txt` 为中英双语：先是中文说明与逐段参考译文，后附 MIT 英文法定原文，
中文仅供理解，如有歧义以英文原文为准。

底层框架 ThinkPHP 8 为上海顶想信息科技有限公司所有，采用 **Apache-2.0 协议**，
随 `vendor/` 目录分发并保留其原始许可声明。

官网页脚默认展示「Powered by InsiteCMS v1.0.0 | MIT」，点击 MIT 即可查看本仓库的
`LICENSE.txt`。站长可在后台「站点设置 → 页脚署名」改文案或关闭；
关闭后仍保留一句最小版权声明——MIT 要求保留版权声明。

版本号、协议与仓库地址统一维护在 `config/version.php`，改一处即可。

## 部署文档

完整步骤、伪静态规则（Apache / Nginx）、站点网址配置与上线核对清单见
**[docs/部署指南.md](docs/部署指南.md)**。
