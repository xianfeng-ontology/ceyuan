# G1 写迁移第 2 张：agent_defs（2026-10-27）

> 宪法 T1 原文：「鲜锋自建 `agent_defs` 表 → 违规」。本轮把 Agent 定义的**读+写**全部收回策元。

---

## 一、做了什么

| 面 | 改动 |
|---|---|
| 服务端 `routes/ref_write.php` | 新增 `agent_defs` 表白名单（23 列）+ 新增 **`delete` 动作**（带审计 `ref_write_delete`） |
| 服务端 `routes/ref_read.php` | 新增 `agent_defs` 读白名单（23 列） |
| 客户端 `RefWriteService` | 新增 `delete($table,$id)` |
| `xianfeng|zhiwei/routes/agents.php` | 5 处迁移：**列表读 / 新增 / 更新 / 启停 / 删除** |

统一策略：**先走策元 → 失败降级本地 + `error_log` 留痕**（迁移期业务不断，观察期后删副本）。

---

## 二、实测（真调 5 条链路）

| 链路 | 结果 |
|---|---|
| 新增（鲜锋 API） | `{"ok":true,"id":28}` ⇒ 策元 `#28 g1_test_agent`，**鲜锋本地 0 行** |
| 列表读 | `count=28`，命中新员工（**读的是策元**） |
| 更新 | `{"ok":true}` ⇒ 策元 `#28` 名字已改 |
| 启停 | `enabled 1→0→1`（两次 toggle 都正确翻转） |
| 删除 | `{"ok":true}` ⇒ 策元 0 行、本地 0 行 |
| 残留 | `agent_defs` 总数回到 **27**（测试员工已清） |

---

## 三、修掉一个真 bug（自己写的迁移差点埋雷）

第一版 toggle 只把**写**迁到策元，**读当前状态**还读本地：
```
本地副本是空的 ⇒ 读出来永远是 0 ⇒ 每次 toggle 都"变成 1"，永远关不掉
```
第一次实测：`toggle → {"enabled":1}`（其实是翻不动）。

**修法**：当前状态也先读母本（`RefReadService::read('agent_defs', ['id'=>$id])`），读不到才回落本地。
修后实测：`1 → 0 → 1`，正常翻转。

> 教训：**迁移一个"读写成对"的状态机（启停/置位），只迁写不迁"读当前值"= 只能往一个方向走。**

---

## 四、当前 G1

| 表 | 状态 |
|---|---|
| `glossary` / `kb_entry`(智味) | ✅ 已删本地副本（零运行期读写） |
| `release_notes` | ✅ 读已切（观察期至 11-03） |
| `field_mappings` | ✅ 读+写已切（观察期至 11-03） |
| **`agent_defs`** | ✅ **读+写已切（观察期至 11-03）** |
| `orgs`(4 写) / `org_roles`(10) / `ontology_nodes`(6) / `flow_edges`(7) / `report_meta`(9) / `app_tabs`(9) / `integration_contracts`(6) | ⬜ 待迁 |

实时口径（`g1_live.php`）：母本类仍有重复副本的表里，**agent_defs 的本地副本仍在**（鲜锋/智味各 26 行），等观察期满删。

---

## 五、回归

三引擎 `verify2`（L1+L2+L3+L4）：**PASS=13 / FAIL=0 / SKIP=2 ×3**

---

## 六、下一步

1. `integration_contracts`（6 写）—— 集成契约，母本本就该在策元；
2. `flow_edges`（7 写）—— 流程图的边（流程母本在策元）；
3. `report_meta`（9 写）—— 报表定义（刚做过发布收口，正热）；
4. 11-03 观察期满：删 `field_mappings` / `agent_defs` / `release_notes` 的本地副本。
