define(['jquery', 'bootstrap', 'backend', 'table', 'form'], function ($, undefined, Backend, Table, Form) {

    var Controller = {
        index: function () {
            // 列表删除与快捷代入使用各自独立令牌，并在响应后同步刷新，满足写操作 CSRF 校验。
            var indexTokenName = '__token_tenant_shop_index__';
            var directLoginTokenName = '__token_tenant_shop_directlogin__';
            var indexTokenInput = $("input[name='" + indexTokenName + "']");
            var directLoginTokenInput = $("input[name='" + directLoginTokenName + "']");
            if (!Fast.api.__tenantTableTokenBound) {
                Fast.api.__tenantTableTokenBound = true;
                var originalAjax = Fast.api.ajax;
                Fast.api.ajax = function (options, success, error) {
                    var data = options && typeof options === 'object' && options.data && typeof options.data === 'object' ? options.data : null;
                    var tokenName = null;
                    var tokenInput = null;
                    if (data && (data.action === 'del' || data.action === 'multi')) {
                        tokenName = indexTokenName;
                        tokenInput = indexTokenInput;
                    } else if (data && data.action === 'directlogin') {
                        tokenName = directLoginTokenName;
                        tokenInput = directLoginTokenInput;
                    }
                    if (tokenName && tokenInput && tokenInput.length) {
                        var requestData = $.extend({}, data);
                        requestData[tokenName] = tokenInput.val();
                        options = $.extend({}, options, {data: requestData});
                        var originalComplete = options.complete;
                        options.complete = function (xhr) {
                            var token = xhr && xhr.getResponseHeader ? xhr.getResponseHeader('__token__') : null;
                            if (token) {
                                tokenInput.val(token);
                            }
                            if (typeof originalComplete === 'function') {
                                originalComplete.apply(this, arguments);
                            }
                        };
                    }
                    return originalAjax.call(Fast.api, options, success, error);
                };
            }
            Table.api.init({
                extend: {
                    index_url: 'tenant.shop/index',
                    add_url: 'tenant.shop/add',
                    edit_url: 'tenant.shop/edit',
                    del_url: 'tenant.shop/del',
                }
            });

            var table = $("#table");
            table.bootstrapTable({
                url: $.fn.bootstrapTable.defaults.extend.index_url,
                columns: [[
                    {field: 'state', checkbox: true},
                    {field: 'id', title: 'ID'},
                    {field: 'tenant_no', title: '租户编号'},
                    {field: 'name', title: __('Name')},
                    {field: 'main_username', title: '主账号', operate: false},
                    {field: 'category_text', title: '租户类别', operate: false},
                    {field: 'package_text', title: '租户套餐', operate: false},
                    {field: 'package_expiretime', title: '套餐到期', formatter: function (value, row, index) {
                        return value > 0 ? Table.api.formatter.datetime.call(this, value, row, index) : '长期有效';
                    }, operate: 'RANGE', addclass: 'datetimerange', sortable: true},
                    {field: 'admin_count', title: '管理员用量', operate: false, formatter: function (value, row) {
                        return value + ' / ' + (row.max_admins === null ? '未配置' : (row.max_admins === 0 ? '不限' : row.max_admins));
                    }},
                    {field: 'storage_bytes', title: '存储用量', operate: false, formatter: function (value, row) {
                        return (value / 1048576).toFixed(2) + ' MB / ' + (row.max_storage_mb === null ? '未配置' : (row.max_storage_mb === 0 ? '不限' : row.max_storage_mb + ' MB'));
                    }},
                    {field: 'service_status', title: '服务状态', searchList: {'normal': '正常', 'suspended': '已停用'}, formatter: Table.api.formatter.status},
                    {field: 'contact_mobile', title: '联系电话'},
                    {field: 'address', title: __('Address'), operate: false},
                    {field: 'status', title: __('Status'), searchList: {'1': __('Pending'), '2': __('Approved'), '3': __('Rejected')}, custom: {'1': 'warning', '2': 'success', '3': 'danger'}, formatter: Table.api.formatter.normal},
                    {field: 'create_time', title: __('Createtime'), formatter: Table.api.formatter.datetime, operate: 'RANGE', addclass: 'datetimerange', sortable: true},
                    {
                        field: 'operate',
                        title: __('Operate'),
                        table: table,
                        events: $.extend({}, Table.api.events.operate, {
                            'click .btn-directlogin': function (e, value, row, index) {
                                e.preventDefault();
                                e.stopPropagation();
                                if (!directLoginTokenInput.length || !directLoginTokenInput.val()) {
                                    return false;
                                }
                                // 同步打开新窗口避免被拦截，异步完成代入后在新窗口打开租户后台。
                                var targetWindow = window.open('about:blank', '_blank');
                                Fast.api.ajax({
                                    url: Fast.api.fixurl('tenant.shop/directlogin'),
                                    data: {action: 'directlogin', ids: row.id}
                                }, function (data, ret) {
                                    var targetUrl = data && data.url ? data.url : (ret && ret.url ? ret.url : '/tenant/index/index');
                                    if (targetWindow && !targetWindow.closed) {
                                        targetWindow.location.href = targetUrl;
                                    } else {
                                        window.open(targetUrl, '_blank');
                                    }
                                }, function () {
                                    if (targetWindow && !targetWindow.closed) {
                                        targetWindow.close();
                                    }
                                });
                                return false;
                            }
                        }),
                        buttons: [
                            {name: 'detail', text: '详情', title: '租户详情', icon: 'fa fa-list-alt', classname: 'btn btn-xs btn-info btn-dialog', url: 'tenant.shop/detail'},
                            {name: 'service', text: '服务操作', title: '租户服务操作', icon: 'fa fa-cog', classname: 'btn btn-xs btn-primary btn-dialog', url: 'tenant.shop/service'},
                            {
                                name: 'exam',
                                text: '审核',
                                title: '租户审核',
                                icon: 'fa fa-gavel',
                                classname: 'btn btn-xs btn-warning btn-dialog',
                                url: 'tenant.shop/exam',
                                visible: function (row) {
                                    return parseInt(row.status, 10) === 1;
                                }
                            },
                            {
                                name: 'directlogin',
                                text: '快捷登录',
                                title: '以主账号登录租户后台',
                                icon: 'fa fa-sign-in',
                                classname: 'btn btn-xs btn-success btn-directlogin',
                                url: 'tenant.shop/directlogin',
                                extend: 'target="_blank"',
                                visible: function (row) {
                                    return !!row.main_username;
                                }
                            }
                        ],
                        formatter: Table.api.formatter.operate
                    }
                ]]
            });

            Table.api.bindevent(table);
        },
        add: function () {
            Controller.api.bindevent();
            Form.api.bindevent($("form[role=form]"));
        },
        edit: function () {
            Controller.api.bindevent();
            Form.api.bindevent($("form[role=form]"));
        },
        detail: function () {
            Table.api.init({});
            var history = $('#history-table');
            history.bootstrapTable({
                url: 'tenant.shop/detail/ids/' + Config.shopId + '?section=history',
                escape: true, search: false, commonSearch: false, pagination: true, sidePagination: 'server', pageSize: 20,
                columns: [[
                    {field: 'time_text', title: '时间'}, {field: 'action_text', title: '操作'},
                    {field: 'admin_name', title: '操作人'}, {field: 'remark', title: '理由'},
                    {field: 'before_state', title: '变更前'}, {field: 'after_state', title: '变更后'}
                ]]
            });
            Table.api.bindevent(history);
            var rules = $('#rules-table');
            rules.bootstrapTable({
                url: 'tenant.shop/detail/ids/' + Config.shopId + '?section=rules',
                escape: true, commonSearch: false, pagination: true, sidePagination: 'server', pageSize: 20,
                columns: [[
                    {field: 'title', title: '功能'}, {field: 'name', title: '规则节点'},
                    {field: 'source', title: '授权来源'}, {field: 'validity', title: '有效期'},
                    {field: 'reason', title: '当前状态'}
                ]]
            });
            Table.api.bindevent(rules);
        },
        exam: function () {
            var toggleReason = function () {
                var rejected = $("input[name='row[status]']:checked").val() === '3';
                $('#reason-group').toggle(rejected);
                $('#c-reason').prop('disabled', !rejected);
            };
            $("input[name='row[status]']").on('change', toggleReason);
            Form.api.bindevent($("form[role=form]"));
            toggleReason();
        },
        service: function () {
            var updateFields = function () {
                var operation = $('#c-operation').val();
                $('.service-field').each(function () {
                    var visible = $(this).data('operation') === operation;
                    $(this).toggle(visible).find(':input').prop('disabled', !visible);
                });
                var permanent = Config.packageCycles[$('#c-package_id').val()] === 'permanent';
                $('#new-expiry').toggle(operation === 'package' && !permanent).find(':input').prop('disabled', operation !== 'package' || permanent);
                $('.selectpicker').selectpicker('refresh');
            };
            $('#c-operation,#c-package_id').on('change', updateFields);
            $('#service-form').on('reset', function () { setTimeout(updateFields, 0); });
            Form.api.bindevent($('#service-form'));
            updateFields();
        },
        api: {
            bindevent: function () {
                $(document).on("change", "select[name='row[cate_id]']", function () {
                    var packageId = Config.categoryPackageMap[$(this).val()] || 0;
                    if (packageId > 0) {
                        $("select[name='row[package_id]']").val(packageId).selectpicker("refresh");
                    }
                });
            }
        }
    };
    return Controller;
});
