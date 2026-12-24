# Smart Customer Service

一个使用 **原生 PHP + MySQL** 实现的智能客服与运维保障平台：既支持知识库优先的 AI 问答、SSE 流式回复和人工工单，也覆盖故障报修、SLA、问题排查、接口观测与系统巡检的完整闭环。

![PHP](https://img.shields.io/badge/PHP-8.1%2B-777bb4?logo=php&logoColor=white)
![MySQL](https://img.shields.io/badge/MySQL-5.7%2B-4479a1?logo=mysql&logoColor=white)
![Tests](https://img.shields.io/badge/tests-19%20integration%20%2B%206%20HTTP%20smoke-brightgreen)
![License](https://img.shields.io/badge/license-MIT-green)

> 本项目是课程设计与个人作品项目，用于展示原生 PHP 全栈开发、数据库建模、接口联调、自动化测试与运维保障能力；**未连接真实医保、两定或医院 HIS 系统**。

## ✨ 项目亮点

- **知识库优先问答**：中文分词 + 同义词归一 + Dice 相似度匹配，命中即秒回且不消耗模型额度；未命中才调用讯飞星火。
- **多种咨询模式**：简单问答、携带上下文的多轮智能对话、选项引导的信息选择。
- **自学习知识库**：管理员可将优质的大模型回答一键收录并去重，持续提升后续命中率。
- **SSE 流式回复**：逐段推送到浏览器，降低等待焦虑；结束后可异步生成会话摘要。
- **运维保障中心**：用户故障报修 → 管理员受理 → 定位与记录 → 提交解决方案 → 报障人验证 → 关闭/重开；重大风险可升级上报。
- **P1–P4 四级 SLA**：自动计算首次响应/解决时限，显示正常、临期、已超时；所有状态流转与操作者写入时间线。
- **接口可观测性**：关键 API 自动埋点并返回 `X-Request-ID`，统计调用量、成功率、平均耗时、P95，按路由定位慢接口和错误。
- **隐私与安全**：接口日志只记录白名单元数据并递归脱敏；CSRF 校验、服务层角色校验、PDO 预处理贯穿；`config.php`、日志与上传目录不入库。
- **可验证的工程化**：19 项领域/数据库测试 + 6 项 HTTP 全链路测试；提供 Postman、JMeter、迁移脚本、健康检查 CLI 和 GitHub Actions CI。

## 🧭 功能地图

| 领域 | 核心能力 | 对应实现 |
|---|---|---|
| 用户与权限 | 注册/登录、资料与头像修改、管理员用户管理、管理员/普通用户权限隔离 | `login.php`、`register.php`、`user/`、`admin/users.php` |
| 智能客服 | 知识库命中、大模型兜底、流式输出、多轮上下文、信息选择、授权与分类 | `chat/index.php`、`chat/api.php`、`chat/stream.php`、`chat/summary.php` |
| 知识库 | 增删改查、启停、导出、候选回答学习与忽略 | `admin/knowledge.php` |
| 客服工单 | 转人工客服、管理员回复、状态流转 | `chat/ticket.php`、`admin/tickets.php` |
| 运维工单 | 故障报修、优先级/SLA、队列筛选、受理、内部/公开记录、解决、验证、关闭、重开、升级上报 | `user/reports.php`、`admin/incidents.php`、`admin/incident.php` |
| 可观测性 | 接口日志、请求追踪、成功率/平均耗时/P95、路由质量、脱敏元数据 | `includes/ApiObserver.php`、`includes/ApiMetrics.php`、`admin/api_monitor.php` |
| 健康巡检 | 数据库、表结构、目录、模型配置、API 质量、SLA、知识库；HTTP 健康接口；CLI/定时任务 | `includes/OpsHealth.php`、`api/health.php`、`scripts/health_check.php` |
| 运维可视化 | 咨询趋势、方式/分类分布、知识库命中率、活跃用户、操作日志、CSV/JSON 导出 | `admin/stats.php`、`admin/logs.php`、`assets/js/` |

### 运维工单状态机

```mermaid
stateDiagram-v2
    [*] --> pending: 用户提交报障
    pending --> processing: 管理员受理并分配
    processing --> pending_verify: 提交根因与解决方案
    pending_verify --> processing: 验证不通过，退回处理
    pending_verify --> resolved: 验证通过
    resolved --> closed: 管理员关闭
    resolved --> processing: 重新打开
    closed --> processing: 重新打开
    note right of processing
        P1/P2/P3/P4 分别计算首次响应与解决时限
        最后 20% 时限标记为临期
    end note
```

- **角色**：管理员负责受理、提交解决、验证、关闭、升级上报；报障人只能查看自己的工单、公开进展，并确认已解决、退回或重新打开。
- **一致性**：所有写操作使用事务与 `SELECT ... FOR UPDATE`，非法流转会被领域服务拒绝且不追加时间线。
- **审计**：`incident_events` 保存事件类型、操作者、前后状态、可见范围与内容；内部记录对报障人不可见。
- **SLA**：P1 15 分钟/2 小时；P2 30 分钟/4 小时；P3 2 小时/8 小时；P4 8 小时/48 小时（首次响应/解决）。按 7×24 自然时间计算，属于项目自定规则。

## 🏗️ 系统架构

```mermaid
flowchart LR
    U[用户浏览器] -->|对话 / 报障| WEB[PHP Web 页面与 AJAX / SSE]
    ADMIN[管理员浏览器] -->|工单 / 监控 / 巡检| WEB
    WEB --> AUTH[Session 登录与管理员校验]
    WEB --> CHAT[知识库匹配 / 决策树]
    CHAT -->|命中| DB[(MySQL)]
    CHAT -->|未命中| SPARK[讯飞星火大模型 API]
    WEB --> OPS[IncidentService 工单状态机]
    WEB --> OBS[ApiObserver 接口观测]
    OPS --> DB
    OBS --> DB
    CLI[CLI / cron 巡检] --> HEALTH[OpsHealth 巡检]
    HEALTH --> DB
    HEALTH -.HTTP 探测.-> API[api/health.php]
```

技术栈：

| 层 | 技术 |
|---|---|
| 后端 | 原生 PHP 8.1+、PDO（预处理）、cURL、Session |
| 数据库 | MySQL 5.7+（CI 配置使用 8.0）、utf8mb4、事务、行锁、索引 |
| 前端 | HTML / CSS / 原生 JavaScript、ECharts 5（CDN 加载） |
| AI | 讯飞星火 Spark-X2.6-4B，OpenAI 兼容 Chat Completions 接口 |
| 中文分词 | `fukuball/jieba-php`（Composer 安装，未命中/加载失败时回退字符匹配） |
| 质量与协作 | PHP CLI 测试、curl 冒烟、Postman、JMeter、GitHub Actions、Issue/PR 模板 |

## 🚀 快速开始

### 1. 环境要求

- PHP **8.1+**，扩展：`pdo_mysql`、`curl`、`mbstring`、`openssl`、`json`、`fileinfo`
- MySQL **5.7+** 或 **8.0**
- Composer 2
- 可选：MAMP / XAMPP 等集成环境；也可直接用 PHP 内置服务器

### 2. 安装

```bash
git clone https://github.com/<your-username>/smart-customer-service.git
cd smart-customer-service
composer install
```

复制配置并填写你的本地值：

```bash
# macOS / Linux
cp config.example.php config.php
# Windows PowerShell
Copy-Item config.example.php config.php
```

编辑 `config.php`：

- `db`：数据库地址、端口、账号、密码。默认示例为 MAMP 的 `127.0.0.1:8889`、`root/root`；
- `spark.api_password`：讯飞星火 API Key。**仅体验知识库命中问答可以不填**；需要大模型兜底、信息选择或会话摘要时必须填写；
- `install.php` 会读取该配置并创建 `smart_customer_service` 数据库。

启动服务：用 MAMP 启动 Apache + MySQL，把项目放到网站目录；或在项目根目录执行：

```bash
php -S 127.0.0.1:8099 -t .
```

然后访问 `http://127.0.0.1:8099/install.php`，点击「开始安装」。安装成功后访问 `http://127.0.0.1:8099/`。生产或公网环境不要保留可直接访问的 `install.php`。

### 3. 演示账号

| 角色 | 用户名 | 密码 | 入口 |
|---|---|---|---|
| 管理员 | `admin` | `admin123` | 登录后进入「管理」→ 数据统计 / 故障工单 / 接口监控 |
| 普通用户 | `user` | `user123` | 智能客服 / 故障报修 / 历史记录 |

> 仅用于本地演示，部署到公网前请修改密码与数据库凭据。已有数据库升级请先备份，再执行 `php scripts/migrate_ops.php --seed`（不加 `--seed` 只建表）。

### 4. 命令行扩展未启用时

部分 MAMP 的 PHP CLI 默认没有加载 `pdo_mysql`。可修改对应 `php.ini`，或在命令中临时启用，例如：

```bash
php -d extension=pdo_mysql scripts/migrate_ops.php --seed
```

若系统提示找不到扩展路径，请先将 `extension_dir` 设置为你的 PHP `ext` 目录。

## 🧪 测试与验证

确保 MySQL 已启动且 `config.php` 指向可用数据库。

```bash
# 1) PHP 语法检查（Linux/macOS/Git Bash）
find . -path ./vendor -prune -o -name '*.php' -print0 | xargs -0 -n1 php -l

# 2) 领域规则 + 数据库集成：19 项
php tests/run.php

# 3) 终端 A 启动 Web 服务
php -S 127.0.0.1:8099 -t .

# 4) 终端 B 执行真实 HTTP 冒烟：6 项
php tests/http_smoke.php http://127.0.0.1:8099

# 5) 健康巡检（本地检查 + HTTP 探测；有告警时退出码仍为 0，有失败项为 1）
php scripts/health_check.php --url=http://127.0.0.1:8099/api/health.php
```

当前测试记录见 [测试报告](docs/测试报告.md)：领域/集成 **19/19**、HTTP 冒烟 **6/6** 通过；全新安装生成 12 张表、5 条演示工单。GitHub Actions `CI` 工作流（PHP 8.3 + MySQL 8.0）已在远端成功运行，覆盖语法检查、安装与迁移路径、健康巡检和 HTTP 冒烟。

**说明**：`tests/http_smoke.php` 会创建临时用户、工单、会话并自动清理；其故意构造的校验失败请求会进入 `api_logs`，因此本地跑完后健康巡检的接口成功率可能短暂为 `WARN/FAIL`，这是观测功能的正常表现。

联调资产：

- [Postman Collection](docs/postman/smart-customer-service.postman_collection.json)：先运行「01 登录普通用户」保存 Cookie，再按编号执行，自动提取 `conv_id`；
- [JMeter 测试计划](docs/jmeter/README.md)：5 线程访问知识库命中路径，不调用付费模型；本机未安装 Java/JMeter，因此 JMX 仅做结构检查，未在本机执行；
- 接口字典见 [接口说明](docs/接口说明.md)。

## 🔐 配置、安全与数据

| 不应提交的内容 | 原因 / 替代做法 |
|---|---|
| `config.php` | 含数据库口令与模型 Key；只提交 `config.example.php` |
| `vendor/` | 约 58 MB 的 Composer 依赖，由 `composer install` 重建 |
| `data/logs/`、`data/exports/` | 运行日志可能含账号/IP/业务信息；导出文件可能含用户数据 |
| `assets/uploads/` | 用户上传头像等运行时文件 |
| 真实密钥、Token、Cookie、患者/客户数据 | 不进入 Git、Issue、PR、截图或日志；已暴露的 API Key 应立即轮换 |

- 所有配置敏感文件已在 [.gitignore](.gitignore) 中忽略；提交前请执行 `git status` 检查。
- 故障工单的 POST 操作使用 Session CSRF Token；领域服务再次校验角色和归属，防止仅靠隐藏按钮实现权限控制。
- 可观测性不保存聊天正文、模型回答或请求头；`request_meta` 仅含动作、会话 ID、消息长度等，敏感键自动替换为 `[REDACTED]`。
- 漏洞报告方式见 [SECURITY.md](SECURITY.md)。

## 📁 目录结构

```text
smart-customer-service/
├── .github/                     # CI、Dependabot、Issue 表单、PR 模板
├── admin/                       # 管理后台：统计、知识库、客服工单、用户、日志、设置
│   ├── incidents.php            # 故障工单中心（筛选、SLA 标记）
│   ├── incident.php             # 工单详情、时间线、受理/解决/验证/升级
│   ├── api_monitor.php          # 接口监控、路由质量、系统巡检
│   └── stats.php / tickets.php / knowledge.php / logs.php / users.php / settings.php
├── api/health.php               # 健康检查接口
├── assets/                      # CSS、JS、默认头像、上传目录占位
├── chat/                        # 聊天界面、AJAX/SSE、决策树、人工工单、摘要
├── database/migrations/         # MySQL 迁移 SQL
├── docs/                        # 运维手册、接口说明、测试报告、项目说明、Postman/JMeter
├── includes/                    # bootstrap、公共函数、SparkClient、IncidentService、观测/巡检
├── scripts/                     # migrate_ops.php、health_check.php
├── tests/                       # TestSuite、run.php（19 项）、http_smoke.php（6 项）
├── user/                        # 个人中心、历史记录、故障报修
├── config.example.php           # 配置模板（入库）
├── config.php                   # 本地私有配置（不入库）
├── install.php                  # Web 一键安装
├── composer.json / composer.lock
├── CONTRIBUTING.md / SECURITY.md / CHANGELOG.md / LICENSE
└── README.md
```

根目录不再放运行日志或密钥；[docs/项目说明.md](docs/项目说明.md) 可作为课程报告素材，[docs/运维保障中心设计与操作手册.md](docs/运维保障中心设计与操作手册.md) 包含排障 SOP 与面试讲解要点。

## 📚 文档

| 文档 | 内容 |
|---|---|
| [文档索引](docs/README.md) | 全部文档导航 |
| [运维保障中心设计与操作手册](docs/运维保障中心设计与操作手册.md) | 架构、数据模型、状态机、SLA、排障流程、迁移、定时巡检 |
| [接口说明](docs/接口说明.md) | AJAX/SSE/健康检查、观测字段、路由字典、联调步骤 |
| [测试报告](docs/测试报告.md) | 19+6 测试、安装迁移、负向用例、限制和未覆盖项 |
| [功能测试用例](docs/功能测试用例.md) | 人工验收问答、多轮上下文、信息选择和转人工 |
| [项目说明](docs/项目说明.md) | 设计背景、功能清单、核心算法与知识点对照 |

## ⚠️ 已知边界

- 这是模拟业务系统，没有接入真实医保、两定/HIS 或支付系统；SLA 与风险指标为演示规则。
- 升级上报只在站内记录，不发送短信/邮件/企业微信；工单不提供附件上传。
- SLA 按自然时间计算，不含节假日日历、暂停计时或自动调级。
- 大模型输出取决于外部服务，不能替代医疗、法律等专业意见；知识库与产品信息为虚拟演示数据。
- ECharts 默认从 CDN 加载，离线环境可下载到 `assets/js/echarts.min.js` 后自行改为本地引用。
- `tests/http_smoke.php` 和 `php -S` 面向本地验证；生产部署请使用正式 Web 服务器与 HTTPS，并关闭安装脚本。

## 🤝 协作

欢迎 Issue / Pull Request。分支命名、提交信息、评审与测试要求见 [CONTRIBUTING.md](CONTRIBUTING.md)。小组成员请从 `main` 拉功能分支，通过 PR 合并；`.github/` 已包含 Bug/功能 Issue 表单、PR 检查清单和 CI。

## 📄 License

本项目采用 [MIT License](LICENSE)。第三方依赖 `fukuball/jieba-php` 遵循其各自许可证。
