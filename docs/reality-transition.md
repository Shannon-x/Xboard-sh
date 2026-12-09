# 临时更换 REALITY 目标站：上线与整套撤回

**这是临时措施。** 目的是让 1.5x/3x（`*.ai00.de`）节点的 REALITY 握手不再全部回落到新加坡 sggo（`中转:8443 → sggo:8444`，sggo CPU 跑满），改用 `d1.awsstatic.com:443`。旧名字、443 入口和 `relay443.map` 全程保留不动，以后按本文第二部分整套撤回。

涉及三处代码（都要先合并）：

| 代码 | 改动 | 字段为空时 |
|---|---|---|
| gemini（sufe-node-rust #56） | 节点认 `extra_names` 里的名字，各自转给自己的 dest；名单外的 SNI 直接关闭，不连任何目标站 | 与现在一字不差 |
| V2bX（#33） | 同上，用本机按 SNI 分流的小转发当 Xray 的 Dest | 生成的 Xray 配置不变 |
| 面板（本 PR） | `reality_settings.extra_names` 只下发给节点；`reality:transition` 命令 | 下发给节点的配置里没有这个键 |

## 一、上线（每步之前都要先问过）

1. **升级节点后端。** 所有跑 ai00 节点的机器换成含 #56 的 gemini、含 #33 的 V2bX。升级时节点会断几秒。
   - gemini 拒绝不认识的字段。**面板绝不能在升级完成前下发 `extra_names`**，没升级的 gemini 会整份配置加载失败。
   - V2bX 用 sing 内核的节点收到 `extra_names` 会报错，不会悄悄只认新名字。
2. **加中转新端口规则。** 在 NyanPass 组 1 里，对每条 32000–32099 的 443 专用规则，复制一条监听 `330NN`、目标相同的规则。
   - 新规则名统一加前缀 `tmp-awss-`，方便一次暂停或删除。
   - 新规则直接对外，**不开**「接收 PROXY 协议」。发给落地机的方式（是否带 PROXY 头）照原规则抄。
   - AWS 安全组、nft（只挡 32000–32099）、aws-ny 脚本都不用改。
   - 先用一个节点从外面测：连 `中转IP:330NN`，SNI 为 `d1.awsstatic.com`。
3. **生成端口表。** 从 `aws-ny/relay443.map` 把每行「前缀 320NN」写成 `{"前缀.ai00.de": 330NN}`，存为 `ports.json`。
4. **面板预览，然后执行：**

   ```bash
   php artisan reality:transition apply --new-name=d1.awsstatic.com --ports=/path/ports.json
   php artisan reality:transition apply --new-name=d1.awsstatic.com --ports=/path/ports.json --apply
   ```

   这一步会改：
   - 订阅端口：443 → 330NN。
   - `server_name`：旧名字 → d1.awsstatic.com，目标端口 443。
   - `extra_names`：加上 `[{旧名字, 旧名字:8443}]`。

   备份写在 `storage/app/reality-transition/apply-*.json`，**后面两步都要用它**。
5. **结果：**
   - 没刷新订阅的人：仍然走 443 + 旧名字 → 落地机按旧名字回落到 sggo，照常可用。
   - 刷新了订阅的人（Clash 类约 24 小时一次）：走 330NN + d1.awsstatic.com，回落到 AWS，不再经过 sggo。
   - sggo 负载随刷新逐步下降。

## 二、整套撤回（客户无感的顺序）

1. **面板切回：**

   ```bash
   php artisan reality:transition revert --from=storage/app/reality-transition/apply-XXXX.json [--apply]
   ```

   这一步会改：
   - 订阅：回到旧名字 + 443 + 原目标端口。
   - `extra_names`：改成 `[{d1.awsstatic.com, d1.awsstatic.com:443}]`。

   已经拿到新订阅的人仍走 330NN + 新名字，照常可用。从这时起 sggo 负载会回升。
2. **等客户端都刷新订阅，建议 2–4 周。** 期间 330NN 规则和节点后端都不要动。可以在落地机上看还有没有 SNI 为 d1.awsstatic.com 的连接，再决定。
3. **去掉过渡字段：**

   ```bash
   php artisan reality:transition cleanup --from=同一个 apply 备份 [--apply]
   ```

   节点回到只认一个名字，配置与过渡前一样。
4. **暂停、再删除中转上所有 `tmp-awss-` 前缀的 330NN 规则。** 必须在 cleanup 之后。
5. **（可选）节点后端换回旧版本。** 新版本在字段为空时行为不变，不换也行。

**不要做的事：**
- 不要直接把面板库恢复成 apply 之前的样子。已刷新订阅的人会立刻断，正确做法是先 `revert`。
- 不要在 `cleanup` 之前删 330NN 规则。

## 三、出事时

- **新名字这条路不通**（例如 AWS 拒绝、被墙）：马上 `revert`。旧名字从头到尾都在，所以只影响已刷新订阅的人，他们会在下次刷新后恢复。
- **个别节点要单独处理**：在 `ports.json` 里只放它，或者手动编辑 apply 备份文件只留它，再跑 `revert` / `cleanup`。
- **在后台编辑节点**：后台表单不带 `extra_names`，保存时会沿用库里的值，不会清掉。
