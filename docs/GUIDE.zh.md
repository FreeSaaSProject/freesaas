# FreeSaaS — 系统指南

面向人类读者的文档：项目是什么、代码如何组织、如何使用，以及如何添加模块。

**语言：** 英文（标准版）：[`GUIDE.md`](GUIDE.md)。俄文：[`GUIDE.ru.md`](GUIDE.ru.md)。中文：本文件。

AI 智能体请参阅仓库根目录的 [`AGENTS.md`](../AGENTS.md)。智能体原生就绪度审计及平台/模块要求：[`agent-native-audit.md`](agent-native-audit.md)。操作运维手册：[`agents/`](agents/)。

---

## 它是什么

**FreeSaaS** 是一个模块化的 PHP CRM / 操作员界面，由可启用的产品模块构成。

硬性规则：

- 运行时只访问 **`base_*`** 表。
- 功能位于 `modules/<id>/` 下的**模块**中，并带有 `module.json` 清单。

模块清单：[`MODULES.md`](MODULES.md)。表的归属：[`TABLE_MAP.md`](TABLE_MAP.md)。

---

## 快速开始

1. 复制 `cfg/config.example.ini` → `cfg/config.ini`（本地安装通常已有该文件）。
2. 如有需要，复制 `modules/<id>/config.example.ini` → `cfg/modules/<id>.ini`（audio/calendar/ledger 等；密钥不要提交到 git）。
3. 将虚拟主机的 docroot 指向本项目根目录。
4. **自主 bootstrap**（迁移 + 首个超级管理员 + `agent_token`）：

```bash
# CLI
php bin/freesaas.php bootstrap --login=admin --password='…' --agent-token='…' --format=json

# Shared hosting (no SSH) — POST /agent/bootstrap, see agents/install.md
```

或分步执行：`php bin/freesaas.php migrate run` / 界面 `/db`，然后手动创建用户。

5. 在 `/login` 登录。后续运维：CLI 或 `/agent/*`（[`agents/remote-api.md`](agents/remote-api.md)）。

启用/停用模块：界面 `/modules` → **Activate**，CLI `module activate` / `module enable`，或 `cfg/config.ini` 中的 `[modules]`（显式写 `=1`；缺省 = 关闭）。

---

## 仓库结构

```
freesaas/
├── index.php              # Front controller (admin) → Router::dispatch()
├── site.php               # Front controller (storefront / 站点) → AppRuntime
├── .htaccess              # Rewrite to index.php; block app/cfg/bin/docs
├── VERSION                # core 版本的派生副本（由 module bump 同步）
├── modules-catalog.json   # UpdateEngine 模块目录（build-modules-catalog.php）
├── Dockerfile             # + docker-compose.yml, docker/
├── cfg/
│   ├── config.ini         # Platform: connect/app/salts/modules (not in git)
│   ├── config.example.ini
│   └── modules/           # Live module ini (*.ini gitignored); examples in modules/<id>/config.example.ini
├── app/                   # Platform core (not a module)
│   ├── bootstrap.php      # Load services + ModuleManager
│   ├── AppRuntime.php     # Runtime role: admin | storefront; public/admin host via EventBus
│   ├── Config.php         # INI config, enable/disable modules
│   ├── Database.php       # PDO, tableExists / columnExists
│   ├── Auth.php           # Session, permissions, status capabilities
│   ├── Csrf.php           # Central CSRF enforcement in Router
│   ├── I18n.php           # UI localization (t / tn / number / catalogs / locale)
│   ├── AppLog.php         # Structured JSON log (log/app.log)
│   ├── Router.php         # Routes from ModuleManager
│   ├── View.php           # Render views + layout
│   ├── Assets.php         # Page-scoped module CSS/JS
│   ├── NavContext.php     # Automatic return-with-filters (ret=)
│   ├── EventBus.php       # Cross-module hooks
│   ├── ModuleManager.php  # Discovery, deps, menu, registry
│   ├── ModuleCatalog.php  # Module catalog (categories, maturity, tags)
│   ├── SchemaMigrator.php # DDL migrations modules/*/migrations
│   ├── DataMigrator.php   # Optional one-shot data migrators from manifests
│   ├── Cron.php           # Scheduled background job registry (/cron/tick)
│   ├── LongJob.php        # Heavy step-by-step jobs (start/tick/cancel)
│   ├── Health.php         # Liveness/readiness/health checks
│   ├── AgentOps.php       # + AgentHttp, AgentAuth — /agent/* and JSON responses
│   ├── UpdateEngine.php   # + app/Update/* — self-update for core/modules/themes
│   ├── DbTools.php        # + app/Db/* — DB dump, restore, maintenance
│   ├── ListQuery.php      # List pagination and column sort
│   ├── BulkActions.php    # Row selection and group operations
│   ├── EntityDelete.php   # Delete button on edit screens
│   ├── helpers.php        # e(), t(), redirect(), safe_html(), …
│   └── lang/              # Shared UI strings (ru/en/zh)
├── bin/
│   ├── freesaas.php       # Agent/ops CLI（平台命令；模块命令由 bootstrap 注册）
│   ├── smoke.php          # Fast CI smoke
│   ├── build-modules-catalog.php    # Generate modules-catalog.json
│   ├── build-release-artifacts.sh   # Release zips + manifest for UpdateEngine
│   ├── check-*.php        # CI guards (i18n, routes, agent-coverage, docs-modules, csrf, safe-html, …)
│   ├── schema-migrate.php # Compat: DDL migrations
│   └── data-migrate.php   # Compat: data migrators
├── modules/               # Platform & product modules (see docs/MODULES.md)
│   ├── core/              # Platform: auth, users, news, settings, modules UI…
│   ├── <id>/              # Product modules (crm, booking, ledger, sites, ai_employees, …)
│   └── <id>/assets/       # Module CSS/JS (page-scoped via Assets)
├── themes/                # Storefront themes (site.php)
├── workers/               # Edge workers (whisper, video, audioloader, timetrack_cursor, …)
├── assets/css|js          # Core chrome (core.css / core.js)
├── .agents/skills/        # Portable Agent Skills
├── docs/                  # Documentation and runbooks (docs/agents/)
└── var/                   # Runtime data: sessions, cache, setup.key (not in git)
```

