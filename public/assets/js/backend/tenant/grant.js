define(['jquery', 'bootstrap', 'backend', 'table', 'form', 'backend/tenant/listtoken'], function ($, undefined, Backend, Table, Form, ListToken) {

    var Controller = {
        index: function () {
            Table.api.init({
                extend: {
                    index_url: 'tenant.grant/index',
                    add_url: 'tenant.grant/add',
                    edit_url: 'tenant.grant/edit',
                    del_url: 'tenant.grant/del',
                    multi_url: 'tenant.grant/multi',
                }
            });
            // 列表删除/批量操作使用独立令牌：按本表 del/multi 地址注入POST体令牌并在响应后刷新
            ListToken.bindTableToken('__token_tenant_grant_index__');

            var table = $("#table");
            table.bootstrapTable({
                url: $.fn.bootstrapTable.defaults.extend.index_url,
                columns: [[
                    {field: 'state', checkbox: true},
                    {field: 'id', title: 'ID'},
                    {field: 'shop_text', title: '租户', operate: false},
                    {field: 'rule_text', title: '授权菜单', operate: false, align: 'left'},
                    {field: 'expiretime', title: '过期时间', formatter: function (value, row, index) {
                        return value > 0 ? Table.api.formatter.datetime.call(this, value, row, index) : '长期有效';
                    }, operate: 'RANGE', addclass: 'datetimerange', sortable: true},
                    {field: 'status', title: __('Status'), searchList: Config.statusList, formatter: Table.api.formatter.status},
                    {field: 'createtime', title: __('Createtime'), formatter: Table.api.formatter.datetime, operate: 'RANGE', addclass: 'datetimerange', sortable: true},
                    {field: 'operate', title: __('Operate'), table: table, events: Table.api.events.operate, formatter: Table.api.formatter.operate}
                ]]
            });

            Table.api.bindevent(table);
        },
        add: function () {
            Form.api.bindevent($("form[role=form]"));
        },
        edit: function () {
            Form.api.bindevent($("form[role=form]"));
        }
    };
    return Controller;
});
