# CampusTrace Baseline 测试矩阵

当前状态：四模块已完成整站集成并通过自动化回归；多图片扩展待 VM 实测。
最近验证：2026-11-15
测试地址：`http://192.168.111.148:8080`

状态说明：标记为“通过”的正常用例表示功能完整；标记为“Rxx 已复现”的用例表示
Baseline 漏洞按预期存在，不表示漏洞已经修复。

## 基础与账号

| 编号 | 场景 | 预期 | 当前状态 |
| --- | --- | --- | --- |
| ENV-01 | 打开 `/health` | PHP、扩展、数据库和存储检查通过 | 通过 |
| ENV-02 | 检查数据库字符集 | 使用 `utf8mb4` | 通过 |
| WEB-01 | 宿主机访问 Nginx 8080 | 首页、详情和静态 CSS 正常返回 | 通过 |
| AUTH-01 | 使用 `alice` 登录 | 登录成功并回到列表 | 通过 |
| AUTH-02 | 使用 `carol` 登录 | 未激活账号被拒绝，返回 401 | 通过 |
| AUTH-03 | 登录后退出 | 回到登录页且 Session 清除 | 通过 |
| AUTH-04 | 未登录访问联系方式页面 | 跳转登录页 | 通过 |
| AUTH-05 | 使用有效数据注册 | 用户创建成功且保持未激活 | 通过 |
| AUTH-06 | 重复用户名注册 | 拒绝并保持原数据 | 通过 |
| AUTH-07 | 密码不足 10 位 | 拒绝 | 通过 |
| AUTH-08 | 注册缺少 CSRF | 返回 400 | 通过 |
| AUTH-09 | 有效邀请码激活 | 用户和邀请码状态同时更新 | 通过 |
| AUTH-10 | 重复使用邀请码 | 返回 422 | 通过 |
| AUTH-11 | 使用过期邀请码 | 返回 422 | 通过 |
| AUTH-12 | 修改本人联系方式 | 只更新当前用户 | 通过 |
| AUTH-13 | 联系方式更新缺少 CSRF | 返回 400，数据不变 | 通过 |
| AUTH-14 | 激活请求缺少 CSRF | 返回 400，账号保持未激活 | 通过 |

## 帖子与举报

| 编号 | 场景 | 预期 | 当前状态 |
| --- | --- | --- | --- |
| POST-01 | 查看公开列表 | 只显示 `open` 和 `resolved` | 通过 |
| POST-02 | 按关键词、类型和状态筛选 | 返回匹配数据并排除不匹配数据 | 通过 |
| POST-03 | 查看不存在或已下架帖子 | 返回 404 | 通过 |
| M2-POST-01 | 发布帖子、关键词/类型/状态筛选、详情 | 正常完成且公开字段可见 | 通过 |
| M2-POST-02 | 发布者编辑本人帖子 | 保存成功并产生审计 | 通过 |
| M2-POST-03 | 用户乙编辑用户甲帖子 | Baseline 放行并修改成功，记录 R05 | 通过，R05 已复现 |
| M2-MINE-01 | 用户甲、用户乙分别打开“我的帖子” | 只显示本人帖子，不跨用户显示 | 通过 |
| M2-MINE-02 | 同一帖子经历开放、已解决、已下架 | 三个状态按本人记录正确显示 | 通过 |
| M2-STATE-01 | 用户乙结帖，随后发布者结帖 | 前者 403，后者变为 `resolved` | 通过 |
| M2-SEC-01 | 不提交 CSRF 发布含无害 HTML 标记的帖子 | 接受请求且标记原样输出，记录 R08 | 通过，R08 已复现 |
| M2-REPORT-01 | 同一用户重复提交相同举报 | Baseline 两次均接受，记录 R10 | 通过，R10 已复现 |
| M2-REPORT-02 | 帖子发布者举报自己的帖子 | 返回 403，用户页面不显示举报表单 | 通过 |
| M2-ADMIN-01 | 普通用户访问举报列表并下架帖子 | Baseline 放行，记录 R10 | 通过，R10 已复现 |
| M2-STATE-02 | 下架后打开详情和公开搜索 | 详情 404，列表不出现 | 通过 |
| HALL-UI-01 | 公开列表展示状态、卡片字段和已解决样式 | 不显示“开放”；未解决排在已解决前；已解决显示大号圆形标记 | 通过 |

## 图片

