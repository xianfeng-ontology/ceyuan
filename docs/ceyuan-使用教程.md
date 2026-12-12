# 鲜锋 · 策元（ceyuan）使用教程

> 配套 `ceyuan-能力总览.md`（功能说明）与 `ceyuan-Bug清单.md`。
> 所有截图位于 `audit-shots/`（L4 页面渲染）与 `l5-shots/`（L5 真录）。
> 登录：`https://localhost:8441` → `admin / admin123`（首次无验证码）。

---

## 0. 通用操作约定
- 左侧/顶部导航进入各 `*-center.php` 工作台。
- 列表三必有：**筛选 + 搜索 + 自然语言问数**。
- 新增/录入走页面内嵌表单或弹窗，提交即落库并刷新列表。
- 状态机驱动：单据从"草稿/待盘点/待拣配"等沿状态推进，越级操作会被后端拦截（如未拣配不能装运、未装运不能 PGI）。

---

## 1. 物料异动（MM）— `matdoc-center.php`
**用途**：所有库存收发的统一过账入口。
**步骤**：
1. 进入「物料异动」→ 点「新增/登记异动」。
2. 填凭证号、移动类型（101 收货 / 601 发货 / 261 发料 / 盘点调整…）。
3. 行项目填：物料、数量、单位、工厂、库位、批次。
4. 提交 → 生成 `mat_doc` 凭证（状态"已过账"），实时修正库存台账。
> 截图：`audit-shots/matdoc.png`（L4 渲染）、`l5-shots/matdoc.png`（L5 真录后列表）。
> ⚠️ 已知：正向移动**不校验物料主数据是否存在**（Bug B6），建议误填物料前先在主数据核对。

---

## 2. 盘点（MM）— `count-center.php`
**用途**：库位级周期/动态盘点，差异自动过账。
**步骤**（已 L5 真录全通过）：
1. 「新建盘点单」→ 选**库存地点**（如 11A4）→ 系统自动带出该库位全部台账行（账面数量）。
2. 逐行录入**实盘数量**（系统自动算差异：盘盈/盘亏/无差异）。
3. 「差异过账」→ 生成盘点调整凭证，台账修正为实盘数。
> 真录证据：建单 `PIC-20260828-002`（6 行）→ 录入（账面+5）→ 过账（凭证 2460，台账已修正）。
> 截图：`audit-shots/count.png`、`l5-shots/count.png`。

---

## 3. 采购申请（PO）— `pr-center.php`
**用途**：手工/紧急采购申请，自动启审批流。
**步骤**：
1. 「新建采购申请」→ 选物料（自动带出名称）、数量、单位、供应商、交期。
2. 提交 → 生成 `REQ-` 编号，状态"审批中"（flow 91 标准审批链已启动）。
> 真录证据：`REQ-20260828-001` 创建成功，flow_started=true。
> 截图：`audit-shots/pr.png`、`l5-shots/pr.png`。

---

## 4. 交付单（SD）— `deliver-center.php`
**用途**：SO → 交付 → 拣配 → 装运 → PGI 完整发货闭环。
**步骤**（已 L5 真录全链路通过）：
1. 「由销售订单创建交付单」→ 选 SO（未发货且无交付单）→ 行项目自动带入。
2. 「拣配确认」→ 填拣配量（≤交付量，支持部分拣配）。
3. 「装运登记」→ 填装运点/承运商/车牌/装载时间。
4. 「过账发货(PGI)」→ 生成 601 凭证，台账扣减，回写 SO"已发货"。
> 真录证据：`SO-L5TEST-002` → `DL-20260828-002`（1 行）→ 拣配 10/10 → 装运 → PGI 凭证 2474，库存扣减，SO 置已发货。
> 截图：`audit-shots/deliver.png`、`l5-shots/delivery.png`。
> ⚠️ 拦截规则（正确校验）：已发货/已关闭/已退货的 SO 不能建交付单；已存在有效交付单不能重复建单；未拣配不能装运；无已拣配行不能 PGI。

---

