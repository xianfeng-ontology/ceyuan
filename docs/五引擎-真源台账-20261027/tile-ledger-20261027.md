# T02 · 功能四联台账 v0.1（2026-10-27）

> 生成器：`ceyuan/shell/t02_tile_ledger.php`；数据源：`docs/baseline/facts-latest.json` + 三库 `portal_apps` + 源码。
> **state 口径（本轮定版）**：✅=入口可解析且消耗表（**不等于浏览器点通**）｜🔧=入口在但静态扫描零 SQL｜⬜=入口不可解析。
> **state_strict 口径（诊断用，不可当功能判据）**：剔除系统日志表后是否仍有「非空业务表」写入。
> ⚠️ 静态扫描的已知假阴性：动态表名（`$tbl`）、helper 封装写入、`INSERT ... SELECT` 变体 ⇒ strict 会**低估**，按 B.10.4 不得据此判「功能坏」。
> ⚠️ **本轮无登录态 L5**：175 磁贴一律未判「真跑通」。

| 引擎 | 磁贴 | ✅可达 | 🔧入口零SQL | ⬜不可达 | strict✅ | strict🔧 | strict⬜ |
|---|---|---|---|---|---|---|---|
| xianfeng | 26 | 25 | 1 | 0 | 18 | 1 | 7 |
| zhiwei | 58 | 57 | 1 | 0 | 56 | 1 | 1 |
| ceyuan | 92 | 91 | 1 | 0 | 84 | 1 | 7 |

**合计**：176 磁贴 = ✅173 / 🔧3 / ⬜0　｜　strict = ✅158 / 🔧3 / ⬜15

## 入口零 SQL（🔧）

| 引擎 | 磁贴 | url | 说明 |
|---|---|---|---|
| xianfeng | 数据血缘 | `/lineage` | 入口在，页面+require+服务类内静态零 SQL（多为纯展示/透传页） |
| zhiwei | 数据血缘 | `/lineage` | 入口在，页面+require+服务类内静态零 SQL（多为纯展示/透传页） |
| ceyuan | 数据血缘 | `/lineage` | 入口在，页面+require+服务类内静态零 SQL（多为纯展示/透传页） |

## 数据脏值（磁贴 url 无前导斜杠 = 相对路径，换基址即断）

| 引擎 | 磁贴 | url |
|---|---|---|
| xianfeng | 本体中心 | `ontology.php` |
| zhiwei | 本体中心 | `ontology.php` |

## 全量逐行

完整 175 行见 `tile-ledger-20261027.tsv`（含 write_tables / write_rows / routes / apis / state / state_strict / nolead）。
