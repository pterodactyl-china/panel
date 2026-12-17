# Pterodactyl 面板 Docker 镜像

该镜像包含 PHP 8.4、Nginx、队列 Worker、受监管的调度器，以及带生产依赖的 Composer。Node 仅用于构建前端资源。即使使用 `--no-dev` 也包含 Scribe 及其必需依赖，因此 API 属性和文档命令仍可正常工作。

## 安装与升级

使用 `docker-compose.example.yml` 作为 Compose 文件。启动前请设置数据库密码、应用 URL 和邮件配置。生产环境升级时请使用带版本号的镜像标签或 digest。

先启动依赖服务，然后以显式发布步骤运行迁移：

```sh
docker compose up -d --wait database cache
docker compose run --rm panel php artisan migrate --seed --force --isolated=1 --no-interaction
docker compose up -d --wait panel
docker compose exec panel php artisan p:user:make
```

升级时，请备份数据库和 `/app/var/.env`，拉取所选镜像，停止面板，运行一次迁移命令，然后重新启动面板。迁移和 Seeder 不会在容器启动时自动运行。迁移失败或并发迁移冲突会以非零状态退出；请在启动新版本前解决。隔离锁需要使用示例中配置的共享 Redis 缓存。

应用命令也可以通过 `docker exec` 执行，或通过镜像入口点以 `docker run IMAGE php artisan ...` 执行。一次性命令不会启动 Web 服务或申请证书。

## 持久化数据与密钥

| 容器路径 | 用途 |
| --- | --- |
| `/app/var` | 应用密钥、Hashids 盐以及可选的 `.env` 自定义文件 |
| `/etc/nginx/http.d` | Nginx 配置 |
| `/etc/letsencrypt` | 证书与续期配置 |
| `/app/storage/logs` | 应用日志和计划任务日志 |
| `/app/extensions` | 已安装的扩展 |
| `/app/public/assets/extensions` | 已发布的扩展浏览器资源；需与已安装扩展一起持久化 |

首次启动时，如果 `/app/var/.env` 不存在，会原子创建该文件并生成加密随机密钥。环境变量会覆盖文件中的值。提供的 `APP_KEY` 和 `HASHIDS_SALT` 会在首次创建时持久化保存。请在升级过程中保持这些值稳定；丢失应用密钥会导致已有加密数据无法解密。容器日志永远不会打印这些密钥。

所有副本必须使用相同的 `APP_KEY`、`HASHIDS_SALT`、数据库、Redis 和扩展文件。除一个副本外，其余副本请设置 `SCHEDULER_ENABLED=false`，以避免重复执行计划任务。持久化文件系统必须支持文件锁和 Unix 所有权。应用命令默认以 root 运行；在合适的情况下，日常应用维护请使用 `docker compose exec --user nginx panel ...`。

## 环境变量

| 变量 | 用途 / 默认值 |
| --- | --- |
| `APP_URL` | 公开 URL，包含协议 |
| `APP_TIMEZONE` | 应用时区，默认 `Asia/Shanghai` |
| `TZ` | 容器系统时区，默认 `Asia/Shanghai` |
| `APP_KEY`, `HASHIDS_SALT` | 稳定的共享密钥；不存在时在首次启动生成 |
| `APP_ENV` / `APP_DEBUG` | 镜像默认值：`production` / `false` |
| `APP_ENVIRONMENT_ONLY` | 设为 `true` 时通过环境变量管理应用设置 |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | MySQL/MariaDB 连接 |
| `CACHE_STORE`, `SESSION_DRIVER`, `QUEUE_CONNECTION` | 示例部署中使用 `redis` |
| `SESSION_CONNECTION` | 设为 `sessions` 以使用独立的 Redis Session 数据库 |
| `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD` | 共享 Redis 连接 |
| `REDIS_QUEUE_RETRY_AFTER` | 必须大于 Worker 的 60 秒超时；默认 `90` |
| `QUEUE_WORKER_ENABLED` | `true`（默认）或 `false` |
| `SCHEDULER_ENABLED` | `true`（默认）或 `false`；仅在恰好一个副本上启用 |
| `MAIL_MAILER`, `MAIL_FROM_ADDRESS` | 邮件传输方式与发件人地址 |
| `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_ENCRYPTION` | SMTP 设置 |
| `LE_EMAIL` | 可选，用于直接使用 Let's Encrypt 启用 HTTPS |

应用同时兼容旧变量名 `CACHE_DRIVER`、`QUEUE_DRIVER` 和 `MAIL_DRIVER`。新变量名优先。非 SMTP 邮件请遵循所配置邮件传输方式自身的要求。

## HTTPS

要直接使用 Let's Encrypt HTTPS，请设置以 `https://` 开头的 `APP_URL` 和 `LE_EMAIL`，将 DNS 指向本主机，并暴露 80 和 443 端口。首次签发在 Nginx 启动前使用独立 HTTP 挑战完成。重启时会复用已有证书；受监管的 cron 服务每天运行续期任务。因此，管理这些证书的容器需要保持 `SCHEDULER_ENABLED=true`。

如果使用自有证书，请挂载包含正确证书路径的 `panel.conf`。已有 `panel.conf` 文件会被保留，升级时也是如此：请参考内置模板自行更新其 TLS 和 location 设置。新的 HTTPS 配置仅启用 TLS 1.2 和 TLS 1.3。