---

## 请求流程

```
Browser → .htaccess → index.php
  → app/bootstrap.php
       Config::load
       Auth::startSession
       I18n::bootFromRequest()
       ModuleManager::discover()      # reads modules/*/module.json
       ModuleManager::bootEnabled()   # require bootstrap.php of enabled modules (requires order)
       syncRegistry() into base_modules  # if table exists
  → Router::dispatch()
       path + method → route
       auth / permission
       handler() → pages/*.php → View::render()
```

重要细节：

- 路径 `/modules` 会被强制交给 `index.php`（否则 Apache 会直接提供 `modules/` 目录并返回 403）。若磁盘上有 `catalog/*.json` 分片，路径 `/catalog` 同样交给前端控制器；这些 JSON 文件仍按静态文件提供。
- 禁止直接访问 `app/`、`cfg/`、`bin/`、`docs/`。
- 带 `{id}` 的路由通过正则匹配；多个路由同时匹配时，较长的模式优先。

---

## 核心（`app/`）

| 类 | 作用 |
|-------|------|
| **Config** | 主配置 `cfg/config.ini`（平台）+ 合并 `cfg/modules/*.ini`。`moduleEnabled` / `setModuleEnabled`。产品级 `Config::set('calendar',…)` 会写入 `cfg/modules/calendar.ini`。`core` 始终开启。`[modules]` 中没有对应键的模块 = **关闭**。 |
| **Database** | 单一 PDO（utf8mb4）。对 `tableExists` / `columnExists` 做缓存。 |
| **Auth** | 会话 `freesaas`。权限来自 `base_users.status`（反序列化）+ 来自 `base_admin_statuses` 的角色标志（`capability`）。超级管理员绕过检查。 |
| **ModuleManager** | 发现模块、semver 依赖、启动、路由、菜单、同步到 `base_modules`、模块界面状态。 |
| **Router** | 调度器。`public`、`permission`、`methods`、`handler`。 |
| **View** | `modules/<module>/views/<name>.php` + 来自 `modules/core/views/` 的布局。 |
| **ListQuery** | 列表/CRUD 共用的分页（`page`）和列排序（`sort`/`dir`）。SQL 白名单，HTML 分页器 + `sortTh`。 |
| **BulkActions** | 行复选框和批量操作。在模块 `bootstrap` 中注册操作；界面辅助函数；通过 `core.bulk.check_item` 做依赖检查。 |
| **I18n** | 界面语言 `ru`/`en`/`zh`：目录 `app/lang/` + `modules/*/lang/`，`t()`/`te()`/`tj()`/`tn()`，`I18n::number()` / `I18n::money()`，cookie/会话/`base_users.locale`，切换器 `/locale`。 |
| **EventBus** | `on` / `emit`：监听器链修改 payload 并将其返回。 |
| **SchemaMigrator** | 按文件名顺序执行 `migrations/*.php`；账本为 `base_schema_migrations`。 |
| **DataMigrator** | `module.json` 中列出的 `migrators/*.php` 文件（一次性替换/种子数据；不属于常规运行时）。 |
| **Cron** / **LongJob** | 定时后台任务注册表（`/cron/tick`、`Cron::register`）和重型分步任务（`LongJob::register`、start/tick/cancel）。 |
| **NavContext** / **Assets** / **Csrf** | 自动携带筛选条件返回（`ret=`）、按页加载模块 CSS/JS、在 `Router` 中集中强制 CSRF 校验。平台 CSRF 例外仅限 `/agent/*`、`/cron/tick|status`、`/.well-known/*`；产品机器路由设置 `csrf => false`。公开白名单：`bin/public-routes.php` 加上 `modules/<id>/public-routes.php`。 |
| **UpdateEngine** / **DbTools** | 核心/模块/主题自更新（`app/Update/*`）与数据库备份/恢复/维护中心（`app/Db/*`）。 |

