# 成员 1 账号模块 Hardened 修改记录

## 1. 版本边界

| 项目 | 值 |
| --- | --- |
| baseline 标签 | `baseline-v1` |
| baseline 提交 | `b9662ed` |
| hardened 集成起点 | `hardened/integration`，与 `baseline-v1` 相同 |
| 本次工作分支 | `hardened/account` |
| baseline 是否改动 | 否 |

本记录只说明成员 1 负责的账号、邀请码、Session 和请求安全改动。R01、R02、R04、R05、R06、R07、R09 等其他模块风险不在本分支修复。

## 2. Baseline 已有控制

在修改前先确认了以下控制已经在 baseline 存在，因此没有重复实现：

- 密码使用 `password_hash()` 和 `password_verify()`。
- 注册密码至少 10 个字符。
- 登录成功调用 `session_regenerate_id(true)`。
- Session Cookie 使用 `HttpOnly` 和 `SameSite=Lax`。
- 登录、注册、激活、联系方式修改和退出入口均调用 `verify_csrf()`。
- 邀请码只保存 SHA-256 哈希。
- 邀请码激活使用事务、`FOR UPDATE`、过期检查、一次性使用检查。
- 注册账号初始保持未激活。
- 联系方式只更新 Session 对应当前用户，不接受用户 ID 参数。
- 错误登录不区分“账号不存在”“密码错误”“账号未激活”。

因此 hardened 的代码差异集中在 baseline 尚未具备的增强控制和验证边界。

## 3. Baseline 与 Hardened 对照

| 控制点 | Baseline | Hardened 本次变化 |
| --- | --- | --- |
| Session 模式 | 普通 Session | 启用严格模式，只允许 Cookie，禁止 URL 传递 Session ID |
| Session 空闲期限 | 无服务端空闲超时 | 默认 30 分钟空闲超时；超时清空身份并轮换 Session ID |
| Session Cookie | 登录时已设置 HttpOnly/SameSite | 继续保留，并在显式退出时按相同属性删除 Cookie |
| 登录时序 | 用户不存在时提前返回 | 对不存在账号执行等成本 dummy hash 验证，降低账号枚举的时序差异 |
| 密码长度上限 | 只限制最少 10 字符 | 拒绝超过 72 字节的密码，避免 PHP 7.3 bcrypt 静默截断 |
| 邀请码生成 | 只能由种子 SQL 或测试脚本插入 | 管理员可在 hardened 页面生成高熵邀请码 |
| 邀请码展示 | 无网页生成展示入口 | 明文只在生成后的下一次 GET 展示一次，数据库只存 SHA-256 |
| 邀请码有效期 | 由 SQL 手工填写 | 生成界面限定为 1、7、30 天 |
| 邀请码审计 | 无生成审计 | 记录 `invite.created`，不记录明文邀请码 |
| 账号写请求 CSRF | 已实现 | 增加自动化回归，覆盖登录和退出漏令牌 |
| 管理员限制 | baseline 的 R10 在其他管理入口仍保留 | 新增邀请码入口严格使用 `require_admin()` |

## 4. 详细修改过程

### 4.1 Session 严格模式与安全属性

修改文件：

```text
app/bootstrap.php
app/config.example.php
app/auth.php
```

具体动作：

1. 在 Session 启动前设置：
   - `session.use_strict_mode=1`
   - `session.use_only_cookies=1`
   - `session.use_trans_sid=0`
   - `session.cookie_httponly=1`
2. 在示例配置中加入 `session_idle_timeout => 1800`。
3. 登录成功时写入 `$_SESSION['_last_activity']`。
4. 每次加载当前用户时检查空闲时间。
5. 超时后清空 Session 数据、轮换 Session ID，并返回未登录状态，让访客重新完成登录和 CSRF 令牌初始化。
6. 退出登录删除 Cookie 时补齐 `SameSite=Lax` 和 `HttpOnly` 属性。

原因：

