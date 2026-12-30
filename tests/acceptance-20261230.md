# TP6 双版本集成验收记录

基线为 `ec1fa92`，PHP 7.4.3。当前工作区含早先未提交的修改。本记录以本次实际运行结果为准，未使用已有输出文件。未提交、推送、部署或连接生产数据库。

## 变更与兼容

- 在线命令改用框架输出驱动。已移除旧插件目录 `addons/command`（未执行旧版禁用或卸载），并通过插件名称与安装包策略阻止同名插件重新接管。历史按执行管理员限制访问，未知归属的旧记录只供超级管理员查看。写入前检查实际字段，参数与命令按最终编码限制为各 65535 字节，扩容保留较大的历史列。预览列出文件和冲突，重跑失败同时展示接口原因及命令输出。网页删除要求显式强制确认。
- 菜单生成保留原有规则主键、隐藏状态和自定义节点，过滤无效的继承入口。平台生成器同步表别名、关联筛选和按偏移量分页，租户使用店铺约束和独立的关联筛选映射。现有业务控制器没有被批量重新生成。
- 权限树等到当前 jsTree 实例就绪才允许保存。服务端检查角色操作范围、上下级及子级规则。套餐保存保留未修改的历史规则，套餐删除和绑定锁定同一行，已引用菜单不能删除。
- 回收站仅明确的全部还原请求可省略主键。附件编辑限制可写字段，独立令牌支持多标签页，旧身份页面须刷新。SelectPage 保留字符串零。
- API 图片和邮件校验共用 Cookie 会话。会员预检在验证码消费前完成，发送失败撤回记录，空生日写入 NULL。旧版密码只在正确登录后升级。未修改 vendor。
- 配置操作在事务内核对文件发布结果，空多选可清空。平台和租户样式使用页面发布版本。缓存清理仅处理标准运行目录内符合框架格式的文件，拒绝共享或自定义存储的全局清理。文件系统与数据库无法组成分布式原子事务，进程在发布后、提交前异常退出时仍可能需要重新发布配置。

## 可复现的测试

在仓库根目录使用 PowerShell，先设置 `$php = 'E:/phpstudy_pro/Extensions/php/php7.4.3nts/php.exe'`。表中数字为通过项，所有命令退出码均为 0。PHP 用例按需使用隔离 SQLite、临时文件或替身。JS 用例以 Node 模拟为主，浏览器测试加载真实 jQuery 和 jsTree，模拟接口和表单回调。HTTP 测试在本地临时 PHP 服务中执行，校验成功后在限频分支停止，不发送邮件。

| 命令 | 通过 |
| --- | ---: |
| `& $php tests/addon-policy/run.php` | 45 |
| `& $php tests/admin-wipecache/auth-check.php` | 7 |
| `& $php tests/admin-wipecache/run.php` | 124 |
| `& $php tests/admin-wipecache/publish.php` | 43 |
| `& $php tests/admin-wipecache/template-check.php` | 6 |
| `& $php tests/attachment-csrf/run.php` | 331 |
| `& $php tests/auth-form-tokens/run.php` | 358 |
| `& $php tests/installer-config/run.php` | 231 |
| `& $php tests/member-reset/resetpwd_test.php` | 40 |
| `& $php tests/member-rule-case/run.php` | 20 |
| `& $php tests/member-status/run.php` | 69 |
| `& $php tests/platform-command/run.php` | 267 |
| `& $php tests/platform-schema/run.php` | 264 |
| `& $php tests/query-fields/run.php` | 161 |
| `& $php tests/recycle-destroy/run.php` | 350 |
| `& $php tests/recycle-stubs/run.php` | 54 |
| `& $php tests/role-rules/run.php` | 278 |
| `& $php tests/tenant-entry/framework-token.php` | 19 |
| `& $php tests/tenant-entry/run.php` | 154 |
| `& $php tests/tenant-list-csrf/run.php` | 230 |
| `& $php tests/verification-consume/controller_verify_test.php` | 38 |
| `& $php tests/verification-consume/library_verify_test.php` | 132 |
| `& $php tests/session/run.php` | 通过，退出码 0 |
| `node tests/admin-wipecache/index-js-test.js $php` | 19 |
| `node tests/attachment-csrf/frontend.js $php` | 218 |
| `node tests/idle-logout/index-js-test.js $php` | 110 |
| `node tests/platform-command/command-busy.js $php` | 26 |
| `node tests/role-rules/roletree-async-test.js $php` | 118 |
| `node tests/tenant-list-csrf/js/test.js $php` | 205 |
| `node tests/tenant-package/tree-browser.js $php` | Edge 159，3 个页面 |
| `node tests/verification-consume/captcha-http.js $php` | 会话与一次性消费，另含 12 个非法事件请求 |
| `node tests/platform-command/mysql.js` | MySQL 5.7.26，59 |
| `node tests/platform-command/mysql.js E:/phpstudy_pro/Extensions/MySQL8.0.12` | MySQL 8.0.12，59 |

