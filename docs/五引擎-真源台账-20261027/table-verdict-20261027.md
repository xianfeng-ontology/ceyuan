# T09 · 建表三条裁决表（2026-10-27）

> 生成器：`shell/t09_table_verdict.php`；输入：`docs/baseline/facts-latest.json` + 活源码（取 file:line）。
> **本表只出裁决，不执行任何 DDL/DML。删表须老路签字后由 T09b 按批执行。**

| 引擎 | 表数 | D 系统基座 | C 等真实数据 | B 冻结观察 | A 建议归档 | X 待人工 |
|---|---|---|---|---|---|---|
| xianfeng | 126 | 61 | 54 | 5 | 4 | 2 |
| zhiwei | 357 | 64 | 255 | 14 | 22 | 2 |
| ceyuan | 199 | 62 | 105 | 19 | 9 | 4 |
| **合计** | **682** | 187 | 414 | 38 | 35 | 8 |

## A 档（0 行 + 读0 + 写0）：先冻后删，共 35 张

| 引擎 | 表 | 行 | 证据 |
|---|---|---|---|
| ceyuan | `adaptive_thresholds` | 0 | 全仓零引用（双证） |
| ceyuan | `auto_rules` | 0 | 全仓零引用（双证） |
| ceyuan | `cat_instance_draft` | 0 | 全仓零引用（双证） |
| ceyuan | `deprecation_ledger` | 0 | 全仓零引用（双证） |
| ceyuan | `flow_route` | 0 | 全仓零引用（双证） |
| ceyuan | `org_units` | 0 | 全仓零引用（双证） |
| ceyuan | `perm_matrix_view` | 0 | 全仓零引用（双证） |
| ceyuan | `prompt_versions` | 0 | 全仓零引用（双证） |
| ceyuan | `test_cases` | 0 | 全仓零引用（双证） |
| xianfeng | `adaptive_thresholds` | 0 | 全仓零引用（双证） |
| xianfeng | `auto_rules` | 0 | 全仓零引用（双证） |
| xianfeng | `perm_matrix_view` | 0 | 全仓零引用（双证） |
| xianfeng | `test_cases` | 0 | 全仓零引用（双证） |
| zhiwei | `adaptive_thresholds` | 0 | 全仓零引用（双证） |
| zhiwei | `assembly_change` | 0 | 全仓零引用（双证） |
| zhiwei | `assembly_control` | 0 | 全仓零引用（双证） |
| zhiwei | `assembly_freeze` | 0 | 全仓零引用（双证） |
| zhiwei | `audit_field_change` | 0 | 全仓零引用（双证） |
| zhiwei | `auto_rules` | 0 | 全仓零引用（双证） |
| zhiwei | `cp_export` | 0 | 全仓零引用（双证） |
| zhiwei | `cp_export_item` | 0 | 全仓零引用（双证） |
| zhiwei | `cp_standard_version` | 0 | 全仓零引用（双证） |
| zhiwei | `formal_comment` | 0 | 全仓零引用（双证） |
| zhiwei | `formal_deploy_diff` | 0 | 全仓零引用（双证） |
| zhiwei | `hc_attachment` | 0 | 全仓零引用（双证） |
| zhiwei | `hc_ccp` | 0 | 全仓零引用（双证） |
| zhiwei | `hc_comment` | 0 | 全仓零引用（双证） |
| zhiwei | `hc_hazard` | 0 | 全仓零引用（双证） |
| zhiwei | `hc_oprp` | 0 | 全仓零引用（双证） |
| zhiwei | `hc_verify` | 0 | 全仓零引用（双证） |
| zhiwei | `lc_attachment` | 0 | 全仓零引用（双证） |
| zhiwei | `panelist` | 0 | 全仓零引用（双证） |
| zhiwei | `perm_matrix_view` | 0 | 全仓零引用（双证） |
| zhiwei | `sensory_intensity_tpl` | 0 | 全仓零引用（双证） |
| zhiwei | `std_restrict_scope` | 0 | 全仓零引用（双证） |

## X 档（待人工）：共 8 张

| 引擎 | 表 | 行 | 读/写 | 说明 |
|---|---|---|---|---|
| ceyuan | `glossary` | 18 | 0/0 | 有数据但代码零引用 ⇒ 待人工判（脏数据/外部写入） |
| ceyuan | `hotkeys` | 8 | 0/0 | 有数据但代码零引用 ⇒ 待人工判（脏数据/外部写入） |
| ceyuan | `notify_channels` | 4 | 0/0 | 有数据但代码零引用 ⇒ 待人工判（脏数据/外部写入） |
| ceyuan | `op_log_config` | 10 | 0/0 | 有数据但代码零引用 ⇒ 待人工判（脏数据/外部写入） |
| xianfeng | `kb_entry` | 22 | 0/0 | 有数据但代码零引用 ⇒ 待人工判（脏数据/外部写入） |
| xianfeng | `op_log_config` | 8 | 0/0 | 有数据但代码零引用 ⇒ 待人工判（脏数据/外部写入） |
| zhiwei | `inspection_limit_matrix` | 8 | 0/0 | 有数据但代码零引用 ⇒ 待人工判（脏数据/外部写入） |
| zhiwei | `op_log_config` | 8 | 0/0 | 有数据但代码零引用 ⇒ 待人工判（脏数据/外部写入） |

## C 档样例（等真实数据，非缺陷；完整见 TSV）：写路径已接线但表为空

| 引擎 | 表 | 写入点 |
|---|---|---|
| ceyuan | `app_comments` | `routes/appframe.php:892` |
| ceyuan | `app_status_logs` | `routes/appframe.php:916` |
| ceyuan | `bill_track` | `core/BillService.php:177` |
| ceyuan | `cat_enum_defaults` | `routes/category.php:593` |
| ceyuan | `cat_node_perm` | `routes/category.php:343` |
| ceyuan | `doc_attachment` | `routes/doc.php:272` |
| ceyuan | `doc_borrow` | `routes/doc.php:208` |
| ceyuan | `doc_comment` | `routes/doc.php:252` |
| ceyuan | `doc_relation` | `routes/doc.php:234` |
| ceyuan | `doc_template` | `routes/doc.php:312` |
| ceyuan | `doc_trace` | `routes/doc.php:19` |
| ceyuan | `doc_version` | `routes/doc.php:116` |
| ceyuan | `enum_proposals` | `routes/enum_prop.php:38` |
| ceyuan | `expiry_notify` | `core/ExpiryService.php:62` |
| ceyuan | `expiry_track` | `core/ContractService.php:195` |

> 全量 414 张见 `table-verdict-20261027.tsv`（含 write_at / read_at 行号证据）。
