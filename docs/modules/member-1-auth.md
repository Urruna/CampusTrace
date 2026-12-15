# 成员 1：账号、邀请码与请求安全

状态：已实现并实测，待 PR 集成

## 范围

- 注册、邀请码激活、登录、退出。
- 当前用户、激活状态和管理员权限检查。
- CSRF 工具在写请求中的接入。
- 账号和邀请码种子数据。

## 路由

- `GET|POST /register`
- `GET|POST /activate`
- `GET|POST /login`
- `POST /logout`
- `GET|POST /account/contact`

登录基础实现已存在于公共骨架，成员 1 继续补齐注册和邀请码激活。

联系方式页面只允许当前激活用户更新自己的 `contact_text`，不接受用户 ID 参数。

## 必须交接

- `current_user()`
- `require_login()`
- `require_active_user()`
- `require_admin()`
- 邀请码一次性使用的服务端规则

## 测试重点

- 无效用户名和口令。
- 未激活账号。
- 过期邀请码。
- 已使用邀请码。
- 重复注册。
- 缺失或错误 CSRF 令牌。
- 正常注册后不能直接登录。
- 有效邀请码只能使用一次。
- 联系方式更新只影响当前用户。

## 实现约定

- 注册密码至少 10 个字符，使用 `password_hash()` 保存。
- 用户名允许 3—30 位字母、数字或下划线。
- 激活在数据库事务中完成，邀请码记录使用行锁。
- 激活失败统一返回模糊提示，避免用户和邀请码枚举。
- 本人联系方式更新需要激活账号和 CSRF 防护。

## 自动化验证

运行：

```powershell
C:\phpstudy_pro\Extensions\php\php7.3.4nts\php.exe `
  C:\phpstudy_pro\WWW\CampusTrace\tests\security\account_flow.php
```

测试会创建临时用户和邀请码，结束后自动清理。
2026-11-10 实测 22 项通过。

## Hardened 版本（成员 1）

hardened 从 `baseline-v1` 建立的 `hardened/account` 分支开始，不修改 baseline 标签。

新增或强化：

- Session 严格模式、只使用 Cookie、禁止 URL 传递 Session ID。
- 默认 30 分钟 Session 空闲超时，超时清空身份并轮换 Session ID。
- 拒绝超过 72 字节的密码，避免 PHP 7.3 bcrypt 截断。
- 未知账号执行 dummy hash 校验，降低登录时序差异。
- 管理员专用 `/admin/invites`：CSRF、角色检查、目标用户绑定、128 位随机邀请码、只存 SHA-256、明文只展示一次。
- 管理员可撤销未使用邀请码；同一用户重新生成时自动撤销旧码。
- 邀请码状态明确区分有效、已使用、已过期和已撤销。
- 激活失败按“用户名 + IP”限频：15 分钟内 5 次后锁定 15 分钟。
- 审计记录 `invite.created`、`invite.revoked`、`invite.activation_succeeded` 和 `invite.activation_failed`。
- 登录、退出、邀请码生成和撤销 CSRF 回归与 Session 轮换测试。

完整过程、文件清单和测试证据见
[成员 1 账号模块 Hardened 修改记录](../hardening/member-1-account.md)。

