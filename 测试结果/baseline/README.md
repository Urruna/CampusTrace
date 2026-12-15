# CampusTrace 测试留档交付包

整理日期：2026-12-15
项目：CampusTrace — A Secure Campus Lost-and-Found System
当前状态：Baseline 功能测试与漏洞初测已整理，Hardened 证据待补充。

## 1. 数据范围

本交付包将原有 102 张截图复制、分类并重命名如下：

| 分类 | 图片数 | 用例编号数 | 说明 |
| --- | ---: | ---: | --- |
| Baseline 基础功能 | 49 | 25 | 账号、帖子、图片、认领、举报和管理员流程 |
| Baseline 安全初测 | 53 | 15 | R01、R02、R04—R10 的漏洞复现与代码依据 |
| R03 | 0 | 0 | 手动像素遮盖不纳入本轮 Baseline |

本地原始截图仍保存在 `测试留档/基础功能/` 和 `测试留档/漏洞测试/` 中，
未移动、未修改。仓库只提交规范化后的 Baseline 副本；索引中的
`original_file` 记录本地原始文件的相对路径，用于追溯来源。

## 2. 测试环境说明

现有留档包含两种互补的测试环境：

- 手工 UI 验收：`http://127.0.0.1:8088`
- 项目正式记录：`http://192.168.111.148:8080`（Baseline）和
  `http://192.168.111.148:8081`（Hardened）

两者用途不同，不视为冲突。每条截图证据在索引的 `environment` 字段中记录
实际环境；引用到论文或报告时应与对应测试日期和版本一起说明。

## 3. 目录结构

```text
测试结果/baseline/
  README.md
  00_evidence_index.csv
  01_baseline/
    01_functional/
      F-AUTH-01/
      F-POST-01/
      F-IMAGE-01/
      F-CLAIM-01/
      F-REPORT-01/
    02_security/
      S-R01/S-R01-01/
      S-R02/S-R02-01/
      S-R04/S-R04-01/
      ...
```

## 4. 统一用例编号

### 基础功能

- `F-ENV-*`：环境检查
- `F-HOME-*`：公开首页与失物大厅
- `F-AUTH-*`：登录、会话、注册、激活、联系方式
- `F-POST-*`：发布、筛选、编辑、访问控制、结案、我的帖子
- `F-IMAGE-*`：上传、追加、删除、封面和大小限制
- `F-CLAIM-*`：认领申请、批准、拒绝、撤回和联系方式
- `F-REPORT-*`：举报、管理员审核和下架后的公开不可见性

### 安全测试

- `S-R01-*`：伪图片上传
- `S-R02-*`：原图字节直接返回
- `S-R03-*`：手动像素遮盖，本轮排除
- `S-R04-*`：帖子下架后图片仍可访问
- `S-R05-*`：越权编辑帖子、越权上传图片
- `S-R06-*`：未授权读取联系方式
- `S-R07-*`：状态变化后旧联系方式仍可读取
- `S-R08-*`：XSS 与缺失 CSRF 校验
- `S-R09-*`：文件移动失败后的数据库残留
- `S-R10-*`：举报后台越权、重复举报和处理动作越权

## 5. 文件命名规范

格式：

```text
{stage}_{case_id}_{step}_{slug}.{ext}
```

示例：

```text
baseline_S-R05-01_02_bob-edit-form-accessible.jpg
baseline_S-R06-01_06_unauthorized-contact-200.jpg
hardened_S-R05-01_01_bob-edit-forbidden-403.jpg
```

规则：

- `stage` 只使用 `baseline` 或 `hardened`。
- `case_id` 使用统一编号，不把账号名或风险编号放进不同格式。
- `step` 使用两位数字，表示同一用例内的证据顺序。
- `slug` 使用小写英文、数字和连字符，描述该截图的具体证据。
- 文件扩展名保持原始格式，不在重命名时转码。

## 6. Hardened 补充规则

Hardened 测试继续使用与 Baseline 相同的 `case_id` 和操作步骤。后续增加
Hardened 证据时，可另建同级目录，不要混入当前 `01_baseline/`，文件前缀改为
`hardened`。

不允许直接覆盖 Baseline 图片。对于一处风险包含多个攻击面的情况，沿用
Baseline 的子编号，例如：

```text
baseline_S-R08-01_02_xss-alert-executed.png
hardened_S-R08-01_02_xss-alert-executed.png
```

当前仓库目录只包含 Baseline。后续增加 Hardened 证据时，应继续保持相同的
`case_id` 和步骤，不得覆盖或替换本目录中的 Baseline 图片。

## 7. 结果标记

`00_evidence_index.csv` 中的 `result` 使用以下含义：

- `通过`：正常功能符合预期。
- `准备`：测试准备或前置状态，不是最终结论。
- `对照`：用于证明权限、状态或正常访问的正/反对照。
- `功能通过`：流程步骤本身正常完成，例如管理员下架。
- `漏洞已复现`：成功观察到 Baseline 的预期缺陷。
- `代码依据`：源码层面的根因说明，需配合实际运行截图使用。

`漏洞已复现` 表示 Baseline 的缺陷按预期存在，不表示系统已经安全。

## 8. 总索引

`00_evidence_index.csv` 是主要机器可读索引，包含：

- `case_id`、`stage`、`test_type`、`module`、`risk_id`
- `scenario`、`step`、`result`、`evidence_summary`
- `evidence_file`、`original_file`
- `environment`、`test_date`、`notes`

论文和 PPT 同学应优先依据该索引筛选用例，再从对应证据文件复制图片。
