<?php

use think\facade\Route;

// 规范控制器路径（点号形态），实际执行新的 Tenant* 控制器。
Route::any('auth.tenant_admin/:action', 'auth.TenantAdmin/:action');
Route::any('auth.tenant_admin', 'auth.TenantAdmin/index')->completeMatch();
Route::any('auth.tenant_admin_log/:action', 'auth.TenantAdminLog/:action');
Route::any('auth.tenant_admin_log', 'auth.TenantAdminLog/index')->completeMatch();
Route::any('auth.tenant_auth_group/:action', 'auth.TenantAuthGroup/:action');
Route::any('auth.tenant_auth_group', 'auth.TenantAuthGroup/index')->completeMatch();
Route::any('general.tenant_attachment/:action', 'general.TenantAttachment/:action');
Route::any('general.tenant_attachment', 'general.TenantAttachment/index')->completeMatch();
Route::any('general.tenant_config/:action', 'general.TenantConfig/:action');
Route::any('general.tenant_config', 'general.TenantConfig/index')->completeMatch();
Route::any('general.profile/:action', 'general.Profile/:action');
Route::any('general.profile', 'general.Profile/index')->completeMatch();

// 兼容旧菜单权限路径，实际执行新的 Tenant* 控制器。
Route::any('auth/admin/:action', 'auth.TenantAdmin/:action');
Route::any('auth/adminlog/:action', 'auth.TenantAdminLog/:action');
Route::any('auth/group/:action', 'auth.TenantAuthGroup/:action');
Route::any('general/attachment/:action', 'general.TenantAttachment/:action');
Route::any('general/config/:action', 'general.TenantConfig/:action');
Route::any('general/profile/:action', 'general.Profile/:action');

// 菜单未指定操作时精确匹配，避免 admin 与 adminlog 前缀冲突。
Route::any('auth/admin', 'auth.TenantAdmin/index')->completeMatch();
Route::any('auth/adminlog', 'auth.TenantAdminLog/index')->completeMatch();
Route::any('auth/group', 'auth.TenantAuthGroup/index')->completeMatch();
Route::any('general/attachment', 'general.TenantAttachment/index')->completeMatch();
Route::any('general/config', 'general.TenantConfig/index')->completeMatch();
Route::any('general/profile', 'general.Profile/index')->completeMatch();

Route::any('auth/manystore/:action', 'auth.TenantAdmin/:action');
Route::any('auth/manystore', 'auth.TenantAdmin/index')->completeMatch();

Route::any('auth/manystorelog/:action', 'auth.TenantAdminLog/:action');
Route::any('auth/manystorelog', 'auth.TenantAdminLog/index')->completeMatch();

Route::any('general/log/:action', 'auth.TenantAdminLog/:action');
Route::any('general/log', 'auth.TenantAdminLog/index')->completeMatch();
