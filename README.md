# 接口开放平台（platform）

面向商户的话费、卡券、电影票、快递接口开放平台：商户预存余额，通过开放 API 下单，平台按路由规则转给供应商（卡速售、phoneBill、芒果、云洋），赚取售价差和供应商返佣。

- 后端：Hyperf 3.1 + PHP 8.4 + Swoole，本目录
- 前端：商户管理后台、系统管理后台，见 [web/README.md](web/README.md)

## 文档

| 文档 | 内容 |
|---|---|
| [docs/requirements.md](docs/requirements.md) | 需求：业务规则、资金、返佣、订单流程、功能清单 |
| [docs/database-design.md](docs/database-design.md) | 数据库设计（表结构以 `migrations/` 为准） |
| [docs/modules.md](docs/modules.md) | 模块设计与开发进度 |
| [docs/suppliers/](docs/suppliers/) | 卡速售、phoneBill、云洋、芒果接口要点 |

## 本地开发

本机不装 PHP，所有 PHP 命令都在 Docker 容器 `pf` 里执行。MySQL / Redis 在局域网服务器上，连接信息写在 `.env`（从 `.env.example` 复制）。

```bash
docker compose up -d                                   # 启动，HTTP 端口 9501
docker compose restart                                 # 改完代码后重启生效（Swoole 常驻内存）
docker exec pf php bin/hyperf.php migrate              # 执行数据库迁移
docker exec pf php bin/hyperf.php admin:sync-permissions  # 同步后台权限项（新增权限后执行）
docker exec pf php bin/hyperf.php admin:create         # 创建后台管理员账号
docker exec pf php bin/hyperf.php admin:set-mobile --username=admin --mobile=13800000000  # 设置管理员手机号（启用短信后登录验证码发到这里）
docker exec pf composer test                           # 全部测试
docker exec pf composer analyse                        # 静态分析
```

编码规范、测试写法等见 [.claude/skills/hyperf-conventions/SKILL.md](.claude/skills/hyperf-conventions/SKILL.md)。

## 部署要点

- `.env` 必须配置 `APP_ENCRYPTION_KEY`、`MERCHANT_JWT_SECRET`、`ADMIN_JWT_SECRET`，`DB_CHARSET=utf8mb4`
- 短信（找回密码、登录 / 重置密钥验证码）在后台「系统设置 - 短信配置」里填，不再读 `.env` 的 `ALIYUN_SMS_*`。启用前先给管理员设好手机号，否则启用后登不上（`admin:set-mobile` 兜底）
- `SUPPLIER_NOTIFY_BASE_URL`：供应商能访问到的平台公网地址，不配则收不到供应商回调
- 确认容器里有 `crontab-dispatcher` 和 `async-queue` 两个进程，否则定时任务和异步下单不执行
- 放在 nginx 等反向代理后面时，要配 `OPEN_API_TRUSTED_PROXIES`，否则后端拿到的是代理的 IP。商户 IP 白名单和操作日志里的 IP 都会跟着出错。
  - 填直接连后端的那一层代理的地址，逗号分隔，支持 CIDR。
  - nginx 和后端在同一台机器、后端跑在 Docker 里（端口映射）时，后端看到的是 Docker 网关地址，填 `127.0.0.1,172.16.0.0/12`。
  - nginx 转发时要带上 `proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;`。后端只认这个头，不认 `X-Real-IP`。
  - 前面还有 CDN 或负载均衡时，把它们的回源 IP 段也加进去。