辅助函数（`helpers.php`）：转义（`e`、`e_nl`、`safe_html`、`comment_html`），界面翻译（`t`、`te`、`tj`），`redirect`、`request_path`、`base_path`，信息流界面辅助函数（`deadline_chip`、`status_pill`、`status_comment_parts`）。

### 界面本地化

- 界面字符串通过 `t('module.key')`（HTML 属性/文本用 `te()`，`confirm()` 用 `tj()`）。
- 目录：`app/lang/{locale}.php` 和 `modules/<id>/lang/{locale}.php`（扁平的键 → 字符串数组）。
- 语言选择：会话 → cookie `freesaas.locale` → `base_users.locale`（登录时）→ ini 中的 `app.locale`（默认 `ru`）。
- 切换器位于顶栏 / 登录页 → `GET /locale?lang=en&return=…`。
- 用户生成的内容（新闻、评论、客户）以及数据库中的状态 `NAME` 值**不会**被翻译。
- 新增语言：添加 `app/lang/{code}.php` 和 `modules/*/lang/{code}.php`；支持的语言列表从磁盘自动发现（ini 中可选 `app.locales`）。检查：`php bin/freesaas.php locale validate --locale={code}`。

---

## 模块

### 模块结构

```
modules/<id>/
├── module.json       # manifest (required)
├── bootstrap.php     # routes, EventBus::on, require lib/
├── lang/             # ru.php + en.php + zh.php — UI chrome（必需）
├── pages/            # HTTP handlers (one file per screen/action)
├── views/            # templates for View::render(..., module: <id>)
├── lib/              # *Repository.php and other logic
├── migrations/       # schema: return function(PDO $pdo): void
└── migrators/        # data: return function(PDO $pdo, array $spec)
```

并非每个模块都有 `pages/`（例如 `comments` 仅通过钩子扩展其他界面）。只要模块有界面字符串（菜单、权限、小部件、提示消息），就必须提供 `lang/ru.php`、`lang/en.php` 和 `lang/zh.php`。平台语言为 `ru` / `en` / `zh`；若缺少 `zh.php`，该模块界面会回退到俄语（`check-i18n` 会列出 fallback）——新模块仍应从第一天起提供 `zh.php`。

### `module.json` 字段

| 字段 | 含义 |
|-------|---------|
| `id`, `name`, `version` | 标识；版本用于依赖判断（`>=0.3.0`、`^1.0`、`~1.2`） |
| `type` | `platform`（core）或 `product` |
| `description` | i18n 键 `{id}.module.description`（ru+en+zh 简短介绍）；JSON 中不写英文正文 |
| `catalog` | 目录界面/智能体：`{ categories[], maturity, tags[], screenshots[] }` — 多对多分类（白名单 `ModuleCatalog`）；`maturity`：`alpha`\|`beta`\|`release`（目前多为 `beta`）；截图位于 `assets/catalog/` 下 |
| `icon` | 目录图标：`{ kind: brand\|glyph, wordmark, file, mark?, source?, brands[]? }` — 文件位于 `assets/catalog/`（`svg`\|`png`\|`webp`）；`mark` 为方形图标（卡片、菜单、中心页），`wordmark: true` 时 `file` 为展示用的横向标志；品牌文件保持官方图形，各模块的图标不得重复 |
| `menu[].glyph` | 菜单项的单色图标：`modules/core/assets/vendor/phosphor/icons.svg` 中的 Phosphor 名称（含义相同则名称相同；同一分组内不重复）。`menu[].icon` 的 emoji 作为后备。菜单分组显示拥有 `<id>.menu.group` 的模块图标；共享分组设置 `icon.menu_groups` = `{ "<分组键>": "assets/catalog/group.svg" }`。若某品牌模块在使用其他图标的分组中只有一个菜单项，则用品牌标志代替该图标 |
| `requires` / `optionalRequires` | 对其他模块的依赖 |
| `provides` | 能力声明（用于目录/智能体；运行时暂不使用） |
| `permissions` | `{ id, label }` — `label` = i18n 键（`myid.perm.view`），而不是现成文本 |
| `routes.pages` | 路径列表（实际注册在 `bootstrap.php` 中） |
| `menu` | 侧栏项：`group`、`num`、`path`、`title` — `group`/`title` 同样是 i18n 键 |
| `tables` | 独占拥有的 `base_*` 表（卸载时导出→DROP）。不要列出模块仅使用/`ALTER` 的外部表 |
| `runtime` | 可选：`admin`\|`storefront`\|`both`（`AppRuntime` 运行角色） |
| `agent.ops` / `setup.steps` | 面向智能体的产品 JSON 操作以及 `/modules/{id}/activate` 的初始化步骤 |
| `uninstall.strategy` | 可选：`leave_tables` 会拒绝在 `module uninstall --confirm` 时 DROP 表 |
| `migrators` | 数据迁移器规格 |
| `hooks.subscribe` / `hooks.publish` | EventBus 事件文档 |

