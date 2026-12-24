# 参与贡献

欢迎提交 Issue 和 Pull Request。这个仓库也用于课程小组协作，请遵守以下约定。

## 沟通与分工

- 每个任务先建 Issue，说明背景、目标和验收标准；用 Labels 标记 `bug` / `enhancement` / `documentation`。
- 在 Issue 中写清负责人；多人协作时用 Projects 看板跟踪「待办 → 进行中 → 待评审 → 完成」。
- 小改动可由一人完成，但合入 `main` 前至少让一名其他成员查看代码或按复现步骤验证。
- 发现问题先描述现象和证据，不把密钥、用户数据或含敏感字段的日志发到公开 Issue。

## 分支与提交

`main` 保持随时可以运行、可以演示。不要直接在 `main` 上开发较大功能。

```bash
git switch main
git pull
git switch -c feat/12-sla-risk-filter
# 开发并测试
git add .
git commit -m "feat(ops): add SLA risk filter"
git push -u origin feat/12-sla-risk-filter
```

推荐分支名前缀：`feat/`、`fix/`、`test/`、`docs/`、`refactor/`、`chore/`。

推荐 Conventional Commits 风格，例如：

- `feat(ops): add incident escalation`
- `fix(api): redact token in observer log`
- `test: cover verify-failed transition`
- `docs: update MAMP setup guide`

## Pull Request

1. 从最新 `main` 切分支，不顺手格式化无关文件；
2. 完成页面或接口改动时同时补充测试或说明手工验证步骤；
3. 在 PR 中填写模板，关联对应 Issue；
4. 等 CI 通过并至少一人 Review 后再合并；
5. 合并后删除远程分支并关闭 Issue。

## 本地开发与测试

1. 复制 `config.example.php` 为 `config.php`，填写自己的本地数据库配置；不要提交该文件。
2. 执行 `composer install` 安装 `jieba-php`。
3. 通过 `install.php` 初始化数据库。
4. 至少运行：

```bash
php tests/run.php
php tests/http_smoke.php http://127.0.0.1:8099
```

详细运行方式与架构说明见 [README](README.md) 和 [运维保障中心设计与操作手册](docs/运维保障中心设计与操作手册.md)。

## 数据库与配置变更

- 新增表或字段时，同时更新 `includes/ops_schema.php`、`install.php` 的初始化路径和 `database/migrations/`，不要只改当前本地数据库。
- 迁移脚本要兼容已有数据，默认不覆盖或清空真实数据。
- 新增配置遵守 `config.example.php` 提供示例、`config.php` 仅本地保存、不入库的原则。
- 不提交 `vendor/`、`data/logs/`、`data/exports/`、`assets/uploads/`、`result.jtl` 或测试报告产物。

## 代码风格

遵循 `.editorconfig`：UTF-8、LF、4 空格缩进（JSON/YAML 为 2 空格）。保持现有原生 PHP + PDO 风格；SQL 使用预处理，输出到 HTML 使用 `e()` / `htmlspecialchars()`，新增表单写操作验证 `csrf_valid()`。

提交代码即表示同意以项目 [MIT License](LICENSE) 发布你的贡献。
