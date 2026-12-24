# Changelog

所有值得记录的变更都会写在本文件。格式参考 [Keep a Changelog](https://keepachangelog.com/zh-CN/1.1.0/)，版本号遵循语义化版本。

## [Unreleased]

### Changed

- 项目名称统一为 **Smart Customer Service**：页面标题、登录/安装页、页脚、系统提示词、健康检查服务名、配置示例、文档与协作资产同步更新。
- GitHub 仓库目录与示例地址更新为 `smart-customer-service`，默认数据库名更新为 `smart_customer_service`。
- CI 的 `actions/checkout` 升级到 v7（合入 Dependabot PR #1），云端检查继续保持通过。

## [1.0.0] - 2026-12-24

### Added

- PHP + MySQL 智能客服 Web 应用：注册登录、个人中心、权限控制、操作日志、统计可视化。
- 智能问答：知识库优先命中、中文分词与相似度匹配、未命中调用讯飞星火、SSE 流式输出、多轮上下文、信息选择、会话摘要。
- 知识库管理：增删改查、启停、导出、待收录回答与管理员学习收录。
- 运维保障中心：用户故障报修、管理员工单队列与详情、P1–P4 四级 SLA、临期/超时标记、升级上报、公开/内部处理记录、完整时间线。
- 接口可观测性：`X-Request-ID` 追踪、调用日志脱敏、成功率、平均耗时、P95、按路由质量汇总。
- 健康检查：`api/health.php`、命令行巡检 `scripts/health_check.php`、后台一键巡检与巡检记录。
- 数据库迁移：`database/migrations/20261224_ops_center.sql` 与 `scripts/migrate_ops.php`。
- 质量保障：19 项领域/数据库集成测试、6 项 HTTP 端到端冒烟测试、Postman Collection、JMeter 测试计划、GitHub Actions CI。
- 项目文档：运维手册、接口说明、测试报告、排障 SOP 与项目说明。

### Security

- 配置与运行数据不入库；故障工单表单启用 CSRF 校验；跨用户工单访问与状态迁移进行服务层角色校验；可观测性元数据脱敏，不保存聊天正文。
