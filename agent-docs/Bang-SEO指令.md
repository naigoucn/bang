# Bang 主题 · AI SEO 优化指令

使用方法：把本文件全文交给执行助手（AI）作为任务指令。AI 通过下面的接口读取现状、修改站点与文章 SEO，不需要登录 WordPress 后台，也不需要改主题文件。后台「Bang 设置 → SEO → AI Agent 优化接口」面板里可直接展开复制本指令全文。

## 安全提示

- 本指令不含 Token 明文。执行前由站长在后台生成并填入「接口信息」的 `<你的 SEO Token>`。
- SEO Token 与发布器 Token **相互独立**，也不通用；只授予站点 SEO 配置权限，禁止外传、禁止写入产物或日志。
- 收到 `401` 立即停止，提示站长检查后台开关 / 重新生成 Token，不要重试。

## 任务

对 Bang 主题站点做一轮 SEO 优化：先读取当前配置，再按本指令的规则更新站点级 SEO 字段，最后逐篇优化文章的 SEO 描述（必要时改标题 / 封面）。全部通过接口完成，改完复查一次。

## 接口信息

站点：`<站点域名>`（例如 `https://bang.ink`）

前置条件：后台「Bang 设置 → SEO → AI Agent 优化接口」必须已开启，并已生成 Token。面板里同时给出本站真实接口地址与本指令全文。

鉴权请求头（三个业务接口都用）：`X-Bang-SEO-Token: <你的 SEO Token>`
（兼容 `X-Bang-Token` 与 `Authorization: Bearer`，但请使用独立的 SEO Token。）

### 1. 读取当前 SEO

```
GET <站点域名>/wp-json/bang/v1/seo
X-Bang-SEO-Token: <你的 SEO Token>
```

返回：

```json
{
  "ok": true,
  "fields": { "seo_home_title": "text", "seo_canonical": "checkbox", "...": "..." },
  "values": { "seo_home_title": "当前值", "...": "..." },
  "tips": "..."
}
```

`fields` 说明每个字段的清洗类型，`values` 是当前值。每次修改前必须先调这个接口。

### 2. 更新站点 SEO

```
POST <站点域名>/wp-json/bang/v1/seo
X-Bang-SEO-Token: <你的 SEO Token>
Content-Type: application/json

{
  "seo_home_title": "首页标题",
  "seo_home_desc": "首页描述，60-120 字",
  "title_sep": " - ",
  "seo_keywords": "关键词1,关键词2,关键词3",
  "seo_canonical": 1,
  "seo_og": 1,
  "seo_twitter": 1,
  "seo_jsonld": 1,
  "og_default_image": "https://.../1200x630.jpg",
  "twitter_site": "@example",
  "noindex_search": 1,
  "noindex_archive": 0,
  "noindex_404": 1,
  "google_verify": "仅验证码",
  "bing_verify": "仅验证码",
  "baidu_verify": "仅验证码"
}
```

只传要改的字段，未传字段保持原值；传空字符串可以清空某个字段。

### 3. 更新单篇文章 SEO

```
POST <站点域名>/wp-json/bang/v1/seo/post
X-Bang-SEO-Token: <你的 SEO Token>
Content-Type: application/json

{
  "id": 123,
  "excerpt": "50-120 字的文章 SEO 描述",
  "title": "可选：优化后的标题",
  "featured_image": "可选：https://.../1200x630.jpg"
}
```

`id` 必填，必须是站点里已发布 / 已有的 `post` 类型文章 ID。`excerpt` 会同时写入 `post_excerpt` 与 AI 摘要字段，无论「AI 摘要」开关是否开启，前台 `meta description`、`og:description`、`twitter:description`、`JSON-LD` 都会使用它。

只传需要改的字段；`title` / `featured_image` 不打算改就整个省略。

## 站点字段规则

| 字段 | 类型 | 建议 |
| --- | --- | --- |
| `seo_home_title` | text | 20–30 字，包含站点名与核心定位；留空则用站点名称 |
| `seo_home_desc` | textarea | 60–120 字，自然包含 1–2 个核心词，不堆砌 |
| `title_sep` | text | ` - ` 或 ` \| `，全站统一 |
| `seo_keywords` | text | 5–8 个词，英文逗号分隔；主流搜索引擎已不依赖，可留空 |
| `seo_canonical` | checkbox | 建议 1 |
| `seo_og` | checkbox | 建议 1，微信 / 微博 / Facebook 分享卡片需要 |
| `seo_twitter` | checkbox | 建议 1 |
| `seo_jsonld` | checkbox | 建议 1，输出 WebSite / BlogPosting / BreadcrumbList |
| `og_default_image` | url | 无封面文章使用，1200×630 公开直链 |
| `twitter_site` | text | 形如 `@example`，没有就留空 |
| `noindex_search` | checkbox | 建议 1，搜索结果页不进索引 |
| `noindex_archive` | checkbox | 建议 0，日期 / 作者 / 标签归档；分类归档不受此项影响 |
| `noindex_404` | checkbox | 建议 1 |
| `google_verify` / `bing_verify` / `baidu_verify` | text | 只填验证码本身，不要贴完整 meta 标签；没有就别改 |

checkbox 用 `1` / `0`；URL 字段必须是公开 http(s) 直链，服务端会做安全校验。

## 文章字段规则

- `excerpt`：50–120 字中文，概括文章主旨，核心关键词自然出现 1–2 次，不堆砌、不夸张、不用 emoji。
- `title`：默认不改。只有当原标题存在明显问题（过长、无信息量、标题党）时才改，改后不超过 120 字。
- `featured_image`：默认不改。仅当文章没有封面或封面明显不合适时，从无版权图源选 1200×630 或 16:9 的公开直链替换。

## 执行步骤

### 1. 读现状

调 `GET /wp-json/bang/v1/seo`，记录 `values`。若返回 401 / 403 → 停止并提示站长检查后台开关与 Token。

### 2. 站点级优化

- 按上表逐项对照当前值。
- 只提交确实需要改的字段，不要整份覆盖。
- 验证码类字段：当前为空且站长没有提供验证码时，保持为空，不要猜。

### 3. 文章级优化

- 站长若给了文章 ID 列表：逐篇处理。
- 未给列表：先说明需要 ID 列表，或请站长确认要优化的范围；不要自行批量扫描所有文章。
- 每篇调一次 `/seo/post`，先写 `excerpt`，标题和封面按规则决定是否动。

### 4. 复查

- 再调一次 `GET /wp-json/bang/v1/seo`，确认改动已生效。
- 文章级改动可通过前台文章页 `<head>` 的 `meta description` / `og:description` 抽查 1–2 篇。

### 5. 汇报

- 站点级：改了哪些字段、改前改后值。
- 文章级：每篇 ID、链接、改了哪些字段。
- 失败项：错误码与原因。
- 不在汇报里输出 Token。

## 硬性约束

- 每次修改前必须先 GET 读现状。
- 只传白名单内字段，未知字段会被忽略。
- 不堆砌关键词，不生成低质描述，不使用 emoji。
- 只允许调用本文列出的接口，不改主题文件、不碰数据库、不修改网站其它内容。
- 不得在任何输出、日志、聊天中泄露 Token 明文。
- 收到 401 立即停止，不重试。
