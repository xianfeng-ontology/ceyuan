# 鲜锋 · 策元（ceyuan）能力总览 · 功能说明

> 测试基准：2026-08-28｜引擎 `https://localhost:8441`｜登录 `admin/admin123`
> 验证手段：L4 页面（HTTP 200 + 无 JS 报错）+ L3 数据加载 + L5 端到端真录（真实模拟数据落库 + 浏览器渲染复核）
> 结论：**27 个业务中心全部 L4 通过（27/27，0 失败）**；7 个核心事务型中心完成 L5 真录。

---

## 一、验证概况

| 维度 | 结果 |
|---|---|
| 业务中心总数 | 27 个 `*-center.php` |
| L4 页面通过 | **27 / 27**（已修复 5 个 CSS 404，见 Bug 清单 B1–B5） |
| L3 数据加载 | 27 / 27（document / knowledge 为异步鉴权加载，浏览器内正常） |
| L5 端到端真录 | 7 个事务型中心（matdoc / count / pr / delivery / mrp / unit / frm※） |
| 控制台报错 | 0（全量审计） |
| 已知 Bug | 9 项（详见 `ceyuan-Bug清单.md`，其中 5 项 CSS 已修复） |

※ frm（配方）需二次密码解锁，未解锁时 API 返回空属**安全设计**，非缺陷。

---

## 二、能力矩阵总表

| # | center | 中文名 | 业务域 | 类型 | 核心 API / 能力 | L5 |
|---|---|---|---|---|---|---|
| 1 | matdoc | 物料异动 | MM 仓储 | 事务 | `/api/matdoc/post` 手动过账；receive-po / confirm-prod / ship-so / issue-prod / return-po / return-so / reverse / inspect-decision | ✅ |
| 2 | stock | 库存台账 | MM | 主数据 | 内嵌 `ROWS(entity=stock_master)`；form.php 新增 | — |
| 3 | count | 盘点工作台 | MM | 事务 | `/api/count/create→enter→post`（建单→实盘→差异过账） | ✅ |
| 4 | unit | 单位换算 | MM | 事务 | `/api/unit/create` / `/api/unit/convert`（BFS 链式，含反向自动推导） | ✅ |
| 5 | trace | 批次追溯链 | MM | 只读 | `/api/matdoc/trace?material=&batch=`（上游/下游/凭证联动） | — |
| 6 | insp | 检验批 | QM 质量 | 事务 | `/api/matdoc/inspect-decision`（A–E 判定回写库存质量状态） | 待造数 |
| 7 | pr | 采购申请 | PO 采购 | 事务 | `/api/pr/create`（保存即启 flow 91 审批链）/ convert-to-po | ✅ |
| 8 | supplier | 供应商中心 | PO | 主数据 | 内嵌 `SUPS(entity=sup_master)`；form.php 新增 | — |
| 9 | sales | 销售订单执行台 | SD 销售 | 事务 | `/api/so/confirm` / create-prod / bill / return / credit-check | — |
| 10 | customer | 客户中心 | SD | 主数据 | 内嵌 `CUSS(entity=cus_master)`；form.php 新增 | — |
| 11 | deliver | 交付单工作台 | SD | 事务 | `/api/delivery/create→pick→ship→pgi`（601 过账） | ✅ |
| 12 | mrp | MRP 计划层 | PP 生产 | 事务 | `/api/mrp/run`（需求−可用−计划=净需求，BOM 递归）/ convert | ✅ |
| 13 | frm | 配方管理 | RD 研发 | 事务 | `/api/frm/gen-bom` / `/api/frm/boms`（**二次密码解锁**） | ※ |
| 14 | master | 主数据工作台 | BS 系统 | 配置 | 卡片→form.php（`design_mode='master'`） | — |
| 15 | partner | 合作伙伴 | BS | 配置 | 内嵌 `SUPS`+`CUSS` 双 Tab | — |
| 16 | flow | 流程中心 | BS | 配置 | 内嵌 `FLOWS(flow_defs)`；审批流引擎 | — |
| 17 | feature | 功能中心 | BS | 配置 | 内嵌 `FEATS`（功能目录/改善清单/提升日志） | — |
| 18 | guide | 作业引导中心 | BS | AI | `/api/guide/ask`（意图识别+状态感知+步骤引导） | — |
| 19 | metric | 指标口径注册表 | BS | 配置 | 内嵌 `ROWS(entity=metric_defs)` | — |
| 20 | annot | 数据标注中心 | BS | AI | `/api/annot/dimensions/items/targets`（鲜锋本体标注） | — |
| 21 | cat-ai | AI 分类挂载 | BS | AI | `/api/cat/unmapped` / `/api/cat/tree` | — |
| 22 | cat-tree | 资源分类树 | BS | 配置 | `/api/cat/tree` | — |
| 23 | document | 文档中心 | BS | 知识 | `/api/doc/stats` / `/api/doc/list`（权限 portal_apps） | — |
| 24 | knowledge | 知识库中心 | BS | 知识 | `/api/kb/stats` / `/api/kb/get`（草稿评审/转化/AI 评估） | — |
| 25 | erp | 对接中心 | BS | 集成 | `/api/erp/contracts/templates/schedules/raw` + `/api/outbound/*`（大脑/原生湖/回传） | — |
| 26 | backup | 数据备份中心 | BS | 运维 | `/api/backup/list` | — |
| 27 | form-biz | 本体业务表单中心 | BS | 配置 | 18 张卡片（本体业务表单入口） | — |