另有资源版本测试 `tests/asset-version/run.php` 23 项通过。为避免加载真实站点配置，运行时只在内存中替换两个配置载入点为模拟版本数据及根路径。语法检查使用 `& $php -l` 和 `node --check`，分别覆盖 131 个 PHP、30 个 JS 文件。`git diff --check` 通过。已使用 `& $php think min --module=all --resource=js --optimize=uglify` 和 `& $php think tenant:min --module=tenant --resource=js --optimize=uglify` 同步三个生产包。

MySQL 测试分别创建临时库，核对实例与数据目录，提取所需安装 DDL，使用自定义前缀和合成历史数据。覆盖重复结构升级、长文本写回、菜单下划线边界、全量菜单两次重建、套餐双连接行锁、真实生成控制器的筛选、显示和分页。PHP 7.4 与 MySQL 8.0.12 组合只在临时实例启用兼容握手。没有跑全量安装向导、在线升级包发布和恢复、旧插件卸载、外部短信或邮件投递、完整登录态下全部页面人工操作。接口与浏览器模拟分开验收。

## 独立复核与补充验证

- ClaudeCode 只读复核了在线命令、插件及通知。关联搜索和分页差异已用真实生成控制器复验。两版 PHP 将字符串零转为布尔值时均为假，未按真值翻转的推测修改。会员组使用模板内联数据，没有切换上级时的异步请求，保留原有逻辑。
- Gemini 修复了角色权限树，首版在浏览器中仍能提前提交。返工后由主会话用 Edge 复验，平台和租户均在实际实例就绪前阻止提交。另一独立只读会话复核了历史、菜单、附件、套餐、还原、配置和缓存。国区 Workbuddy 因额度受限未交付，余项由主会话接管。
- Gemini 最终定点复审覆盖两仓各 7 个文件。附件无效提交占用令牌名额、耗时请求因并发刷新令牌误报 409、配置发布依赖额外编辑权限三项均已关闭。复审执行了只读核验和 14 个文件的 PHP 语法检查，运行时结果来自主会话的独立测试。
- 核对生成器保护清单时同时检查了模型和验证器。后台的 SystemGroup、SystemGroupData、UserGroup、UserRule 均有同名验证器，保留保护。仅公共目录存在的 MoneyLog 不阻止后台生成同名本地业务模型。
- 附件列表拒绝已失效的请求，不占用新的页面名额。仅当正文缺失且同身份页面请求头仍有效时替换原令牌，拒绝本次操作并允许手动重试。耗时请求恢复会话时保留其他标签页更新的附件和配置令牌，退出或身份变化仍返回 409。
- 清缓存、配置新增、删除和编辑分别检查对应权限。仅有清缓存权限时可递增资源版本，不能直接编辑发布配置。测试用权限替身和真实 SQLite 事务验证，包含提交阶段延迟外键约束失败后恢复数据库及配置文件。四个应用目录使用框架编译的真实模板复验缓存清理。
- 结构升级实测调用了幂等服务，未直接执行完整 CLI 迁移链。MySQL 初次测试实例已停止，自动审批以策略限制拒绝递归清理临时目录，可能留有临时数据。后续隔离实例正常退出和清理。
- 已删除旧在线命令插件目录 `addons/command`（TP6 7 个文件、TP8 1 个文件），未执行旧版禁用或卸载。只读核对确认内置执行器 `CommandRunner` 使用框架 `think\console\Output`，应用源码与配置无 `addons/command` 直接依赖，`get_addon_list()` 返回空列表，`AddonPolicy` 与 `AddonService` 持续拦截同名插件安装与管理。删除后复跑 `& $php tests/addon-policy/run.php`（45 通过）、`& $php tests/platform-command/run.php`（267 通过）和 `node tests/platform-command/command-busy.js`（26 通过），均退出码 0。

