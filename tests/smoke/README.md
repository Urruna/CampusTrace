# Smoke tests

公共骨架完成后先验证：

1. `/health` 所有检查通过。
2. `alice` 可以登录。
3. `carol` 无法登录。
4. 首页只显示开放和已解决帖子。
5. 关键词与类型筛选正常。
6. 登录后可以退出。
7. 游客访问发帖页面时跳转登录。
8. 环境检查、登录、帖子详情、发布、编辑、联系方式、认领和管理员页面显示正确的返回导航。

Baseline 默认运行方式：

```powershell
.\tests\smoke\run-from-host.ps1 `
  -BaseUrl http://192.168.111.148:8080
```

Hardened 回归需要显式选择环境，脚本会验证普通用户访问管理入口返回
403、未获授权用户读取联系方式返回 404，并验证管理员仍可打开举报审核页：

```powershell
.\tests\smoke\run-from-host.ps1 `
  -BaseUrl http://192.168.111.148:8081 `
  -Environment hardened
```

账号模块完整测试在虚拟机中运行：

```powershell
C:\phpstudy_pro\Extensions\php\php7.3.4nts\php.exe `
  C:\phpstudy_pro\WWW\CampusTrace\tests\security\account_flow.php
```

该脚本会创建一个临时用户和临时邀请码，测试结束后自动清理。