### 启用与依赖

- 通过 `/modules` 或 `cfg/config.ini` → `[modules] id=1|0` 启用。
- **启用**时，先运行该模块的 schema 迁移，然后再写入开关标志。
- 如果有其他已启用模块依赖某模块，则不能停用该模块。
- `core` 不能被停用。
- 如果硬依赖不满足，模块不会启动（日志/界面中显示 `_block_reason`）。

### 当前模块（示例）

| 模块 | 作用 |
|--------|------|
| **core** | 登录、首页、用户、状态、设置、模块界面、迁移 |
| **news** | 员工动态、工单、消息、状态、点赞；可关闭 |
| **comments** | 新闻卡片上的评论树；点赞；prepare_add / 表单钩子 |
| **contracts** | 合同列表、评论表单中的报价、评论操作、小部件/通知 |
| **clients** | 客户库（`base_clients`）和客户状态（`base_client_statuses`） |
| **rates** / **procents** / **payments** | 薪酬：费率、计提、结算 |
| **vacations** | 休假登记（工资菜单中，与费率和付款同组） |
| **ledger** | 账户、流水类型、DPS、转账、对账 |
| **funds** | 基金及基金流水（CAPUSE/REFUND）；依赖 ledger |
| **finance** | 财务报表（现金流 / 损益 / 不含通胀和摊销的资产负债表） |
| **liquid_assets** | 流动资产 + T-Invest（投资组合快照）；依赖 ledger；软依赖 funds；可停用 |

完整清单：[`MODULES.md`](MODULES.md) 和 [`TABLE_MAP.md`](TABLE_MAP.md)。

---

## 模式：页面 → 视图 → 仓库

典型界面（以 contracts 为例）：

1. **`bootstrap.php`** 注册路由 → `require pages/list.php`。
2. **`pages/list.php`** 读取 GET/POST，调用 `*Repository`，然后 `View::render('list', $data, 'layout', 'contracts')`。
3. **`views/list.php`** — HTML（变量来自 `extract`）。
4. **`lib/ContractsRepository.php`** — 仅针对 `base_*` 的 SQL。

面包屑（布局中的系统外观）：

1. 在**页面**中，从模块向内构建完整路径，并用 `Breadcrumbs::withHome(...)` 包裹 — 首页（`/`）始终排在第一位。列表根节点：`['label' => t('myid.menu.list'), 'current' => true]`。
2. 传给 `View::render(..., ['breadcrumbs' => $trail, 'breadcrumbs_aria' => t('…')])`。布局会在每个页面的 `<main>` **顶部**绘制它们。
3. **不要**在视图中调用 `Breadcrumbs::render` — 会造成重复。如果省略 `breadcrumbs`，布局会自行构建 `Home / menu item / title`。
4. **列表根节点自动加链接：** 在精确的菜单路径上，如果查询中带有筛选/分页/排序，则末级面包屑会变成指向干净列表 URL 的链接（模块无需选择加入）。建议让默认界面使用不带查询参数的 URL。
5. 局部模板：`modules/core/views/_breadcrumbs.php`。
6. **带筛选条件返回（`NavContext`）— 自动完成**；模块无需接线：
   - `View::render` 会让 HTML 经过 `NavContext::enrichContent`：指向其他路径的出站链接会带上 `ret=`（带筛选条件的当前 URL）；与 `ret` 路径一致的单纯取消/向上链接会变成完整的 `ret`；表单会获得隐藏的 `ret`。
   - `redirect()` 调用 `NavContext::redirectUrl`（与 `ret` 路径相同 → 返回到筛选状态；否则保留 `ret`）。
   - 布局中的面包屑 / `[Return]`：`up()` 和返回按钮。
   - `core.js` 为动态链接和提交镜像了同样的逻辑。
   - 退出机制：在 `<a>` / `<form>` 上加 `data-nav-no-ret`。显式辅助函数（`withReturn`、`hiddenField` 等）保留给极少数边缘情况（例如自定义 JS 中的 `window.location =`）。

