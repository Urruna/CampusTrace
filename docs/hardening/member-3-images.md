# 成员 3 图片模块 Hardened 修改记录

## 1. 版本边界

| 项目 | 值 |
| --- | --- |
| baseline 标签 | `baseline-v1` |
| baseline 提交 | `b9662ed` |
| hardened 集成起点 | `hardened/integration` |
| 本次工作分支 | `hardened/images` |
| baseline 是否改动 | 否 |

本记录范围：`R01`、`R02`、`R04`、`R05`、`R08`、`R09`。

团队已确认 `R03` 手动像素遮盖不纳入本轮 Hardened。

## 2. 修改文件

```text
app/services/ImageService.php
app/controllers/ImageController.php
app/config.example.php
tests/security/hardened_images_flow.php
docs/hardening/member-3-images.md
docs/modules/member-3-images.md
docs/test-matrix.md
```

没有修改数据库表结构和已有种子数据。

## 3. Baseline 与 Hardened 对照

| 风险 | Baseline | Hardened |
| --- | --- | --- |
| R01 | 只检查扩展名，文本改名即可接收 | 检查上传状态、字节数、真实 MIME、扩展名一致性、宽高和总像素；使用 GD 真正解码并重新编码 |
| R02 | `readfile()` 返回原始上传文件 | 丢弃原始上传内容，只保存 GD 解码后重新编码的公开图片；EXIF 和尾部追加内容被清除 |
| R04 | 图片读取只按图片 ID | 查询联表检查所属帖子为 `open` 或 `resolved`；`removed` 返回 404；响应禁用缓存 |
| R05 | 上传只检查激活登录，不检查帖子所有者 | 上传批量入口和事务内写入口都检查 `posts.owner_id`；删除继续检查所有者 |
| R08 | 图片上传和删除不校验 CSRF | 上传与删除在读取、写入前调用 `verify_csrf()` |
| R09 | 先写数据库和封面，再移动文件；失败不回滚 | 先验证并生成临时公开图；文件成功落盘后再在同一事务中插入记录和封面；失败回滚并删除临时/最终文件 |

## 4. 详细实现

### 4.1 R01：真实内容与边界校验

`ImageService::validateAndRewrite()` 执行：

1. 检查 PHP 上传错误码和 `is_uploaded_file()`。
2. 使用实际文件大小限制单图最大 2 MB。
3. 仅允许 `.png`、`.jpg`、`.jpeg` 扩展名。
4. 使用 `finfo(FILEINFO_MIME_TYPE)` 检查真实 MIME 为 `image/png` 或 `image/jpeg`。
5. 拒绝扩展名与真实类型不一致的文件，例如 JPEG 改名为 PNG。
6. 使用 `getimagesize()` 检查宽高和真实图像类型。
7. 限制单边最大 5000 像素、总像素最大 1200 万。
8. 使用 `imagecreatefrompng()` 或 `imagecreatefromjpeg()` 真正解码。
9. 检查 GD 解码后的宽高与 `getimagesize()` 一致。
10. 使用随机存储名和真实类型对应的规范扩展名。
11. 一次请求最多处理 10 张，默认 JPEG 质量 88。

配置项位于 `app/config.example.php`：

```php
'image_max_bytes' => 2097152,
'image_max_dimension' => 5000,
'image_max_pixels' => 12000000,
'image_max_files' => 10,
'image_jpeg_quality' => 88,
```

### 4.2 R02：公开图重新编码

原始上传仅作为 GD 解码输入，不再移动或保存为公开文件。

- PNG：`imagecreatefrompng()` 解码后使用 `imagepng()` 生成新的公开 PNG。
- JPEG：`imagecreatefromjpeg()` 解码后使用 `imagejpeg()` 生成新的公开 JPEG。
- 新文件会再次用 `getimagesize()` 和 `finfo` 验证。
- 数据库 `file_size`、宽高和 MIME 使用最终公开文件信息。
- EXIF 描述、软件字段、注释和图片尾部追加内容不会进入新文件。

服务只能访问最终重新编码的文件，不保留原始上传副本。

### 4.3 R04：可见性与缓存

`ImageService::findForPublic()` 使用：

```sql
FROM post_images i
JOIN posts p ON p.id = i.post_id
WHERE i.id = ?
  AND p.status IN ("open", "resolved")
```

影响：

- 已解决帖子图片继续公开。
- `removed` 帖子图片返回 404。
- 不需要将图片 ID 与封面相等，因为多图模式下相册中每张图片都是有效成员。