## 数据库升级与回退

1. 新装采用本版完整安装脚本 `rocketadmin.sql`。存量库先确认备份可以还原，备份包含数据库、代码、静态包、配置和迁移状态。维护窗口暂停写入，核对实际前缀、目标库、表结构和租户基线。不得在存量库直接导入全量安装脚本。
2. 存量库通过 `& $php think schema:upgrade` 使用幂等结构服务。纯平台库不生成租户数据，租户残表需核对基线。在线升级执行包内 SQL，发布包需包含对应结构变更，不能假定它已自动替代 CLI 升级。
3. 恢复写入前核对两张适用的历史表、执行人、长文本、原菜单 ID、隐藏状态及角色授权。平台纯净库只检查适用模块。检查版本与配置、菜单、命令历史读写、租户数据范围。旧插件目录 `addons/command` 已随本版移除，存量升级时直接清理该目录文件，不要执行旧版禁用或卸载。
4. MySQL DDL 可能隐式提交。失败时先保持维护状态，记录当前迁移和已生效字段，核实后重试幂等升级。需完整回退时恢复同一批次数据库、配置和代码，核对静态资源版本。禁止盲目缩列或删除执行人字段，以免丢失历史。

## 工作区文件清单

以下为相对基线的已跟踪差异和未跟踪源码、测试脚本，含之前已有成果。无关的临时输出、历史测试日志和本文件未列入。不能按此清单直接回滚整个工作区。

### 已跟踪修改文件（123）