权限：

- 路由 `permission` → `Auth::can('module.perm')`。
- 角色业务标志 → 来自 `base_admin_statuses` 的 `Auth::capability('CONTROL_ACCESS')` 等。

URL 参数：用 `Router::param('id')` 获取模式中的 `{id}`。

---

## EventBus（无需修改其他模块即可扩展）

模式：一个模块 **emit**，其他模块 **on** 并返回修改后的 payload。

示例事件：

| 事件 | 触发方 | 用途 |
|-------|-----------|-----|
| `core.dashboard.catalog` | home / dashboard | 桌面小部件目录 |
| `core.dashboard.widgets` | home | 首页小部件 |
| `core.notices.collect` | layout | 铃铛 / 通知 |
| `core.layout.gate` | layout | 拦截外观：`blocked` + `html`，插槽 `chrome`（侧栏）和 `floating`（FAB），`page_context_json`，额外的 `js_i18n`（core 中不含产品代码） |
| `core.news_item.handle_post` | news_item | POST 操作（点赞、评论…） |
| `core.news_item.section` | news_item | 卡片下方的 HTML 区块 |
| `core.news_item.meta` | news_item | 标题中的元信息/计数器 |
| `comments.prepare_add` | comments | 插入前丰富文本/extra |
| `comments.form.offer_fields` | comments form | 报价字段（contracts） |
| `comments.form.ticket_controls` | comments form | 状态/负责人/OL（core） |
| `comments.render_actions` | comments view | 评论上的按钮（contracts） |
| `core.auth.after_login` | Auth | 成功登录之后 |
| `core.auth.before_logout` | Auth | 清除会话之前（`user_id`） |
| `core.bulk.check_item` | BulkActions | 批量操作中每个 id 处理之前：`blocked` / `reason` |
| `core.settings.sections` | settings | `/settings` 上的模块 HTML 区块（平台级；产品设置位于 `/<module>/settings`） |
| `core.settings.save` | settings | 保存模块在 `/settings` 上添加的字段 |
| `core.menu.items` | layout | 构建后修改侧栏项（`items[]`）；例如助手的人设名称 |
| `audio.settings.sections` | audio settings | `/audio/settings` 上的 HTML 区块（例如 `audio_reports`） |
| `audio.settings.save` | audio settings | 保存 `/audio/settings` 上的各区块 |

监听器在模块的 `bootstrap.php` 中注册。顺序 = 模块启动顺序（先满足硬依赖 `requires`，再按模块 id）。

---

## 批量操作（BulkActions）

平台服务 [`app/BulkActions.php`](../app/BulkActions.php) — 列表表格中的复选框以及对所选 id 的操作。

### 注册（在模块的 `bootstrap.php` 中）

```php
BulkActions::register('units', 'delete', [
    'label' => 'core.bulk.delete',          // i18n key
    'permission' => 'units.delete',         // dedicated delete permission (not .edit)
    'confirm' => 'core.bulk.confirm_delete',
    'fields' => [ /* optional: select/input when the action is chosen */ ],
    'run' => static function (array $ids, array $params): array {
        return ['done' => UnitsRepository::deleteByIds($ids), 'skipped' => []];
    },
]);
```

`list_id` 与 `ListQuery` 一致（`units`、`procedures`、`procedure_types` 等）。只有当 `permission` / `capability` 通过时，该操作才可见。

### 界面上的操作行

规范：**`page-actions`**（保存 / 取消 / 其他 CTA 位于同一个 flex 行）。

### 编辑界面上的删除（`EntityDelete`）

[`app/EntityDelete.php`](../app/EntityDelete.php) — 编辑页上的删除按钮，使用与列表相同的 `list_id`/`delete` 执行器和 `core.bulk.check_item`。将标记放在编辑 `</form>` **之后**（独立的 POST，不嵌套表单）。`assets/js/core.js` 会把按钮移到表单最后一个 `.page-actions`（右侧）；如果删除被阻止（`core.bulk.check_item`），按钮会 `disabled`，原因会作为一个段落显示在该行下方。

```php
// page (before save):
if (!$isNew && EntityDelete::tryHandle('units', $id, '/units', [
    'stay_path' => '/units/' . $id . '/edit',
])) {
    return;
}
// view:
<form method="post" class="form-grid">
  …
  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
    <a class="btn-secondary" href="/units"><?= te('core.common.cancel') ?></a>
  </div>
</form>
<?php if (!$isNew): ?>
<?= EntityDelete::form('units', $id) ?>
<?php endif; ?>
```

