# 成员 2 安全与业务回归测试

## 前置条件

- CampusTrace 已部署并可访问。
- 数据库已按 `database/01_schema.sql` 和 `database/02_seed.sql` 初始化。
- 测试账号密码为 README 中统一的模拟密码。
- 使用独立测试数据；脚本会新增帖子、举报和审计记录，并下架其中一个新建帖子。

## 运行

在虚拟机内的项目目录执行：

```powershell
& 'C:\phpstudy_pro\Extensions\php\php7.3.4nts\php.exe' `
  .\tests\security\test_posts.php `
  http://localhost:8080
```

也可以从能够访问站点的机器执行：

```powershell
php .\tests\security\test_posts.php http://192.168.111.148:8080
```

## 预期结果

脚本覆盖公开列表、帖子详情、本人管理、状态排序样式和举报边界。正常流程应通过；其中“我的帖子”会分别验证开放、已解决、已下架状态及用户隔离。以下 baseline 缺口也必须按预期成功复现：

- 用户乙可编辑用户甲的帖子（R05）。
- 无 CSRF 的发帖和举报请求被接受，描述中的无害 HTML 标记原样输出（R08）。
- 重复举报被接受，普通用户可访问举报审核并下架（R10）。

所有步骤结束后，已下架测试帖子不会出现在公开列表，详情返回 404。

## Hardened 账号模块测试

hardened 数据库应先依次导入：

```text
将 database/01_schema.sql、database/02_seed.sql 中的库名替换为
campustrace_hardened 后导入，再导入 database/03_harden_invite_codes.sql
```

在 hardened 环境的虚拟机内运行：

```powershell
& 'C:\phpstudy_pro\Extensions\php\php7.3.4nts\php.exe' `
  .\tests\security\hardened_account_flow.php `
  http://127.0.0.1:8081
```

Session 空闲超时的无数据库单元检查：

```powershell
& 'C:\phpstudy_pro\Extensions\php\php7.3.4nts\php.exe' -n `
  .\tests\security\session_timeout.php
```

原账号回归脚本也支持传入 hardened 地址：

```powershell
& 'C:\phpstudy_pro\Extensions\php\php7.3.4nts\php.exe' `
  .\tests\security\account_flow.php `
  http://127.0.0.1:8081
```

## 成员 2 hardened 专项测试

`hardened_posts_flow.php` 用于验证 R05、R08、R10 的修复及正常业务回归。它要求 hardened 测试实例使用刚导入的 `database/02_seed.sql`，因为举报频率限制会统计同一账号最近 10 分钟内的记录。

```powershell
php .\tests\security\hardened_posts_flow.php http://127.0.0.1:8081
```

预期结果为 0 failed。脚本覆盖：

- 有效 CSRF 下的发帖、编辑、结帖、举报和管理员下架；
- 缺 CSRF 返回 400，且数据库状态不被修改；
- 非发布者编辑返回 403；
- 描述中的 HTML 以文本输出；
- 重复待处理举报返回 409，超频举报返回 429 和 `Retry-After`；
- 普通用户访问审核列表或下架返回 403，管理员操作正常；
- 管理员审核响应带 `Cache-Control: no-store`。

该脚本会新增测试帖子和举报，并把首个测试帖子下架；再次运行前应重置测试库种子。

## 成员 3 Hardened 图片专项

在启用 Hardened 图片代码的实例上运行：

```powershell
& 'D:\phpstudy_pro\Extensions\php\php7.3.4nts\php.exe' `
  .\tests\security\hardened_images_flow.php `
  http://127.0.0.1:8081
```

脚本用于验证 R01、R02、R04、R05、R08、R09 的防护结果，并会创建、清理自己的测试帖子和图片文件。它与 Baseline 的 `test_images_multi.php` 分开保留，避免把“漏洞复现 PASS”和“防护通过”混为同一结果。