- `app/admin/command/AddonCreate.php`
- `app/admin/command/AddonManifest.php`
- `app/admin/command/Crud.php`
- `app/admin/command/Crud/stubs/recyclebin.stub`
- `app/admin/command/Menu.php`
- `app/admin/command/Min.php`
- `app/admin/controller/Addon.php`
- `app/admin/controller/Ajax.php`
- `app/admin/controller/Category.php`
- `app/admin/controller/Command.php`
- `app/admin/controller/Dashboard.php`
- `app/admin/controller/Index.php`
- `app/admin/controller/auth/Adminlog.php`
- `app/admin/controller/auth/Group.php`
- `app/admin/controller/general/Attachment.php`
- `app/admin/controller/general/Config.php`
- `app/admin/controller/general/Profile.php`
- `app/admin/controller/system/About.php`
- `app/admin/controller/system/Upgrade.php`
- `app/admin/controller/tenant/Category.php`
- `app/admin/controller/tenant/Command.php`
- `app/admin/controller/tenant/Config.php`
- `app/admin/controller/tenant/ConfigGroup.php`
- `app/admin/controller/tenant/Grant.php`
- `app/admin/controller/tenant/Package.php`
- `app/admin/controller/tenant/Rule.php`
- `app/admin/controller/tenant/Shop.php`
- `app/admin/controller/user/Rule.php`
- `app/admin/controller/user/User.php`
- `app/admin/lang/zh-cn.php`
- `app/admin/lang/zh-cn/user/rule.php`
- `app/admin/library/TenantCommandService.php`
- `app/admin/library/traits/Backend.php`
- `app/admin/middleware.php`
- `app/admin/model/TenantCategory.php`
- `app/admin/model/TenantShop.php`
- `app/admin/model/User.php`
- `app/admin/tenantcommand/Crud.php`
- `app/admin/tenantcommand/Crud/stubs/mixins/modelrelationmethod.stub`
- `app/admin/tenantcommand/Crud/stubs/recyclebin.stub`
- `app/admin/tenantcommand/Menu.php`
- `app/admin/tenantcommand/Min.php`
- `app/admin/view/command/add.html`
- `app/admin/view/command/detail.html`
- `app/admin/view/command/index.html`
- `app/admin/view/common/header.html`
- `app/admin/view/common/meta.html`
- `app/admin/view/general/attachment/edit.html`
- `app/admin/view/general/attachment/index.html`
- `app/admin/view/general/config/index.html`
- `app/admin/view/index/login.html`
- `app/admin/view/index/logout.html`
- `app/admin/view/tenant/category/index.html`
- `app/admin/view/tenant/command/add.html`
- `app/admin/view/tenant/grant/index.html`
- `app/admin/view/tenant/package/add.html`
- `app/admin/view/tenant/package/edit.html`
- `app/admin/view/tenant/package/index.html`
- `app/admin/view/tenant/rule/index.html`
- `app/admin/view/tenant/shop/index.html`
- `app/api/controller/Common.php`
- `app/api/controller/Ems.php`
- `app/api/controller/Sms.php`
- `app/api/controller/User.php`
- `app/api/controller/Validate.php`
- `app/api/library/UserVerify.php`
- `app/common/controller/Backend.php`
- `app/common/controller/BackendBase.php`
- `app/common/controller/TenantBackend.php`
- `app/common/library/Auth.php`
- `app/common/library/Ems.php`
- `app/common/library/SelectPage.php`
- `app/common/library/Sms.php`
- `app/common/model/Config.php`
- `app/common/model/User.php`
- `app/common/model/UserRule.php`
- `app/common/model/traits/UserIdentity.php`
- `app/common/service/InstallDatabase.php`
- `app/common/service/InstallService.php`
- `app/common/service/PlatformSchema.php`
- `app/common/service/TenantPermissionService.php`
- `app/index/controller/User.php`
- `app/index/middleware.php`
- `app/index/validate/User.php`
- `app/index/view/user/login.html`
- `app/index/view/user/logout.html`
- `app/service.php`
- `app/tenant/controller/Addon.php`
- `app/tenant/controller/Dashboard.php`
- `app/tenant/controller/Index.php`
- `app/tenant/controller/auth/TenantAdminLog.php`
- `app/tenant/controller/auth/TenantAuthGroup.php`
- `app/tenant/controller/general/Profile.php`
- `app/tenant/controller/general/TenantAttachment.php`
- `app/tenant/controller/general/TenantConfig.php`
- `app/tenant/library/AdminAuth.php`
- `app/tenant/library/traits/Backend.php`
- `app/tenant/middleware.php`
- `app/tenant/model/TenantUser.php`
- `app/tenant/model/TenantUserRule.php`
- `app/tenant/view/common/meta.html`
- `app/tenant/view/general/tenant_attachment/index.html`
- `app/tenant/view/index/login.html`
- `app/tenant/view/index/logout.html`
- `public/assets/js/backend/auth/group.js`
- `public/assets/js/backend/command.js`
- `public/assets/js/backend/general/attachment.js`
- `public/assets/js/backend/general/config.js`
- `public/assets/js/backend/index.js`
- `public/assets/js/backend/tenant/category.js`
- `public/assets/js/backend/tenant/command.js`
- `public/assets/js/backend/tenant/grant.js`
- `public/assets/js/backend/tenant/package.js`
- `public/assets/js/backend/tenant/rule.js`
- `public/assets/js/backend/tenant/shop.js`
- `public/assets/js/require-backend.min.js`
- `public/assets/js/require-frontend.min.js`
- `public/assets/js/require-table.js`
- `public/assets/js/require-tenant.min.js`
- `public/assets/js/tenant/auth/tenant_auth_group.js`
- `public/assets/js/tenant/general/tenant_attachment.js`
- `public/assets/libs/fastadmin-addtabs/jquery.addtabs.js`
- `rocketadmin.sql`