- 长生命周期 Session 会扩大会话劫持、共享电脑遗留登录和中断后继续访问的风险。
- 严格模式可减少由客户端自行指定 Session ID 带来的固定风险。
- 只允许 Cookie 可避免 Session ID 进入 URL、日志或 Referer。

### 4.2 登录身份与密码边界

修改文件：

```text
app/auth.php
app/services/AccountService.php
```

具体动作：

1. `login_user()` 对不存在的用户执行一次合法 bcrypt dummy hash 验证，再返回失败。
2. 登录入口拒绝超过 72 字节的密码。
3. 注册入口同样拒绝超过 72 字节的密码，且不写入数据库。
4. 登录成功仍执行 `session_regenerate_id(true)`，并清理待激活用户名和旧 CSRF 令牌。

原因：

- PHP 7.3.4 的 `PASSWORD_DEFAULT` 使用 bcrypt，bcrypt 只使用前 72 字节。如果不限制，两个仅在 72 字节之后不同的长密码可能被视为等价。
- 用户不存在时立即返回会让响应时间与存在账号不同。dummy hash 不会完全消除网络时序噪声，但避免了明显的应用层短路差异。

### 4.3 管理员邀请码生成

新增/修改文件：

```text
app/services/AccountService.php
app/controllers/InviteAdminController.php
app/views/admin/invites.php
app/views/account/index.php
public/index.php
public/assets/app.css
```

具体动作：

1. 新增 `GET /admin/invites` 和 `POST /admin/invites`。
2. 两个入口均先调用 `require_admin()`。
3. POST 入口调用 `verify_csrf()`。
4. 管理员只能选择 1、7、30 天有效期。
5. 服务端用 `random_bytes(16)` 生成 128 位随机值，并编码为 `CAMPUS-<32位十六进制>`。
6. 数据库只保存 SHA-256 哈希和过期时间，不保存邀请码明文。
7. 明文暂存在当前 Session，仅在下一次 GET 页面展示一次；随后立即从 Session 删除。
8. 邀请码列表只显示编号、状态、时间、使用者，不显示凭证内容。
9. 邀请码生成和 `audit_events` 写入放在同一数据库事务中。
10. 管理员个人主页增加“邀请码管理”入口；普通用户看不到入口，直接访问返回 403。

原因：

- baseline 只有静态种子邀请码，没有可持续使用的邀请码发放流程。
- 可预测或人工拼接的邀请码容易被枚举；128 位随机值显著降低猜测可能性。
- 明文只显示一次且不落库，数据库泄露时不会直接暴露可用邀请码。

### 4.4 CSRF 与 R08 交接

baseline 的成员 1 路由已经调用 `verify_csrf()`，本次不重复改代码，而是增加回归：

- POST `/login` 缺少 CSRF 返回 400。
- POST `/logout` 缺少 CSRF 返回 400，且登录状态仍保留。
- 既有注册、激活、联系方式修改 CSRF 检查继续通过。
- 新增邀请码生成 POST 缺少 CSRF 返回 400。

R08 涉及的跨模块入口仍由各模块负责人完成接线：

| 模块负责人 | 需要验证的写入口 |
| --- | --- |
| 成员 2 | 发布、编辑、结帖、举报、管理员下架 |
| 成员 3 | 图片上传、图片删除 |
| 成员 4 | 认领申请、批准、拒绝、撤回 |

成员 1 向其他模块提供的是统一接口：

```php
csrf_field()
csrf_token()
verify_csrf()
```

其他模块应在控制器执行任何数据库写入前调用 `verify_csrf()`，并用缺失令牌和错误令牌验证数据库无变化。

### 4.5 未改动的账号安全规则

以下基线实现保持不变，并通过原回归重新确认：

- 密码哈希与登录校验。
- 邀请码一次性使用和过期拒绝。
- 用户激活事务和行锁。
- 联系方式只允许修改当前登录用户。
- 退出使用 POST。
- 普通用户不能访问管理员页面。

