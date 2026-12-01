# G1 写迁移第 1 张：field_mappings（2026-10-27）

> 从"写点最少"的表开始（2 处写），把**写**也搬进策元。这是 G1 第一次动"写"而不是只动"读"。

---

## 一、新建写入通路

**服务端** `ceyuan/routes/ref_write.php`：`POST /api/ref/write`

| 纪律 | 实现 |
|---|---|
| 表白名单 | 当前只放 `field_mappings`（后续按表逐个加，不预开放） |
| 列白名单 | 10 列（source/source_desc/target_table/target_field/confidence/note/status/contract_id/confirmed_by/confirmed_at） |
| 鉴权 | 登录会话（admin/developer）**或** EngineAuth 签名 |
| 动作 | 只允许 `insert` / `update`（**不提供 delete**，删除仍走人工） |
| 幂等 | insert 支持 `dedupe:[列...]`，命中返回既有 id |
| 条件写 | update 支持 `require:{status:'proposed'}`（乐观锁，防重复确认） |
| 审计 | 每次写落 `operation_log`（`ref_write_insert` / `ref_write_update`） |

**客户端** `xianfeng|zhiwei/core/RefWriteService.php`：签名 POST，失败返回 `null`。

---

## 二、改了哪三处（`app/Services/IntegrationBrainService.php`）

| 位置 | 原来 | 现在 |
|---|---|---|
| 生成映射（INSERT proposed） | 直接 INSERT 本地 | **先写策元**（失败降级本地 + `error_log`） |
| 人工确认（UPDATE confirmed） | 直接 UPDATE 本地 | **先写策元**（带 `require status=proposed` 乐观锁） |
| 映射字典（SELECT confirmed） | 读本地 | **先读策元**（RefReadService），失败降级本地 |

---

## 三、实测（真调，不是看代码）

```
RefWriteService::insert('field_mappings', {...}, dedupe=[source,target_table,target_field])
  → id=132                      （写入策元）
重复 insert（同样 dedupe）
  → id=132                      （幂等，未产生第二行）
RefWriteService::update(132, {status:confirmed,...}, require={status:proposed})
  → affected=1                  （条件写生效）
策元侧： #132 G1_TEST_SRC -> materials.matnr  status=confirmed  by=g1test
本地侧： xianfeng field_mappings 该行 = 0   （**写没有落本地**）
读路径： RefReadService::read('field_mappings', status=confirmed) → 85 行（来自策元）
```

测试行已清理（0 行残留）。

---

## 四、踩到一个坑（已修，值得记）

第一次补丁是**分段替换**：`$ins` 的声明块替换成功了，但执行块 `$ins->execute(...)` 没匹配上
⇒ 变成 **`$ins` 已是 null，却仍然 `$ins->execute()`** —— 一旦走到那条路径就是 **Fatal error**。
`php -l` 查不出来（语法合法），只有"看残留模式"才能发现（`grep '$ins->execute'` 应为空）。

> 教训：**多段补丁必须一次验完"声明-执行-返回"三件都换到**，并补一条"旧模式残留=0"的检查。

---

## 五、当前 G1

```
母本类仍有重复副本：22 张（其中 field_mappings 已切读写、等观察期删本地 107 行）
```

| 表 | 写迁移状态 |
|---|---|
| `field_mappings` | ✅ **读+写已切**（观察期至 11-03） |
| `orgs`(4 写) / `agent_defs`(4) / `ontology_nodes`(6) / `flow_edges`(7) / `report_meta`(9) / `app_tabs`(9) / `org_roles`(10) / `integration_contracts`(6) | ⬜ 待迁 |

---

## 六、回归

三引擎 `verify2`（L1+L2+L3+L4）：**PASS=13 / FAIL=0 / SKIP=2 ×3**

---

## 七、下一步

1. `orgs` / `org_roles`（组织与角色，4/10 写）—— 与 `orgs` 同属组织域，一起迁更省事；
2. `agent_defs`（4 写）—— Agent 定义母本本就该在策元（宪法 T1）；
3. 11-03 观察期满，删 `field_mappings` 在鲜锋/智味的本地副本（各 107 行）。