JSON/智能体删除还额外受 `app.agent_allow_delete` 控制（界面：**/settings → Agent**；默认关闭）。拥有 `*.delete` 权限的员工界面不依赖该标志。

### 列表视图中的界面

```php
$actionUrl = ListQuery::url($path, $filters, []);
<?= BulkActions::beginForm('units', $actionUrl) ?>
<?= BulkActions::bar('units') ?>
<table class="data">
  <thead><tr><?= BulkActions::th('units') ?>…</tr></thead>
  <tbody>
    <tr><?= BulkActions::td('units', (int)$row['id']) ?>…</tr>
  </tbody>
</table>
<?= BulkActions::endForm('units') ?>
```

在页面中：POST 时调用 `BulkActions::tryHandle('units', '/units', $filters)`，然后在视图中使用 `$bulkFlash = BulkActions::consumeFlash()` 和 `BulkActions::flashHtml($bulkFlash)`。列表路由必须接受 `POST`。

### 依赖检查

在处理每个 id 之前，`BulkActions` 会 emit `core.bulk.check_item`（`list_id`、`action`、`id`、`params`、`blocked`、`reason`）。其他模块设置 `blocked=true` 和原因 — 该 id 会进入跳过列表，且不会调用删除。示例：当存在商品时，catalog 会阻止删除单位/供应商/服务类型；当存在服务记录时，procedures 会阻止删除客户。

共用界面字符串：`app/lang/` 中的 `core.bulk.*`。全选只覆盖当前页。点击复选框所在单元格（不仅是 input）会切换该行；Shift+点击会从上一个复选框开始选中或清除一个范围；被选中的行会高亮（`is-bulk-selected`）。

---

## 迁移

### Schema（`migrations/NNN_name.php`）

```php
<?php
declare(strict_types=1);

return static function (PDO $pdo): void {
    $pdo->exec('CREATE TABLE IF NOT EXISTS base_example (...)');
};
```

- 文件名 = 迁移 id；按字典序排序。
- 只应用一次；记录在 `base_schema_migrations` 中。
- CLI：`php bin/freesaas.php migrate run`，或界面 `/db` / 模块接入时。

### 数据（`migrators/<id>.php`）

在 `module.json` → `migrators` 中声明的可选一次性导入/替换。常规运行时（pages、lib、views、EventBus）只使用 `base_*`。

---

## 认证与权限

1. **路由**：`Auth::can('module.perm')` — 来自个人权限数据块；超级管理员始终通过。
2. **菜单**：`Auth::canSeeInMenu('module.perm')` — 同样的个人资料复选框，**包括超级管理员**（取消勾选会隐藏侧栏项；URL 仍可能打开）。
3. **角色**：`base_admin_statuses` 中的标志列 → `Auth::capability('FLAG')`。
4. 布局页脚：如果带命名空间的权限从未保存过 — 提示配置个人资料；如果超级管理员打开了个人复选框已取消勾选的界面 — 提醒其绕过机制。

密码：新写入使用 `password_hash`（argon2id/bcrypt）；旧的 `sha1(md5(plain . salts.site))` 仍可验证，并在成功登录时重新哈希。不要轮换 `salts.site`。锁定：`retries` + `locked_until`（5/15 分钟）。无需机器人的登录链接：`php bin/freesaas.php user login-link <login>` 或员工卡片上的按钮。

会话：文件位于 `var/sessions/<host>/`（而不是 `/tmp`）。`Auth::check()` 会重新校验 `enabled` / `auth_epoch` / 权限（节流约 60 秒；POST 和 capability 路由上始终校验）。密码/角色/enabled 的变更会提升 `auth_epoch`（其他会话失效）。空闲：`session_idle_minutes`（默认 120）仅在未勾选“记住我”时生效；勾选记住后适用 `session_remember_days`（滑动 cookie，包括 `session_regenerate_id` 之后）。不要在两个安装之间共用一个 `session_cookie_domain=.example.com` — cookie 名称会冲突，登录会互相踢出；请使用不同的 `session_name`。CSRF 令牌每个会话一个（登录时轮换）；定期的 `session_regenerate_id` 不会改变 CSRF — 同一表单在多个标签页中仍然正常。“全部登出”：员工卡片上的界面或 `php bin/freesaas.php user logout-all <login>`。

---

## 界面 / 前端