### 4.6 测试辅助更新

`tests/security/account_flow.php` 增加可选的 Base URL 参数，默认仍为
`http://127.0.0.1:8080`，因此同一份回归脚本可以分别对 8080 baseline 和
8081 hardened 执行，不需要复制两份测试代码。

`tests/security/test_claims.php` 的登录辅助函数原先从登录后的首页 `/` 提取
退出表单的 CSRF 令牌。导航调整后退出表单只位于 `/account`，因此该类测试的
旧假设会提前失败。本次将该辅助函数改为从 `/account` 获取 Session 级 CSRF
令牌，未修改任何认领业务逻辑。

## 5. 测试与证据

测试时间：2026-12-14

测试部署：

| 项目 | baseline | hardened account |
| --- | --- | --- |
| 虚拟机目录 | `C:\phpstudy_pro\WWW\CampusTrace` | `C:\phpstudy_pro\WWW\CampusTrace-hardened` |
| 端口 | 8080 | 8081 |
| 代码版本 | `baseline-v1` | `hardened/account` 工作树 |
| PHP | 7.3.4 NTS | 7.3.4 NTS |

测试结果：

| 脚本 | 结果 | 覆盖内容 |
| --- | ---: | --- |
| `tests/security/account_flow.php http://127.0.0.1:8081` | 22/22 通过 | 原有注册、激活、登录、联系方式、CSRF 回归 |
| `tests/security/hardened_account_flow.php http://127.0.0.1:8081` | 21/21 通过 | Session 轮换、登录/退出 CSRF、邀请码管理、权限、哈希、审计、72 字节限制 |
| `tests/security/session_timeout.php` | 3/3 通过 | 超时识别、身份清除、Session ID 轮换 |
| `tests/smoke/run-from-host.ps1 -BaseUrl http://192.168.111.148:8081` | 29/29 通过 | 整站基础业务未因账号加固退化 |
| `tests/security/test_claims.php`（分别针对 8080/8081） | 23/23、23/23 通过 | 修正 CSRF 获取页面后，baseline 与 hardened 的认领业务均无回归 |

专项脚本覆盖：

- 成功登录后 Session ID 与登录前不同。
- 未登录和普通用户不能进入邀请码管理。
- 管理员可以进入邀请码管理。
- 登录、退出、邀请码生成缺少 CSRF 均返回 400。
- 无效邀请码期限返回 422。
- 生成邀请码符合 `CAMPUS-<32位十六进制>`。
- 数据库保存的是 SHA-256，不是明文。
- 邀请码明文不会第二次显示。
- 生成后的邀请码可以完成一次注册激活。
- 邀请码激活后同时记录 `used_by`、`used_at` 和用户 `activated_at`。
- 审计表存在 `invite.created` 事件。
- 超过 72 字节的密码返回 422 且用户表无新增记录。

## 6. Baseline 标签保护与差异查看

本次修改只存在于 `hardened/account` 分支，`baseline-v1` 标签未移动。对照时使用：

```powershell
git diff baseline-v1..hardened/account
git diff --stat baseline-v1..hardened/account
```

如需运行 baseline，切换到原虚拟机的 8080 端口；hardened 账号实例使用新目录和 8081 端口，不能覆盖 baseline 目录。

## 7. 尚未完成与交接事项

- 登录与激活的限频/锁定尚未加入，属于后续增强，不是当前 R01—R10 的阻塞项。
- 服务端目前只能生成和列出邀请码，没有邮件、二维码或站内分享；明文由管理员线下转交。
- 课程环境使用 HTTP，Session Cookie 的 `Secure` 仍为关闭；若迁移到 HTTPS，应开启。
- 当前 hardened 测试实例使用同一份模拟数据库，但测试产生的新用户、邀请码和审计记录均已清理。最终整站 hardened 应配置独立数据库和图片目录。
- R08 的帖子、图片、认领和管理员写入口需要对应成员完成最后的 `verify_csrf()` 接线与复测。