| 编号 | 场景 | 预期 | 当前状态 |
| --- | --- | --- | --- |
| IMG-01 | 一次上传多张合法 PNG/JPEG 并显示 | 全部图片入库、文件存在、首图成为封面、详情展示全部 | 通过，本机多图片实测 |
| IMG-02 | 普通文本改名为 `.png` | Baseline 接收，记录 R01 | 通过，R01 已复现 |
| IMG-03 | 帖子下架后访问图片 ID | Baseline 仍返回 200，记录 R04 | 通过，R04 已复现 |
| IMG-04 | 比较上传与读取文件字节 | 原始字节一致，记录 R02 | 通过，R02 已复现 |
| IMG-05 | 其他激活用户追加帖子图片 | Baseline 错误放行，记录 R05 | 通过，R05 已复现 |
| IMG-06 | 合法图与 `.txt` 混合上传 | 合法图保存，非法文件逐张失败，部分成功 | 通过，本机多图片实测 |
| IMG-07 | 删除非封面、封面和最后一张 | 元数据删除、封面回退，最后一张后清空 | 通过，本机多图片实测 |
| STATE-IMG-01 | 下架帖子访问图片 ID | Baseline 仍返回 200，记录 R04 | 通过，R04 已复现 |
| FILE-01 | 模拟多图中的文件移动失败 | 数据库留下无文件图片记录或错误封面，记录 R09 | 通过，R09 已复现 |

## 认领与联系方式

| 编号 | 场景 | 预期 | 当前状态 |
| --- | --- | --- | --- |
| CLAIM-01 | 申请、审批、获批人读取模拟联系方式 | 正常完成 | 通过 |
| CLAIM-02 / R06 | 未获授权用户直接读取联系方式 | Baseline 返回 200 并显示模拟联系方式 | 通过，R06 已复现 |
| STATE-CLAIM-01 / R07 | 已解决或下架后重新请求旧联系地址 | Baseline 仍返回联系方式 | 通过，R07 已复现 |

## 自动测试命令

账号模块：

```powershell
C:\phpstudy_pro\Extensions\php\php7.3.4nts\php.exe `
  C:\phpstudy_pro\WWW\CampusTrace\tests\security\account_flow.php
```

帖子模块：

```powershell
C:\phpstudy_pro\Extensions\php\php7.3.4nts\php.exe `
  C:\phpstudy_pro\WWW\CampusTrace\tests\security\test_posts.php `
  http://127.0.0.1:8080
```

图片模块：

```powershell
C:\phpstudy_pro\Extensions\php\php7.3.4nts\php.exe `
  C:\phpstudy_pro\WWW\CampusTrace\tests\security\test_images.php `
  http://127.0.0.1:8080
```

认领模块：

```powershell
C:\phpstudy_pro\Extensions\php\php7.3.4nts\php.exe `
  C:\phpstudy_pro\WWW\CampusTrace\tests\security\test_claims.php `
  http://127.0.0.1:8080
```

整站冒烟测试：

```powershell
powershell -NoProfile -ExecutionPolicy Bypass `
  -File .\tests\smoke\run-from-host.ps1 `
  -BaseUrl http://192.168.111.148:8080
```

2026-11-15 最新集成分支在多图片改动前的实测：

```text
账号：22/22 通过
认领：23/23 通过
图片：15/15 通过
帖子：15/15 通过
整站冒烟：25/25 通过
PHP 语法检查：42 个 PHP 文件，0 错误
```

多图片扩展测试命令：

```powershell
C:\phpstudy_pro\Extensions\php\php7.3.4nts\php.exe `
  .\tests\security\test_images_multi.php `
  http://127.0.0.1:8080
```

2026-11-16 本机 PHPStudy、MySQL 3307、CampusTrace 8081 实测：

```text
多图片端到端测试：24/24 通过
帖子与举报回归：16/16 通过
```

逐项中英文结果与自动化输出截图见
[成员 3 多图片测试结果](modules/member-3-test-results.md)。

手工浏览器测试素材与说明见
[成员 3 手工测试图片](../tests/fixtures/images/manual/README.md)。

## 成员 3 Hardened 图片专项

测试分支：`hardened/images`。
测试日期：2026-12-14。
测试入口：`http://127.0.0.1:8081`。

| 编号 | Hardened 场景 | 结果 |
| --- | --- | --- |
| HIMG-R01-01 | 文本伪装 PNG、JPEG 改名 PNG 被拒绝，无元数据或文件残留 | 通过 |
| HIMG-R01-02 | 损坏 PNG、超尺寸和超字节文件被拒绝 | 通过 |
| HIMG-R02-01 | 合法 JPEG 重新编码，尾部追加标记不进入公开文件 | 通过 |
| HIMG-R02-02 | 无害 EXIF 描述和软件字段不进入公开文件 | 通过 |
| HIMG-R04-01 | 下架帖子及图片返回 404 | 通过 |
| HIMG-R04-02 | 已解决帖子图片可读并设置 `no-store` | 通过 |
| HIMG-R05-01 | 非所有者上传、删除返回 403 | 通过 |
| HIMG-R08-01 | 上传、删除缺少或错误 CSRF 返回 400，数据不变 | 通过 |
| HIMG-R09-01 | 模拟文件提交失败后无元数据、封面或文件残留 | 通过 |

```text
Hardened 图片专项：24/24 通过
帖子与举报回归：22/22 通过
整站冒烟：29/29 通过
PHP 语法检查：全部通过
```