位于终止 TLS 的反向代理之后时，请不要设置 `LE_EMAIL`，保持公开的 `https://` `APP_URL`，并将请求转发到容器的 80 端口。请为代理网络配置应用的可信代理。

镜像内部保留 `127.0.0.1:8080` 用于 Nginx/PHP 健康检查，不会对外发布。

## 健康检查与关闭

健康检查会验证 Nginx、PHP-FPM 以及每个已启用的后台服务。它是进程/存活检查；请单独监控数据库和 Redis 的可用性。Supervisor 会发送优雅关闭信号，并允许队列 Worker 用 70 秒完成当前任务。请将 Docker 停止超时至少设为 90 秒（Compose 中为 `stop_grace_period: 90s`）。自定义任务超时必须小于队列重试间隔；更长的任务需要同时调整 Worker 与停止超时。

Supervisor 和 PHP Worker 的输出会写入容器日志。应用和调度器输出保留在 `/app/storage/logs` 下；请为持久化目录安排日志轮转。

## API 文档

请使用生产镜像和正常的数据库/环境配置，针对带面板 schema 的一次性数据库运行生成命令：

```sh
docker compose run --rm -e PTERODACTYL_EXTENSIONS_ENABLED=false panel composer docs:openapi:verify
```

Scribe 在生成响应示例时会执行工厂。请使用隔离的文档环境，不要使用生产数据库。该命令会生成 Blade 文档和 OpenAPI/Postman 文件，然后验证路由覆盖和客户端契约。生成文件位于命令所在容器中，除非你挂载了输出目录或在删除容器前将其复制出来。镜像不会内置由开发者数据库生成的文档。

## 构建

```sh
docker build -t pterodactyl-panel:local .
docker buildx build --platform linux/amd64,linux/arm64 -t REGISTRY/panel:VERSION --push .
```

BuildKit 会缓存 npm 和 Composer 下载。`.dockerignore` 会排除本地密钥、已安装依赖、存储数据和生成产物，同时保留静态资源。仓库中的 lockfile 决定依赖包版本。

运行 `bash .github/docker/smoke-test.sh pterodactyl-panel:local` 可使用一次性 MariaDB 和 Redis 容器测试镜像。该测试套件会检查无迁移启动、Redis Session/缓存/队列处理、文档生成、调度器执行、优雅关闭、重启、HTTPS 以及禁用服务。CI 会在原生 amd64 或 arm64 Runner 上构建各平台镜像，对该镜像运行此测试套件，按 digest 推送，最后将两个 digest 合并为一个多平台标签。

## Laravel 部署缓存与 PHP 规格

启动时会在读取部署环境后以应用用户身份重建 Laravel 缓存。它只会清理框架文件和编译后的视图，不会清理 Redis 键。这些生成文件保留在各容器内部；请勿在副本之间共享 `bootstrap/cache`。配置快照可能包含密钥，创建时会使用严格权限。

| 部署方式 | 准备的缓存 |
| --- | --- |
| `APP_ENVIRONMENT_ONLY=true`、`PTERODACTYL_EXTENSIONS_ENABLED=false` | 配置、事件、路由和视图 |
| 数据库管理设置、禁用扩展 | 事件、路由和视图；设置继续动态加载 |
| 启用扩展系统（应用默认） | 视图；Provider 配置、事件和路由保持动态 |

该策略取决于扩展系统是否启用，即使当前没有安装任何扩展也是如此；这样后续安装或启用扩展时不会留下过期的路由快照。基于数据库的设置永远不会烘焙进配置缓存。视图时间戳检查和 OPcache 时间戳验证保持开启，以支持实时变更。更改配置或扩展代码后，请重启长时间运行的队列 Worker，这与任何 Laravel 部署一致。

设置 `LARAVEL_OPTIMIZE=false` 可禁用部署缓存以便诊断；启动时仍会清理旧快照。修改 `.env` 需要重启容器；修改 Compose 环境变量需要重新创建容器。一次性入口点命令不会重建缓存。请按上文所述，在全新的隔离命令容器中运行文档生成。

`PHP_FPM_MAX_CHILDREN`（默认 `9`）和 `PHP_FPM_MAX_REQUESTS`（默认 `200`）用于配置现有的按需进程池。`PHP_OPCACHE_MEMORY_CONSUMPTION` 控制共享 OPcache 内存大小（单位 MiB，默认 `128`）。OPcache 会保留注释以支持反射/文档生成，并禁用 JIT。镜像不会禁用时间戳检查，因为扩展和框架缓存文件可能在运行时发生变化。`PHP_OPCACHE_REVALIDATE_FREQ`（默认 `2`）设置 Worker 在再次检查脚本时间戳前复用缓存脚本的秒数，因此修改后的 PHP 文件会在该时间窗口内生效。设为 `0` 时每次请求都检查，会使每次请求的 PHP CPU 时间大约翻倍。

这些只是起始值，不是针对特定工作负载的调优。请根据实测的忙碌 Worker 内存和容器内存限制来规划 Worker 池大小，并为队列 Worker、调度器、OPcache 和 Nginx 预留空间。只有在具有代表性的负载下测量请求延迟、CPU 使用和内存后，才提高并发数。更改 PHP 规格变量后需要重新创建容器。