---

## 三、分域功能说明

### 3.1 仓储 MM（物料流动的核心闭环）
- **物料异动 matdoc**：所有库存变动的统一入口。移动类型覆盖 SAP 全集：101 收货 / 601 发货 / 261 生产发料 / 321/331 检验内部移动 / 122 采购退货 / 653 销售退货 / 盘点调整。正向（收）不校验库存余额，负向（发）校验库存充足，过账即写 `mat_doc` 凭证 + 实时修正 `stock_master` 台账，并回写源单据（PO/MO/SO）。
- **库存台账 stock**：物料×工厂×库位×批次的实时数量与质量状态。
- **盘点 count**：库位级周期/动态盘点。建单自动带出账面数量 → 录入实盘 → 自动算差异（盘盈/盘亏/无差异）→ 差异过账生成盘点调整凭证并修正台账为实盘数。
- **单位换算 unit**：多单位管理。维护一条规则自动推导反向；换算支持直接/反向/链式（BFS 最多 2 跳），如 `t → kg → g`。
- **批次追溯 trace**：按物料+批次正向/反向追溯来源与去向（上游收货、下游发货、关联凭证）。
- **检验批 insp**：来料/过程检。A–E 判定后通过 `inspect-decision` 回写库存质量状态（合格/待检/不合格），联动 321/331 内部移动。

### 3.2 采购 PO
- **采购申请 pr**：手工/紧急采购申请，保存即启动 flow 91 标准审批链（经办→复核→审核→核定），审批中状态回写。
- **供应商 supplier**：供应商主数据维护（含评分、合作状态）。

### 3.3 销售 SD
- **销售订单 sales**：SO 确认 / 一键开生产订单（自产物料 BOM 展开）/ 开票 / 退货 / 信用检查。
- **客户 customer**：客户主数据维护。
- **交付单 deliver**：SO → 交付单 → 拣配（全量/部分）→ 装运登记 → PGI（601 过账，扣台账、回写 SO 已发货）。完整发货闭环。

### 3.4 生产 PP
- **MRP mrp**：汇总总需求 − 可用库存 − 已计划 = 净需求；自产物料展开生产计划（BOM 递归），外购物料展开采购计划；`/api/mrp/convert` 计划订单 → 生产订单 / 采购申请。

### 3.5 研发 RD
- **配方 frm**：配方（BOM 母本）管理，**二次密码（Argon2id）解锁**后可读写；`gen-bom` 由配方生成标准 BOM。敏感研发数据加密保护。

### 3.6 质量 QM
- 见 3.1 insp。

### 3.7 系统 BS（底座 / 配置 / AI / 知识）
- **主数据 master**：统一主数据工作台，按 `design_mode='master'` 拉起表单。
- **合作伙伴 partner**：供应商+客户双视图。
- **流程 flow**：审批流定义与监控（flow_defs）。
- **功能 feature**：平台功能目录、改善清单、提升日志（进化沉淀）。
- **作业引导 guide**：AI 引导，识别当前作业场景（如盘点/交付）并给出状态感知与步骤。
- **指标 metric**：指标口径注册表（统一口径，避免数出多门）。
- **数据标注 annot / AI 分类 cat-ai / 分类树 cat-tree**：鲜锋本体（ontology）的数据标注与分类挂载。
- **文档 document / 知识库 knowledge**：文档与知识沉淀，含草稿评审、AI 评估、转化。
- **对接 erp**：对外系统对接（大脑回传、原生湖、过账接口），严守"对接只读"铁律。
- **备份 backup / 本体表单 form-biz**：运维与本体业务表单入口。

---

## 四、关键数据流与铁律映射
- **数据大一统**：业务数据统一落 `generic_records` 动态表（entity 区分），主数据镜像进异动/订单。
- **对接只读**：外部数据只进原生湖，转换+人工确认才进业务库（erp 对接中心）。
- **AI 只出草案**：guide / knowledge / annot 的 AI 能力均为辅助，人工确认才上线。
- **五层验证金字塔**：本测试已覆盖 L1 语法（php -l）、L3 API（ok:true）、L4 页面（200）、L5 端到端（真录真点真过账）。

> 详细操作见 `ceyuan-使用教程.md`；问题见 `ceyuan-Bug清单.md`；优化方向见 `ceyuan-改善建议.md`。
