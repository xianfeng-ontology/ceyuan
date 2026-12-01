# 物料异动 测试结果

> 引擎：ceyuan ｜ 页面：matdoc-center.php ｜ API：/api/matdoc/*
> 测试时间：2026-08-27 09:1x ｜ 测试人：小八（WorkBuddy）｜ 账号：admin
> 测试手法：Playwright 登录态驱动（drive.js），浏览器真实录入 + 关键节点截图 + API 抓取

## 1. 测试环境
- 服务地址：https://localhost:8441（HTTPS，自签证书本机已信任）
- 浏览器：Playwright Chromium 1440×900（headless，带 admin 登录态）
- 数据库：ceyuan.db（L5 落库校验用 db_check.php）
- 驱动：`~/.workbuddy/skills/sys-test-tutorial/scripts/drive.js`

## 2. 前置主数据
- 本次走「🧾 登记物料异动（保存即过账）」手动路径，**不依赖采购/生产/销售订单**。
- 物料编码 `MAT-ORG-TOMATO-1KG` 直接作为异动物料传入（平台手动过账不强制物料主数据已存在，属宽松设计，见问题清单）。

## 3. 模拟数据（真实业务样例）
| 字段 | 值 | 说明 |
|---|---|---|
| 凭证号 iDoc | 4900000127 | 真实感物料凭证号 |
| 移动代码 iCode | 101-收货 | 入库+ |
| 物料 iMat | MAT-ORG-TOMATO-1KG | 鲜锋有机番茄酱（1kg） |
| 数量 iQty | 120 | kg |
| 单位 iUnit | kg | |
| 库存地点 iLoc | 11A4 | 主仓库位 |
| 批次 iBatch | 20260827-A01 | 到货批次 |
| 备注 iNote | 测试·鲜锋有机番茄酱采购收货 | |

## 4. 测试步骤与结果
| # | 步骤 | 截图 | 实际结果 | 断言 |
|---|---|---|---|---|
| 1 | 进入物料异动页面 | ![](screenshots/matdoc-entry-01.png) | 页面 200，含订单联动/逆向/手动登记/凭证流水/库存台账各面板 | L4 ✅ |
| 2 | 填写异动并选择移动类型 | ![](screenshots/matdoc-fill-01.png) | 8 个字段填入真实样例，iCode=101-收货、iUnit=kg | — |
| 3 | 点「登记并过账」 | ![](screenshots/matdoc-submit-01.png) | #msg 显示「✅ 凭证已登记并过账」 | L3 ✅ |
| 4 | 凭证流水刷新 | ![](screenshots/matdoc-list-01.png) | 列表首行出现 4900000127（code MTD-20260827-127，状态 已过账） | L5 ✅ |
| 5 | 库存台账联动 | ![](screenshots/matdoc-link-01.png) | 库存台账出现 MAT-ORG-TOMATO-1KG @ 11A4/20260827-A01 余额 120 | L5 ✅ |
| 6 | API 校验 | ![](screenshots/matdoc-result-01.png) | `GET /api/matdoc/list` → 200, `ok:true`, 首行即本条 | L3 ✅ |

## 5. API 响应（节选）
```json
{
  "ok": true,
  "rows": [
    {
      "id": 2449,
      "code": "MTD-20260827-127",
      "materialdocument": "4900000127",
      "goodsmovementcode": "101-收货",
      "movementname": "收货",
      "documentdate": "2026-08-27",
      "createdbyuser": "admin",
      "items": 1,
      "text": "测试·鲜锋有机番茄酱采购收货",
      "status": "已过账"
    }
  ]
}
```

## 6. 问题清单
- [ ] ⚠️ 手动过账（/api/matdoc/post）**不校验物料主数据是否存在**：用任意物料编码即可过账并产生库存。生产环境建议加主数据存在性校验（对接只读前提下，物料编码应已存在于物料主数据）。
- [ ] 🔸 页面加载时有 2 条 `404 (Not Found)` 控制台错误（疑似某项静态资源缺失），不影响核心功能；建议排查具体资源路径。
- （其余核心链路通过）

## 7. 结论
**通过**。核心链路 L3(API ok:true) / L4(页面 200) / L5(凭证落库且状态"已过账"、库存台账联动更新) 全部验证通过；浏览器真实录入 + 6 张关键节点截图已留存，可用于教程编写。
