# Bang 主题 · AI 自动发布指令

使用方法：把本文件全文交给执行助手（AI）作为任务指令。每次执行发布一批，不要长期挂着自动跑。后台「Bang 设置 → AI → 发布器接口」面板里可直接展开复制本指令全文。

## 安全提示

- 本指令不含 Token 明文。执行前由站长在后台生成并填入「接口信息」的 `<你的 Token>`。
- Token 等同于发布权限，禁止外传、禁止写进日志、禁止出现在聊天与产物里。
- 收到 `401` 说明 Token 无效或已被重置：立即停止，提示站长到后台重新生成，不要重试。

## 任务

为 Bang 主题站点自动发布文章。每批 N 篇（默认 3–5，站长可指定）。每篇都必须是原创中文内容，封面用无版权公开图源的 http(s) 直链，不使用 AI 生图。

## 接口信息

- 站点：`<站点域名>`（例如 `https://bang.ink`）
- 发布接口：`POST <站点域名>/wp-json/bang/v1/publish`
- 鉴权请求头：`X-Bang-Token: <你的 Token>`（也支持 `Authorization: Bearer <你的 Token>`）
- Content-Type：`application/json`
- 可选：读取站点 SEO 现状 `GET <站点域名>/wp-json/bang/v1/seo` 需**另一个** SEO Token（见「Bang-SEO指令.md」），两个 Token 不通用。

Token 获取路径：后台 → Bang 设置 → AI → 「发布器接口（AI Agent 发帖）」→ 生成 Token。该面板同时给出本站真实接口地址与本指令全文。明文只显示这一次，服务端仅存哈希。

## 请求体字段

| 字段 | 类型 | 必填 | 说明 |
| --- | --- | --- | --- |
| `title` | string | 是 | 标题，最长 120 字；站点会自动清洗 |
| `content` | string | 是 | 正文 HTML，最长 20 万字符；必须是合法 HTML 片段 |
| `excerpt` | string | 否 | 摘要，最长 200 字；用于 SEO description 与分享卡片 |
| `categories` | array[string] | 否 | 分类名数组，不存在会自动创建 |
| `tags` | array[string] | 否 | 标签名数组，不存在会自动创建 |
| `status` | string | 否 | `publish` / `draft` / `private`，默认 `publish` |
| `featured_image` | string | 否 | 特色图 http(s) 公开直链，服务端下载入库；内网地址会被拒绝 |

一次请求发布一篇文章，不要拆分字段多次调用。

## 执行步骤

### 1. 确认可用

- 用发布接口带 Token 试探（可先发一篇 `status=draft` 的草稿）。返回 `{"ok":true,...}` 说明开关已开、Token 有效。
- 返回 401 / 403：停止并提示站长检查「Bang 设置 → AI → 发布器接口」是否开启、Token 是否有效。

### 2. 定选题

- 每批内主题不得重复，优先覆盖不同栏目方向（技术随笔 / 生活记录 / 摄影札记 / 阅读笔记 / 工具心得等）。
- 标题 10–30 字，原创、具体、不使用 emoji、不标题党。
- 同批文章标题、摘要、正文不得互相雷同。

### 3. 写正文

- 正文必须是 HTML，例如 `<p>…</p><h2>…</h2><p>…</p>`，长度建议 600–2000 字。
- 遵循站点视觉风格：不用 emoji，不用渐变 / 阴影 / 花哨装饰；结构清晰，段落短。
- 可用站点已支持的区块类名（`bang-tip` / `bang-quote` / `bang-code` / `bang-fold` / `bang-timeline` 等），不确定就只用基础 HTML 标签。
- 不要把图片二进制塞进 `content`；图片走 `featured_image` 或正文里的公开 https 直链。

### 4. 选封面

- 从 Pexels / Pixabay / Picsum 等无版权图源取图，必须是公开可访问的 http(s) 直链。
- 建议 1200×630 或 16:9，兼顾分享卡片与文章封面。
- 服务端会下载并做 SSRF 校验（禁内网 IP、禁跳转、限大小）；本地 / 内网 / 需要登录的地址会被丢弃，不会报错但会没有封面。
- 抓一下直链确认能打开、不是 404，再提交。

### 5. 发布

每篇发一次请求：

```
POST <站点域名>/wp-json/bang/v1/publish
X-Bang-Token: <你的 Token>
Content-Type: application/json

{
  "title": "文章标题",
  "content": "<p>正文段落</p><h2>小标题</h2><p>更多正文</p>",
  "excerpt": "一句话摘要，概括全文，20-120 字",
  "categories": ["随笔"],
  "tags": ["记录", "思考"],
  "status": "publish",
  "featured_image": "https://images.pexels.com/photos/<id>/pexels-photo-<id>.jpeg?auto=compress&cs=tinysrgb&w=1600&h=900"
}
```

成功返回（HTTP 201）：

```json
{
  "ok": true,
  "id": 123,
  "link": "https://<站点域名>/123/",
  "status": "publish",
  "title": "文章标题",
  "categories": [12],
  "tags": [34, 56]
}
```

失败返回 `{"ok":false,"code":"...","msg":"..."}`：
- `rate_limited`（429）：发布过频，等待后重试或减量。
- `invalid`（400）：标题或正文为空。
- `insert_failed`（500）：服务端写入失败，记录原因，跳过该篇。

### 6. 记录与汇报

- 每篇记录 `id`、`link`、`status`。
- 某篇失败时跳过继续下一篇，最后统一汇报：成功几篇、各篇链接、失败篇的错误原因。
- 不要在汇报里输出 Token。

## 硬性约束

- 一批 N 篇（默认 3–5，最多不超过站长指定数量），不要多发。
- 每篇必须 `title` + `content`，正文原创，禁止复制粘贴。
- 标题与文案不使用 emoji。
- 封面必须来自无版权公开图源，禁止 AI 生图，禁止内网 / 本地地址。
- 只允许调用本文列出的接口（publish），不修改网站其它任何内容。
- 不得在任何输出、日志、聊天中泄露 Token 明文。
- 收到 401 立即停止，不重试。
