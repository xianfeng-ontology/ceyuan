# 策元（ceyuan）

源码快照，整理自 `D:/wnmp/www/ceyuan`。技术栈：PHP 8.5 / SQLite / Nginx。入口 `index.php`，页面在根目录 `*-center.php` / `*.php`，API 在 `routes/*.php`，服务类在 `core/` 与 `app/Services/`，配置在 `config/`，表结构在 `data/schema.sql`。

## 入库边界

- 只含源码、配置、表结构与部署参考文件；不含运行时数据库（`*.db`）、备份、日志、缓存和一次性测试脚本。
- 不含密钥明文：LLM API Key 与跨引擎共享密钥的硬编码值已从代码中移除，统一改为环境变量或系统外 ini 注入。
- 敏感串扫描（原 API Key / 原共享密钥）结果为 0。

## 部署前必设

- `CEY_LLM_API_KEY`：`config/ai.php` 中默认值为空，未设置则 LLM 调用不可用。可选：`CEY_LLM_BASE_URL`、`CEY_LLM_MODEL`、`CEY_LLM_TIMEOUT`。
- 跨引擎 SSO / EngineAuth：由 `XF_CROSS_SSO_CONFIG` 指向系统外 ini（不要入库），或用 `XF_SSO_SECRET` / `XF_ENGINE_SECRET` 注入。未配置时相关跨引擎调用无密钥，按 fail-closed 预期失败。
- 站点 Nginx 配置参考 `deploy/ceyuan-site.conf`；本机启停脚本为 `deploy/start-ceyuan.bat` / `deploy/stop-ceyuan.bat`；主配置参考 `deploy/nginx.conf`。
- 数据库按 `data/schema.sql` 初始化；运行时 DB 由部署环境生成，禁止入库。

## 提交前验证

| 项目 | 结果 |
| --- | --- |
| PHP 语法（`php -l`） | 282 个文件全部通过，0 失败 |
| JS 语法（`node --check`） | 31 个文件全部通过，0 失败 |
| SQLite 表结构载入 | 通过，3 张表 |
| 配置文件可加载 | `ai.php` / `engines.php` / `sso.php` 均返回数组 |
| 敏感串扫描 | 0 命中 |
