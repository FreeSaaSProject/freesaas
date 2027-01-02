# FreeSaaS

[English](README.md) · [Русский](README.ru.md) · **中文**

**由 AI 智能体安装、配置和运维的开源自托管业务操作系统。**

客户、预约、财务、仓库、文档、音频和视频分析，尽在一处。您的服务器，您的数据，没有订阅套餐。自 2014 年起在真实业务中运行，单个数据库中已有 86,000+ 位客户。

- **官网：** [freesaas.ru](https://freesaas.ru)（[English](https://en.freesaas.ru/)）
- **在线演示：** [demoen.freesaas.ru](https://demoen.freesaas.ru)（英文）· [demoru.freesaas.ru](https://demoru.freesaas.ru)（俄文）— 打开即已登录，只读，演示数据会定期重置
- **联系方式：** [msms2003@mail.ru](mailto:msms2003@mail.ru) · Telegram [@starcomm](https://t.me/starcomm) · 错误报告和功能需求 — [GitHub Issues](https://github.com/FreeSaaSProject/freesaas/issues/new/choose)

![Home dashboard of the demo stand](docs/assets/readme/demo-home.png)

| 日历周视图 | 财务报表 |
|---|---|
| ![Calendar week view](docs/assets/readme/demo-calendar.png) | ![Cash-flow report](docs/assets/readme/demo-finance.png) |

## 与众不同之处

- **智能体是一等运维者。** 通过 JSON CLI 或 HTTPS 完成安装、启用模块、迁移、诊断、修复和更新 — 无需浏览器自动化，在没有 SSH 的共享主机上也能运行。
- **一个核心加 138 个模块。** 先从一两个开始，业务需要时再启用其余模块。依赖关系在 `module.json` 中声明，并会自动解析。
- **1662 个产品操作**以 JSON 和 MCP 工具的形式向智能体开放 — 与员工在界面中使用的路由相同，权限也相同。
- **界面支持俄文、英文和中文**（`ru` / `en` / `zh`）— 每个产品模块都自带三份语言目录。
- **开放且可自行修复。** 纯 PHP + MySQL，没有框架，没有构建步骤。出现问题时，智能体可以阅读代码、在本地修复，并把补丁提交到上游。

## 内部包含什么

未标注的模块为 `release`；**β** = 测试版（beta），**α** = 早期版（alpha）（启用时需要明确确认风险）。

| 领域 | 模块 |
|------|---------|
| 客户 | `clients`, `crm` α, `insurance` β, `bonuses`, `certificates`, `contracts`, `acquisition` β, `intake` α, `sales_sla` α, `configurator` α |
| 预约 | `booking`, `orders`, `client_mcp` α |
| 排班 | `calendar`, `workweeks`, `branches` β |
| 员工 | `vacations`, `rates`, `procents`, `staff_reports`, `ai_employees` α, `projects` α, `timetrack` α |
| 财务 | `ledger`, `finance`, `funds`, `payments`, `recons`, `remittances` β, `acquiring` α, `budget` α, `abcd` α, `planner` α |
| 银行 | `banks` β, `banks_tochka` β, `banks_alfa_ul` β, `banks_alfa_fl` α, `banks_tbank_ul` α, `banks_tbank_fl` α, `banks_sber_ul` α, `banks_sber_fl` α, `banks_1c_file` β, `banks_card_csv` β, `banks_csv` β |
| 仓库 | `stocks`, `stickers`, `catalog`, `norms`, `units` |
| 采购 | `suppliers` |
| 服务流程 | `procedures`, `cabinets`, `tables`, `laundry`, `terminals`, `resources` α |
| 文档 | `docs` β, `medcard_audio` α, `egisz` α, `media` α, `docs_tochka` α |
| 音频分析 | `audio`, `audio_dicts`, `audio_pipeline`, `audio_reports`, `asr`, `audio_llm` β, `audio_script_coach` α, `audio_phrases` α, `audio_diarize` β |
| 问卷与反馈 | `polls` β, `poll_invites` β, `poll_speech` α |
| 报表 | `bi` |
| 站点 | `sites`, `client_portal` α, `courses` α, `social` α, `webanalytics` α |
| 机器人与 AI | `bots`, `assistant`, `assistant_groups`, `llm`, `ai_employees_bot` α, `memory` α, `websearch` α, `factcheck` α |
| 沟通 | `mail` α, `notify` α, `sms` α, `sms_prostor` α, `sms_alfasms` α, `messages` α, `messages_max` α, `messages_telegram` α, `messages_whatsapp` α, `messages_instagram` α, `messages_sim` α, `news`, `comments` |
| 集成 | `amocrm` α, `bitrix` α, `yclients` β, `clientics` β, `gcal` β, `import` α, `yandex_maps` α, `twogis` α, `prodoctorov` α, `napopravku` α, `sberzdorovye` α, `saby` α, `yandex_direct` α, `google_ads` α, `onec` α, `onec_bit_umc` α, `onec_buh` α, `onec_stoma` α, `archimed` α, `infodent` α, `sqns` α, `medods` α, `dentistplus` α, `renovatio` α, `dentalpro` α, `ident` α, `medesk` α, `adenta` α |
| 视频分析 | `video` α, `video_label` α |
| 个人效率 | `wellness`, `liquid_assets` |
| 平台 | `core`, `backups` α, `updates`, `demo`, `advisor` β, `appearance` β, `security` α |

含成熟度与依赖关系的在线目录：[freesaas.ru/modules](https://freesaas.ru/modules/) · 机器可读版本：[`modules-catalog.json`](modules-catalog.json)。

## 三种智能体接入面

| 接入面 | 使用者 | 认证 | 用途 |
|---------|-----|------|-----------|
| **平台运维** — `php bin/freesaas.php …` 或 HTTPS `/agent/*` | 安装 / 维护智能体 | `X-FreeSaaS-Agent-Token` | Bootstrap、启用模块、迁移、doctor、更新、修复 |
| **员工工具** — 会话 JSON 或 MCP `/llm/mcp` | 以员工身份工作的智能体 | 会话或 OAuth 2.1 | 以该员工的权限执行 CRM、日历、财务、仓库操作 |
| **客户工具** — 每个店面域名上的 MCP `/mcp` | 客户自己的 AI 智能体 | 无（公开，默认关闭） | 商家信息、空闲时段、预约、自己的预约 |

详情：[docs/agents/agent-surfaces.md](docs/agents/agent-surfaces.md) · [connect-mcp.md](modules/llm/docs/connect-mcp.md) · [client-mcp](modules/client_mcp/docs/agent.md)。

面向人类的架构指南：[docs/GUIDE.zh.md](docs/GUIDE.zh.md)（[EN](docs/GUIDE.md) · [RU](docs/GUIDE.ru.md)）。
智能体规则：[AGENTS.md](AGENTS.md)。快速路径：[docs/agents/QUICKSTART.md](docs/agents/QUICKSTART.md)。
发布版本：[GitHub Releases](https://github.com/FreeSaaSProject/freesaas/releases)（平台版本 = `VERSION` / `modules/core`）。

## Agent TL;DR（配置好数据库和配置文件后约 2 分钟）

```bash
cp cfg/config.example.ini cfg/config.ini   # set DB + salts
php bin/freesaas.php bootstrap --login=admin --password='…' --agent-token='…' --format=json
php bin/freesaas.php health --format=json
php bin/smoke.php --format=json
```

共享主机（无 SSH）：预先设置 `app.agent_token`（或 `var/setup.key`），然后执行 `POST /agent/bootstrap` — [docs/agents/install.md](docs/agents/install.md)。  
运维孪生接口：CLI 或带 `X-FreeSaaS-Agent-Token` 的 `/agent/*`（不支持匿名的全新 HTTP 初始化）。  
产品工具（CRM 操作）：会话 JSON 或 MCP `/llm/mcp` + OAuth — [docs/agents/agent-surfaces.md](docs/agents/agent-surfaces.md)。

## Agent Skills

可移植的技能（[agentskills.io](https://agentskills.io/specification)），用于方案评估、部署和启用模块 — 标准目录树：[`.agents/skills/`](.agents/skills/)。

```bash
npx skills add FreeSaaSProject/freesaas
# or one skill:
npx skills add FreeSaaSProject/freesaas --skill freesaas-discovery
```

| 技能 | 适用场景 |
|-------|------|
| [`freesaas-discovery`](.agents/skills/freesaas-discovery/) | 业务自动化适配度评估（即使没有提到 FreeSaaS） |
| [`freesaas-deploy`](.agents/skills/freesaas-deploy/) | Bootstrap、doctor/smoke、共享主机上的 `/agent/*` |
| [`freesaas-module-config`](.agents/skills/freesaas-module-config/) | 启用模块组合 + 风险确认 |
| [`freesaas-alisa-connect`](.agents/skills/freesaas-alisa-connect/) | 将 Yandex Alice 连接到员工 MCP（手动创建 OAuth 客户端） |

兼容 Cursor、Claude Code、Codex、OpenCode 及其他支持技能的客户端。目录：[skills.sh](https://skills.sh/)（通过 skills CLI 安装后才会出现在列表中）。分发说明：[docs/agents/DISTRIBUTION_REPORT.md](docs/agents/DISTRIBUTION_REPORT.md)。

## 文档

| 文档 | 读者 |
|-----|----------|
| [docs/GUIDE.zh.md](docs/GUIDE.zh.md) | 人类读者 — 架构、模块（[EN](docs/GUIDE.md) · [RU](docs/GUIDE.ru.md)） |
| [AGENTS.md](AGENTS.md) | 编码智能体 — 硬性规则 |
| [docs/MODULES.md](docs/MODULES.md) | 已交付模块清单 |
| [docs/agents/QUICKSTART.md](docs/agents/QUICKSTART.md) | 快速安装与验证 |
| [docs/agents/](docs/agents/) | 运维手册（安装、MCP、创建模块、调试、案例） |
| [docs/agents/showcase/](docs/agents/showcase/) | 员工目前已在聊天中向内置助手提出的问题 |
| [docs/agent-native-audit.md](docs/agent-native-audit.md) | 智能体就绪度标准 |
| [docs/TABLE_MAP.md](docs/TABLE_MAP.md) | `base_*` 表的归属 |

## 快速开始（详细）

1. 复制 `cfg/config.example.ini` → `cfg/config.ini`（数据库凭据、salts）。
2. 模块密钥：需要时复制 `modules/<id>/config.example.ini` → `cfg/modules/<id>.ini`（已被 gitignore）。
3. 将虚拟主机的 docroot 指向此文件夹（或使用 [Docker Compose](docker-compose.yml)）。
4. 执行 Bootstrap 或迁移：

```bash
# Greenfield
php bin/freesaas.php bootstrap --login=admin --password='…' --agent-token='…' --format=json

# Existing DB
php bin/freesaas.php migrate run
# optional: php bin/data-migrate.php
php bin/smoke.php --format=json
```

5. 在 `/login` 登录。随时可诊断：`php bin/freesaas.php doctor --format=json`。

环境要求：PHP 8.1+、MySQL、启用 `.htaccess` 的 Apache（或随附的 Docker Compose）。

## 联系方式

| 主题 | 渠道 |
|-------|---------|
| 一般问题、合作 | [msms2003@mail.ru](mailto:msms2003@mail.ru) |
| 实施部署 | [msms2003@mail.ru](mailto:msms2003@mail.ru) 或 Telegram [@starcomm](https://t.me/starcomm) |
| 错误报告和功能需求 | [GitHub Issues](https://github.com/FreeSaaSProject/freesaas/issues/new/choose) |
| 问题 / 智能体安装案例 | [GitHub Discussions](https://github.com/FreeSaaSProject/freesaas/discussions) |
| 安全漏洞 | [SECURITY.md](SECURITY.md) — 私下报告或发送邮件；请勿使用公开 Issues |
| 赞助 / 支持 | [Boosty](https://boosty.to/freesaas) · 仓库上的 Sponsor 按钮 · 商业许可 — [COMMERCIAL-LICENSE.md](COMMERCIAL-LICENSE.md) |

更多信息：[freesaas.ru/contacts](https://freesaas.ru/contacts/)。

## 许可

FreeSaaS 采用双重许可（另见 [NOTICE](NOTICE)）：

- **开源：** [GNU Affero General Public License v3 或更高版本](LICENSE)（`AGPL-3.0-or-later`）。
- **商业：** 由版权持有者提供的可选许可，用于在不受 AGPL 义务约束的情况下使用、修改、集成或分发 — 参见 [COMMERCIAL-LICENSE.md](COMMERCIAL-LICENSE.md)。

Copyright © 2026 Ilya Kleshnin。“FreeSaaS”是项目名称，并非独立的法律实体。

外部贡献需要接受 [CLA](CLA.md) — 参见 [CONTRIBUTING.md](CONTRIBUTING.md)。第三方组件及其许可：[THIRD_PARTY.md](THIRD_PARTY.md)。

面向维护者的发布 / 分发说明：[docs/LAUNCH.md](docs/LAUNCH.md)。智能体向上游贡献的路径：[docs/agents/upstream.md](docs/agents/upstream.md)。