### 已跟踪删除文件（7）

- `addons/command/.addonrc`
- `addons/command/Command.php`
- `addons/command/config.php`
- `addons/command/controller/Index.php`
- `addons/command/info.ini`
- `addons/command/install.sql`
- `addons/command/library/Output.php`

### 未跟踪源码与测试（66）

- `app/admin/command/Addon.php`
- `app/admin/command/traits/CheckAddon.php`
- `app/admin/library/CommandRunner.php`
- `app/admin/library/CrudGuard.php`
- `app/admin/library/CrudTargets.php`
- `app/admin/service/AddonPolicy.php`
- `app/admin/tenantcommand/Addon.php`
- `app/common/library/traits/RestoreRows.php`
- `app/common/library/traits/RoleRules.php`
- `app/common/middleware/SessionInit.php`
- `app/common/service/AddonService.php`
- `app/common/service/RuntimeCache.php`
- `public/assets/js/backend/tenant/listtoken.js`
- `tests/addon-policy/run.php`
- `tests/admin-wipecache/auth-check.php`
- `tests/admin-wipecache/index-js-test.js`
- `tests/admin-wipecache/publish.php`
- `tests/admin-wipecache/run.php`
- `tests/admin-wipecache/stubs.php`
- `tests/admin-wipecache/template-check.php`
- `tests/asset-version/run.php`
- `tests/attachment-csrf/frontend.js`
- `tests/attachment-csrf/run.php`
- `tests/attachment-csrf/stubs.php`
- `tests/auth-form-tokens/bootstrap.php`
- `tests/auth-form-tokens/helpers.php`
- `tests/auth-form-tokens/repro_before_fix.php`
- `tests/auth-form-tokens/run.php`
- `tests/auth-form-tokens/stubs.php`
- `tests/idle-logout/index-js-test.js`
- `tests/idle-logout/repro_before_fix.js`
- `tests/installer-config/run.php`
- `tests/member-reset/resetpwd_test.php`
- `tests/member-rule-case/bootstrap.php`
- `tests/member-rule-case/run.php`
- `tests/member-status/MysqlToken.php`
- `tests/member-status/run.php`
- `tests/platform-command/command-busy.js`
- `tests/platform-command/mysql.js`
- `tests/platform-command/mysql.php`
- `tests/platform-command/package-lock.php`
- `tests/platform-command/relations.php`
- `tests/platform-command/run.php`
- `tests/platform-schema/fake-pdo.php`
- `tests/platform-schema/run.php`
- `tests/query-fields/run.php`
- `tests/recycle-destroy/run.php`
- `tests/recycle-stubs/run.php`
- `tests/role-rules/roletree-async-test.js`
- `tests/role-rules/run.php`
- `tests/session/headers.php`
- `tests/session/run.php`
- `tests/tenant-entry/framework-token.php`
- `tests/tenant-entry/run.php`
- `tests/tenant-list-csrf/bootstrap.php`
- `tests/tenant-list-csrf/js/lib.js`
- `tests/tenant-list-csrf/js/test.js`
- `tests/tenant-list-csrf/repro_before_fix.php`
- `tests/tenant-list-csrf/run.php`
- `tests/tenant-list-csrf/stubs.php`
- `tests/tenant-package/cases.php`
- `tests/tenant-package/tree-browser.js`
- `tests/verification-consume/captcha-http.js`
- `tests/verification-consume/captcha-router.php`
- `tests/verification-consume/controller_verify_test.php`
- `tests/verification-consume/library_verify_test.php`