图片响应增加：

```text
Cache-Control: private, no-store, max-age=0
Pragma: no-cache
Expires: 0
```

### 4.4 R05：对象归属

`uploadBatchForPost()` 接收当前用户 ID：

- 批量处理前检查帖子发布者。
- 每个文件的事务内再次 `FOR UPDATE` 锁定帖子并检查所有者。
- 删除图片继续在同一事务中锁定帖子并检查所有者。

### 4.5 R08：CSRF

`ImageController::upload()` 和 `delete()` 在调用服务前执行：

```php
$user = require_active_user();
verify_csrf();
```

上传、删除缺少令牌或提交错误令牌时返回 400，且不执行文件或数据库变更。

### 4.6 R09：文件和数据库一致性

上传流程调整为：

1. 验证输入并在 `public/` 之外的图片存储目录中生成隐藏临时文件 `.incoming-*`。
2. 开启数据库事务并锁定帖子。
3. 将重新编码后的临时文件移动到最终随机文件名。
4. 插入 `post_images`。
5. 首次上传时更新 `posts.current_image_id`。
6. 提交事务。

失败处理：

- 文件移动失败：回滚数据库并删除临时文件。
- 文件成功但数据库写入或提交失败：回滚并删除最终文件。
- 不会出现“数据库引用已切换但文件不存在”的 baseline 状态。

删除流程也改为：

1. 事务和行锁下验证所有者、图片归属。
2. 先将原文件原子移动到 `.deleting-*` 隔离名。
3. 删除元数据并回退封面。
4. 提交数据库事务。
5. 最后删除隔离文件。

数据库流程失败时会尝试将隔离文件恢复到原路径。

## 5. 测试

测试脚本：

```text
tests/security/hardened_images_flow.php
```

运行命令：

```powershell
& 'D:\phpstudy_pro\Extensions\php\php7.3.4nts\php.exe' `
  .\tests\security\hardened_images_flow.php `
  http://127.0.0.1:8081
```

测试时间：2026-12-14。

结果：

```text
Hardened 图片专项：24/24 通过
帖子与举报回归：22/22 通过
整站冒烟：29/29 通过
PHP 语法检查：全部通过
```

专项覆盖：

- 匿名上传跳转登录。
- 上传和删除缺少或错误 CSRF 返回 400，数据库与文件不变。
- 非所有者上传和删除返回 403。
- 文本伪装 PNG、JPEG 改名 PNG、损坏 PNG、超尺寸、超大字节文件均拒绝。
- 应用层字节限制独立于 Nginx 验证。
- 混合批次合法图片成功、非法文件失败，无错误记录。
- 最终文件扩展名来自真实 MIME。
- 多图相册、列表封面和上传表单保持正常。
- 正常 JPEG 尾部追加标记在公开图片中消失，上传与下载哈希不同。
- 无害 EXIF 描述和软件字段在公开图片中消失。
- 追加图片不改变已有封面。
- 下架帖子及图片返回 404。
- 已解决帖子图片仍可读取且包含 `no-store`。
- 删除非封面、封面、其余图片和最后一张时文件、元数据与封面一致。
- 模拟文件移动失败后无元数据、无封面变化、无 `.incoming` 或最终文件残留。

## 6. 回归说明

同时运行了当前集成分支已有的：

- `test_posts.php`：22/22 通过。
- 整站冒烟：29/29 通过。
- 全部 PHP 文件语法检查通过。

`test_claims.php` 在当前 hardened 起点仍从首页 `/` 获取退出表单 CSRF，导航更新后该假设已变化。成员 1 的 `hardened/account` 提交 `e452b32` 已修复测试辅助函数；该提交合入 `hardened/integration` 后应再次运行认领回归。

## 7. 已知边界与交接

- 本轮不实现 R03 手动像素遮盖。
- 未加入杀毒引擎或真实恶意样本扫描。
- PHP 7.3.4 环境未启用 EXIF 方向校正；带 Orientation 标签的旋转依赖照片在重新编码后可能按原始像素方向呈现，后续增强可在解码后应用方向变换。
- 本地专项测试暂时使用同一模拟数据库，测试数据均按 `post_id` 清理；最终 Hardened 集成应使用 `campustrace_hardened` 和独立图片目录。
- 成员 2 仍需在帖子、举报、后台写入口接入 R05/R08/R10。
- 成员 4 仍需修复 R06/R07。