- 布局：`modules/core/views/layout.php`（登录用 `layout_auth.php`）。
- 核心：`assets/css/core.css`、`assets/js/core.js`（始终包含在布局中）。
- 模块：`modules/<id>/assets/{css,js}/` — 在 `bootstrap.php` 中通过 `Assets::register('myid', ['css' => ['x.css'], 'js' => ['y.js']])` 注册。`View::render(..., 'myid')` 会将该模块加入队列；嵌入其他界面时使用 `Assets::need('other')`。布局通过 `Assets::cssTags()` / `Assets::jsTags()` 输出标签。
- 模块静态文件直接提供（`.htaccess` 对 `/modules/*/assets/*.{css,js,…}` 设有例外）；`/modules` 的其余部分交给前端控制器。已有的 `catalog/*.json` 分片直接提供；`/catalog` 与 `/catalog/{id}` 交给前端控制器。
- 菜单：来自 `module.json` 的项 → `ModuleManager::menuItems()` / `menuGrouped()`。侧栏**分组**顺序 — 在所属模块的 bootstrap 中使用 `ModuleManager::registerMenuGroup('myid.menu.group', N)`（不要写在 `app/ModuleManager.php` 中）。共享的 `core.menu.group.*` — 仅限 `modules/core/bootstrap.php`。产品模块可用 `ModuleManager::registerMenuGroupHome` 设置分区入口，无需重新注册该分组。未知键 → 权重 `1000`。
- 员工编辑：core 会 emit `core.user_edit.sections` / `save` / `profile`；产品字段只能来自模块 bootstrap。
- 员工列表：`core.users.list` — `items` + `extra_columns`（`[{key,label}]`）；模块丰富行数据（例如 `bots` → 来自 `base_bot_links` 的聊天 id）。
- 客户：`clients.edit.sections` / `save` / `clients.view.profile` / `clients.list` — 同样的模式，`base_clients` 中没有即时通讯列。
- 角色标志（`base_admin_statuses`）：在 bootstrap 中使用 `StatusesRepository::registerFieldGroup`；core 只保留 `when=always` 的分组。
- 模块配置：`modules/<id>/config.example.ini` → `cfg/modules/<id>.ini`；不要在 `config.example.ini` 中添加产品段。

---

## 如何添加新模块

简要清单：

1. 创建 `modules/myfeature/`。
2. 编写 `module.json`（`id`、`version`、`requires: { "core": ">=0.3.0" }`、权限、菜单、表、钩子）。字段 `name`、`menu[].title|group`、`permissions[].label` 是**翻译键**，而不是单一语言的字符串。
3. 添加 `lang/ru.php`、`lang/en.php` 和 `lang/zh.php`，包含模块的全部界面字符串；在 views/pages 中只使用 `t()` / `te()` / `tj()`。
4. 添加 `bootstrap.php`：`require` 仓库类，按需使用 `Assets::register` / `registerMenuGroup` / `StatusesRepository::registerFieldGroup` / `core.user_edit.*`，`ModuleManager::registerRoute(...)`，`EventBus::on(...)`。
5. 按需添加：`pages/`、`views/`、`lib/`、`migrations/`、`assets/{css,js}/`、`config.example.ini`。
6. 通过界面 `/modules/{id}/activate` 或 `module activate` 激活（启用时执行迁移）。如存在 config.example，则将其复制到 `cfg/modules/`。填写 `description` + `catalog` + `{id}.module.summary` + `setup.steps`（ru/en/zh）。
7. 运行时和新表 — 只使用 `base_*`；表的归属写在 `module.json` → `tables` 中。
8. 要接入现有界面 — 订阅钩子；除非必要，不要修改其他模块的页面。

带一个界面的最小 `bootstrap.php`：

```php
<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/MyRepository.php';

ModuleManager::registerMenuGroup('myfeature.menu.group', 45);

ModuleManager::registerRoute('/myfeature', [
    'module' => 'myfeature',
    'methods' => ['GET'],
    'permission' => 'myfeature.view',
    'handler' => static function (): void {
        require base_path('modules/myfeature/pages/index.php');
    },
]);
```

在页面中：

```php
View::render('index', ['title' => 'My feature', /* ... */], 'layout', 'myfeature');
```

---

## CLI

面向智能体和运维的标准协议 — [`bin/freesaas.php`](../bin/freesaas.php)（文本或 `--format=json`）。退出码：`0` 成功，`1` 失败，`2` 用法错误。平台命令留在该文件中。模块命令（`bots`、`sites`、`backups`、`news habits-reminders` 等）由已启用模块的 bootstrap 注册，仅在模块开启时出现在 `help` 中。`agent catalog` / `agent GET|POST /agent/…` 调用与 HTTP 相同的 Surface A 处理程序。

