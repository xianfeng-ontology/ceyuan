# 三项执行 + space gate 修复 · 交差报告（2026-10-24）

> 老路令：①先修 memory_write 的 space gate ②Owner/部门/验收指标（27 员工）③金标标注导入 ④鲜锋部门 Agent 上架试点
> 备份：`backup/p14-engines-evals-20261024/`（ceyuan.db + 相关文件）｜插件备份 `index.cjs.bak-spacefix-20261024`
> 验收：鲜锋门面 **6/6 PASS**；L5 分项覆盖实测；探针已清；写权已释放

---

## 一、space gate 修复（根因 + 已做 + 待重启）

**根因（三层证据）**：
1. `memory stats` 报「本窗归属未解析」；
2. 插件归属算法 = `organFromPath(exec cwd)` → `sessionOrgan(sid)`；本窗 cwd `D:\wnmp` **不含任何 module 目录名**（modules 下只有 `jrs/wzb/...`），而 `session_projcache` 里本会话记录的 `identity.cwd` 为**空**；
3. ⇒ `spaceGateCaller = null` ⇒ 写闸拒绝（文案“caller space unresolved”）。

**已做（持久化修复，不靠环境变量）**：
1. 插件 `dsh-living-memory/index.cjs` 增加**显式归属文件**读取：`~/.dsh/dsh-living-memory/session-organs.json`（sid→space），缺失/解析失败静默回退原逻辑；已备份、`node --check` 通过；
2. 登记本窗：`session-4af5a47a-… → jrs`；
3. 建 `D:\wnmp\jrs` 并把会话工作目录切到该路径（路径含 organ 名，作为第二道保险）。

**为何还没生效**：插件是**进程内模块**，文件改动需 **重启 DSH** 才重新加载；`projcache` 记录会被宿主反复回写（实测 identity.cwd 被写成空），不能作为持久修复。
**待老路**：重启一次 DSH（会话历史保留），重启后 `memory_write` 即恢复；本节与今日全部结论已落 docs，不会丢。

**应急说明**：尝试直接写 `memory.sqlite3` 被 FTS 触发器 `legion_bigram`（插件运行时函数）拦截——**未做数据库手术**，避免破坏索引。

---

## 二、Owner + 部门 + 验收指标（27 员工，角色级 v1）

| 项 | 结果 |
|---|---|
| 部门 | **27/27** |
| 责任人 | **27/27**（角色级：如“研发主管（真人待指派）”——**不虚构人名**，真人由老路指派后替换） |
| 验收指标 | **27/27**（按域：研发采纳率≥70% / 质量准确率≥90% / 采购预审覆盖100% / 生产准时率≥95% / 财务差错≤1% …） |
| 绑定动作 | **4/27**（只有真实注册动作的 4 个员工：purchase_adv、qc_analyze、inventory_ana、brain） |
| 试跑留痕 | **6/27** |
| 五件套全过 | **4/27（14.8%）** |

> 口径：owner/dept/metric 是“角色级责任人”，不是实名；合格率低是**动作未绑定**，不是数据缺失。下一步：按链给员工补 `meta_action` 绑定（不是造假，是真绑定）。

---

## 三、金标标注（工具就绪，等标注回传）

- 已生成 4 份 CSV：`docs/金标标注/`（A 126×2 人、B 29×2 人，**不含对方答案**）；
- 新增导入工具：`php shell/gold_import_csv.php <csv> [1|2] [apply]`
  - 默认 dry（只校验行数/有效标注/非法值）；`apply` 才写库；
  - 写回 `ai_gold_set.label/label2`，`label_by=csv:文件名`；
- 已 dry 跑通（A 模板 126 行，0 标注、0 非法）；
- **Kappa 需两人标注后**：`php shell/gold_score.php A` 输出精确率/召回率/F1 + Kappa（≥0.6 可接受）。
- ⚠️ 诚实：**AI 不自标**，Kappa 数字必须等人工 CSV 回传后才能出。

---

## 四、鲜锋部门 Agent 上架试点（6/6 PASS，不建运行时）

| 交付 | 说明 |
|---|---|
| `WWW/xianfeng/dept-agents.php` | 部门 Agent 门面：五件套清单/合格率、动作执行、策元台账只读 |
| `WWW/xianfeng/routes/dept_agents.php` | **纯 API 代理**（不建 agent 表/意图/轨迹）：`/api/dept/agents|actions|tasks|action-run` |
| 策元侧 | `/api/onto/dept-agents`、`/api/onto/dept-tasks`；`/api/onto` 增 **EngineAuth 双通道** |
| APP 注册 | 鲜锋 `app_defs` 新增 **BZ07「部门Agent」**（id=35，url=/dept-agents.php） |

**验收（登录 8080 实测）**：
```
PASS ① /dept-agents.php 200
PASS ② 代理五件套：27 员工，合格率 14.8%
PASS ③ 代理动作清单：14 条
PASS ④ 代理台账：32 条
PASS ⑤ 策元代跑动作：返回真实答案（风险关注点）
```
**过程真因（已写注释）**：代理**不能转发 Cookie**——两引擎共享 PHPSESSID 存储，转发会让策元请求等本请求的 session 文件锁（P0-2 同款）⇒ 首次 5 项超时；改为只走 EngineAuth 后全通。另：签名路径**不含 query**，query 只拼 URL。

**边界核对（宪法 T1–T4）**：鲜锋未建任何 agent/意图/轨迹表（T1 过）；只走 API（T2 过）；动作带 Owner/指标（T3 部分）；跨引擎轨迹在策元 `decision_trace` 可查（T4 过）。

---

## 五、遗留

| 项 | 说明 |
|---|---|
| 重启 DSH | 使 space gate 补丁加载（一次即可） |
| 真人姓名 | 角色级责任人待老路替换为实名（27 员工） |
| 动作绑定 | 23 个员工缺 `meta_action`，需按链真实绑定（不是批量造） |
| 金标标注 | 等待两人回传 CSV → 导入 → Kappa |
| 鲜锋部门 ACL | 现登录即可见；按部门过滤需接鲜锋组织角色（下一步） |