## 5. MRP（PP）— `mrp-center.php`
**用途**：净需求运算 + 计划订单。
**步骤**：
1. 「运行 MRP」→ 系统汇总总需求 − 可用 − 已计划 = 净需求；自产展开生产计划（BOM 递归），外购展开采购计划。
2. 在计划订单列表「转换」→ 生产订单 / 采购申请。
> 真录证据：`/api/mrp/run` 生成 3 条计划订单（生产 100 / 采购 80 / 采购 100）。
> 截图：`audit-shots/mrp.png`、`l5-shots/mrp.png`。
> ⚠️ 数据质量：部分物料主数据名称为空（如 RAW-20260814-005），MRP 列表显示空白名称（Bug B7）。

---

## 6. 单位换算（MM）— `unit-center.php`
**用途**：多单位维护与换算。
**步骤**：
1. 「新增规则」→ 源单位/目标单位/换算因子（如 1 打 = 12 个）。系统自动推导反向规则，**反向重复维护会被拦截**。
2. 「换算」→ 输入数量即时得结果（支持链式，如 `t → kg → g`）。
> 真录证据：新增「打→个(×12)」成功；换算 `2 打 = 24 个`。
> 截图：`audit-shots/unit.png`、`l5-shots/unit.png`。

---

## 7. 配方（RD）— `frm-center.php` ※ 需二次密码
**用途**：配方管理与 BOM 生成（敏感研发数据）。
**步骤**：
1. 首次进入需**二次密码（Argon2id）解锁**，解锁后 30 分钟内可读写。
2. 选配方 → 「生成标准 BOM」(`/api/frm/gen-bom`) → 写出 `bom_master`。
> ⚠️ 未解锁时页面与 API 返回空（安全设计）；解锁后正常。截图：`audit-shots/frm.png`。

---

## 8. 销售订单（SD）— `sales-center.php`
**用途**：SO 确认 / 开生产订单 / 开票 / 退货。
**步骤**：
1. 列表选 SO → 「确认」→ 状态 新建→已确认。
2. 「一键开生产订单」→ 自产物料展开 BOM 生成 MO。
3. 「开票」→ 生成 sales_invoice 并回写 SO 开票状态。
> 截图：`audit-shots/sales.png`。

---

## 9. 主数据新增（MM/PO/SD）— stock / supplier / customer
**用途**：库存、供应商、客户主数据维护。
**步骤**：进入对应中心 → 「新增」→ 填表单（下拉优先、检索辅助、关键字段必填）→ 保存即落 `stock_master` / `sup_master` / `cus_master`。
> 截图：`audit-shots/stock.png`、`audit-shots/supplier.png`、`audit-shots/customer.png`。

---

## 10. 批次追溯（MM）— `trace-center.php`
**用途**：按物料+批次正向/反向追溯。
**步骤**：输入物料编码（+批次）→ 「追溯」→ 展示上游收货、下游发货、关联凭证。
> 截图：`audit-shots/trace.png`。

---

## 11. 检验批（QM）— `insp-center.php`
**用途**：来料/过程检判定。
**步骤**：进入 → 选检验批 → 「判定(A–E)」→ `inspect-decision` 回写库存质量状态。
> ⚠️ 当前库内**无检验批数据**（Bug B8：需造数或接检验设备）；造数后可 L5 真录。

---

## 12. 系统/配置/AI 类中心（BS）
- **主数据 master** `master-center.php`、**合作伙伴 partner** `partner-center.php`、**流程 flow** `flow-center.php`、**功能 feature** `feature-center.php`、**指标 metric** `metric-center.php`、**作业引导 guide** `guide-center.php`（AI 意图识别）、**数据标注 annot** `annot-center.php`、**AI 分类 cat-ai / 分类树 cat-tree**、`document` 文档、`knowledge` 知识库、`erp` 对接、`backup` 备份、`form-biz` 本体表单。
> 均已 L4 通过，截图见 `audit-shots/`。

---

## 附：L5 真录产物索引
| 中心 | L5 截图 | 关键证据 |
|---|---|---|
| matdoc | `l5-shots/matdoc.png` | 凭证过账，台账+ |
| count | `l5-shots/count.png` | PIC-20260828-002 全链 |
| pr | `l5-shots/pr.png` | REQ-20260828-001 + 审批流 |
| delivery | `l5-shots/delivery.png` | DL-20260828-002 全链 + PGI 2474 |
| mrp | `l5-shots/mrp.png` | 3 条计划订单 |
| unit | `l5-shots/unit.png` | 打→个 + 换算 |
