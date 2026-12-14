# Base Med 前端单服务器部署适配说明

版本：v1.0 | 日期：2026-12-11 | 适用对象：前端开发人员

## 1. 背景与目标

项目由双服务器部署调整为单台阿里云服务器部署，Vue 前端与 Laravel 后端均迁移至现有宝塔服务器，保留独立子域名、Nginx 反向代理和已配置的 SSL 证书。

| 项目 | 最终配置 |
|---|---|
| 前端域名 | https://www.xinyueyishuwang.com |
| 后端域名 | https://api.xinyueyishuwang.com |
| 前端内部监听 | 127.0.0.1:8090 |
| 后端内部监听 | 127.0.0.1:8010 |
| 前端构建产物 | dist/ |
| 建议部署目录 | /www/wwwroot/base-med/frontend/dist |

浏览器通过 www 域名加载前端，通过 api 域名调用后端；两个域名由宝塔分别反向代理至本机服务。浏览器不得直接请求本机内部端口。

## 2. 必须修改：生产环境变量

检查 `.env.production`，将现有相对 API 地址调整为后端 HTTPS 域名：

```dotenv
VITE_API_BASE_URL=https://api.xinyueyishuwang.com
```

上述示例假定业务请求路径已经包含 `/api`。如果统一请求封装的业务路径不包含 `/api`，则应使用 `https://api.xinyueyishuwang.com/api`，以实际 Laravel 路由为准。

保留 `.env.development` 和 Vite 开发代理，不影响原有本地开发流程。检查 `.env.production.local`、构建脚本及 CI 环境变量是否覆盖生产配置。不得将密钥写入 `VITE_` 环境变量，因为其值会进入浏览器构建产物。

## 3. 必须检查：统一请求封装

检查 Axios、Fetch 及其他 HTTP 客户端是否统一读取生产环境变量。示例（不是要求重写现有封装）：

```javascript
const request = axios.create({
  baseURL: import.meta.env.VITE_API_BASE_URL,
  timeout: 30000
})
```

假设接口路径为 `/api/login`，最终请求应为 `https://api.xinyueyishuwang.com/api/login`。该接口仅为示例，实际以项目路由为准。

- 避免 `/api/api/`、遗漏 `/api/` 或错误斜杠拼接。
- 保留现有请求拦截器、Token、错误处理、超时及重试机制。
- 检查绕过统一封装的上传、下载、流式请求等调用。
- 不得将 `127.0.0.1:8010` 或服务器 IP 作为浏览器 API 地址。

## 4. 必须检查：旧服务器地址及资源链接

全局搜索以下关键字（包含源码、环境变量、配置文件、构建脚本）：

```text
192.166.101.23
47.108.175.101
ai.bygpu.com
58023
6327
8010
8090
localhost
127.0.0.1
http://
xinyueyushuwang.com
```

注意正确域名拼写为 `xinyueyishuwang.com`，不是 `xinyueyushuwang.com`。

逐项确认旧地址用途，不允许无差别全局替换。开发代理、仍在使用的第三方服务、独立 AI/GPU 服务及合法外部资源应保留。重点检查：

- 登录、业务 API、文件上传下载及导出。
- 图片、视频、附件等资源 URL；相对资源路径应按实际资源所属服务解析，不能一律拼接 API 域名。
- SSE、WebSocket（如使用）：检查 HTTPS/WSS、鉴权及流式响应是否正常。
- 后端返回的旧绝对 URL：记录问题并交后端处理，不通过前端盲目字符串替换掩盖数据问题。

## 5. 按需修改：H5 分享地址

现有生产配置曾指向 `http://ai.bygpu.com:58023`。先确认 H5 页面是否属于当前 Vue 项目、是否已经迁移及实际路由。

若确认 H5 由当前 www 站点提供，可调整为：

```dotenv
VITE_H5_BASE_URL=https://www.xinyueyishuwang.com
```

如果 H5 独立部署，则保留或改为其真实 HTTPS 地址。验证分享链接、二维码、移动端访问及直接打开分享页面。不要在未确认 H5 归属前修改。

## 6. 必须检查：跨域及认证

www 与 api 即使位于同一台服务器，仍属于不同浏览器源。

- JWT/Bearer Token：保留现有 Authorization 请求头及刷新机制，不无故启用 `withCredentials`。
- Cookie/Session/Sanctum：按现有认证方式检查 `withCredentials`、CSRF Token 及跨域 Cookie 配置；与后端协同验证，不擅自切换认证方式。
- 后端需允许来源 `https://www.xinyueyishuwang.com`，正确处理 OPTIONS 预检及必要请求头。前端无法单独解决服务端 CORS 问题。
- 检查 HTTPS 页面是否仍调用 HTTP 资源，避免 Mixed Content。

## 7. 构建与部署交付

检查 Vite `base`（根域名部署通常为 `/`）、Vue Router history base、静态资源路径及生产构建配置。保持现有路由模式，不因迁移擅自修改业务路由。

使用项目现有包管理器和锁文件安装依赖。若使用 npm 且存在 package-lock.json：

```bash
npm ci
npm run build
```

如使用 pnpm/yarn，则使用对应锁文件及项目构建命令。Node.js 版本以项目要求为准。

交付完整 `dist/` 构建产物及修改后的源码，不提交 node_modules、真实密钥或敏感环境文件。部署前备份旧 dist，便于回滚。

### 部署人员协作配置（供参考）

前端生产服务应使用 Nginx 托管静态产物，不使用 Vite 开发服务器或 preview 作为长期生产服务。内部 Nginx 示例：

```nginx
server {
    listen 127.0.0.1:8090;
    server_name localhost;
    root /www/wwwroot/base-med/frontend/dist;
    index index.html;

    location / {
        try_files $uri $uri/ /index.html;
    }
}
```

该目录为建议值，以实际部署路径为准。由部署人员配置宝塔 www 站点反向代理至 `http://127.0.0.1:8090`，api 站点代理至 `http://127.0.0.1:8010`。保留现有 DNS 与 SSL。无需前端人员重复配置宝塔。

旧前端 Nginx 的 `/api/` 同域代理可暂时保留用于回滚，确认所有生产请求已切换至 API 子域名后再由部署人员决定是否移除。

## 8. 验收清单

- [ ] 生产构建成功，无新增构建错误。
- [ ] www HTTPS 首页正常加载，JS/CSS 无 404。
- [ ] Vue 子路由直接访问和刷新正常。
- [ ] 浏览器 Network 中业务 API 指向正确 api HTTPS 域名，无重复 `/api`。
- [ ] 登录、退出、登录态恢复及核心业务功能正常。
- [ ] 无 CORS、Mixed Content 或证书错误。
- [ ] 上传、下载、图片、视频等资源正常（按实际功能验证）。
- [ ] H5 分享、SSE、WebSocket 等功能正常（如使用）。
- [ ] 原开发环境仍可正常运行。
- [ ] 构建产物不存在不应保留的旧服务器地址。

## 9. 交付反馈要求

请提交修改文件清单、配置修改前后对照、构建结果、验收结果、完整 dist 产物，以及需要后端或部署人员配合解决的问题。未测试的项目标明未验证，不得直接标记通过。

## 10. 修改边界与待确认项

本次仅进行部署适配，不重构 UI、业务逻辑、接口协议或认证机制。当前方案依据已提供的部署信息编写，未直接审查项目源码；实际 Axios 路径、包管理器、Node 版本、认证方式、H5 归属及外部服务依赖须由前端人员检查确认。部署目录为建议值，内部端口沿用原有配置。
