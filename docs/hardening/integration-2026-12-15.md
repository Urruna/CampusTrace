# Hardened 整站集成记录

日期：2026-12-15
目标分支：`hardened/integration`
基线版本：`baseline-v1`（`b9662ed`）
测试环境：Windows Server 2019、PHP 7.3.4、MySQL 5.7.26、
Hardened 站点 `http://192.168.111.148:8081`

## 1. 合并来源

| 模块 | 远程分支 | 来源提交 |
| --- | --- | --- |
| 账号与邀请码 | `origin/hardened/account` | `4012dc3` |
| 帖子与举报 | `origin/hardened/posts` | `53df4cf` |
| 图片上传与读取 | `origin/hardened/images` | `38742ac` |
| 认领与联系方式授权 | `origin/hardened/claims` | `d625b64` |

合并顺序为账号、帖子、图片、认领，四个模块均保留各自 hardened
实现，`baseline-v1` 与 `integration/baseline` 未被修改。

## 2. 冲突处理

- `tests/security/README.md`：合并各模块的测试说明，没有删除任一模块的条目。
- `docs/test-matrix.md`：保留账号、帖子和图片 hardened 矩阵。
- `app/controllers/ClaimController.php`：采用认领分支的实时授权实现，
  `contact()` 仅允许已批准申请人读取仍处于开放状态帖子的联系方式。
- `app/config.example.php`：自动合并账号与图片模块新增配置项。

## 3. 集成修正

- `hardened_posts_flow.php` 的无 CSRF 搜索断言改为检查响应中是否生成了
  `.post-card`。搜索输入框会正常回显查询词，旧断言会把回显误判成帖子内容。
- `hardened_images_flow.php` 的拒绝用例输出实际 HTTP 状态和数据库画廊数量，
  便于区分产品校验失败与测试夹具问题。
- 主机冒烟脚本增加 `-Environment baseline|hardened`。默认仍保持 Baseline
  行为；Hardened 模式验证普通用户访问管理入口为 403、未授权联系方式为
  404，并单独以管理员账号确认举报审核页可用。
- R06/R07 策略测试继续使用独立的 `campustrace_claims_test` 数据库。集成
  验证时临时切换本地配置执行测试，结束后恢复为 `campustrace_hardened`。

## 4. 验证结果

每次会写入夹具数据的测试前，均清空并重新导入
`campustrace_hardened` 种子，再逐组运行：

| 检查 | 结果 |
| --- | --- |
| `hardened_account_flow.php` | 37/37 通过 |
| `hardened_posts_flow.php` | 22/22 通过 |
| `hardened_images_flow.php` | 24/24 通过 |
| `account_flow.php`（8081） | 22/22 通过 |
| `session_timeout.php` | 3/3 通过 |
| `claim_contact_policy.php` | 13/13 通过 |
| `run-from-host.ps1 -Environment hardened` | 30/30 通过 |
| PHP 7.3.4 全量语法检查 | 通过 |

Hardened 最终状态保留 R03 手动像素遮盖为非本轮目标；Baseline 的漏洞复现
脚本用于证明旧版本问题，不能用相同的“漏洞存在”断言验收 Hardened。