| 命令 | 作用 |
|---------|--------|
| `php bin/freesaas.php system status` | PHP/数据库/配置、语言、模块数量 |
| `php bin/freesaas.php bootstrap --login=… --password=…` | 首个管理员 + 迁移 + `agent_token`（见 [`agents/install.md`](agents/install.md)） |
| `php bin/freesaas.php module list [--q=] [--category=] [--tag=] [--status=] [--maturity=]` | 模块目录（双语名称/描述，支持筛选）；`available[]` — 尚未在磁盘上的模块 |
| `php bin/freesaas.php module install <id>` | 从更新仓库下载模块（磁盘上没有的）；然后执行 `module activate` |
| `php bin/freesaas.php module activate <id> …` | 快照 / 应用：启用、授权、setup.steps（界面对应 `/modules/{id}/activate`） |
| `php bin/freesaas.php module pin-effective` | 升级：缺省 → `=1`，然后 `app.modules_absent_off=1`（之后新增的缺省项保持关闭） |
| `php bin/freesaas.php module recover-from-example` | 如果当前关闭，可选地启用 `config.example.ini` 中为 `=1` 的 id（新 example 为 `core`、`updates`、`advisor`） |
| `php bin/freesaas.php module uninstall <id> --confirm` | 备份自有表 → DROP → 清除账本 → 停用（`leave_tables` 会被拒绝） |
| `php bin/freesaas.php module enable <id> [--accept-risk]` | 启用；alpha/beta 需要 `--accept-risk` |
| `php bin/freesaas.php module inspect <id>` | 清单 + 路由 + `agent_ops` / 钩子 / bulk / soft_deps / capabilities |
| `php bin/freesaas.php module enable\|disable <id>` | 开/关（启用时会运行 schema 迁移） |
| `php bin/freesaas.php module validate [id]` | 结构 + 软依赖诚实性检查（`isEnabled` / 外部页面） |
| `php bin/freesaas.php migrate status\|run [--module=id]` | Schema 迁移状态与执行 |
| `php bin/freesaas.php locale list\|validate [--locale=xx]` | 支持的语言（`app/lang` 自动发现）和目录一致性 |
| `php bin/freesaas.php health [--module=id]` | 存活/就绪/健康检查 |
| `php bin/freesaas.php i18n check` | 与 locale validate 相同 + 已用键扫描 |
| `php bin/freesaas.php update status\|check\|apply [--target=…]` | 核心/模块自更新（[`agents/update.md`](agents/update.md)） |
| `php bin/freesaas.php agent catalog` | 与 `GET /agent` 相同的运行时目录 |
| `php bin/freesaas.php agent GET\|POST /agent/…` | 调用已注册的模块 Surface A 操作 |
| `php bin/smoke.php` | 快速 CI：system + locale + unit + validate + health |
| `php bin/unit.php` | 平台单元测试（`tests/*.php`） |
| `php bin/schema-migrate.php` | 兼容：为所有已启用模块执行 DDL |
| `php bin/data-migrate.php` | 来自清单的数据迁移器 |

轻量封装：`bin/health.php`、`bin/module-validate.php`、`bin/check-i18n.php`。

HTTP（同样的 `Health::run` / `AgentOps`）：

- `GET /health` — 公开的精简 JSON（`status`、`liveness`、`readiness`、`summary`）
- `GET /health/detail` — 完整检查列表（需要 `core.modules`）；`?module=id`
- **`/agent/*`** — 面向共享主机上智能体的完整运维 API（令牌 `app.agent_token`，请求头 `X-FreeSaaS-Agent-Token`；始终必需）。首次 HTTP 启动：预先设置令牌**或** `var/setup.key`，然后 `POST /agent/bootstrap` — 不支持匿名的全新 bootstrap（[`agents/install.md`](agents/install.md)）。目录：`GET /agent`。自更新：[`agents/update.md`](agents/update.md)。参见 [`agents/remote-api.md`](agents/remote-api.md)。

健康检查：平台检查（数据库、账本、配置、被阻止的模块、agent_token）+ 对 `module.json` 中 `tables[]` 的自动检查 + 模块的 `Health::register`（例如 `asr.worker_token`）。模块在 `bootstrap.php` 中注册检查。

语言：列表来自 `app/lang/*.php`；ini 中可选 `app.locales`。卸载仍然等同于停用（表会保留），除非使用 `module uninstall --confirm` — 参见 [`agent-native-audit.md`](agent-native-audit.md)。智能体运维手册：[`agents/`](agents/)。

---

## 接下来在代码中看哪里

- 核心路由注册：`modules/core/bootstrap.php`
- 新闻卡片扩展：`modules/comments/bootstrap.php` + `modules/news/pages/news_item.php`
- 以 contracts 作为产品模块示例：`modules/contracts/`
- 模块目录：`modules/core/pages/modules.php` + 详情 `/modules/{id}`；DTO `app/ModuleCatalog.php`
