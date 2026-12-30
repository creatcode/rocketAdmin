define(['jquery', 'bootstrap', 'backend', 'table', 'form', 'backend/tenant/listtoken'], function ($, undefined, Backend, Table, Form, ListToken) {

    var Controller = {
        index: function () {
            Table.api.init({
                extend: {
                    index_url: 'tenant.category/index',
                    add_url: 'tenant.category/add',
                    edit_url: 'tenant.category/edit',
                    del_url: 'tenant.category/del',
                    multi_url: 'tenant.category/multi',
                }
            });
            // 列表删除/批量操作使用独立令牌：按本表 del/multi 地址注入POST体令牌并在响应后刷新
            ListToken.bindTableToken('__token_tenant_category_index__');

            var table = $("#table");
            table.bootstrapTable({
                url: $.fn.bootstrapTable.defaults.extend.index_url,
                columns: [[
                    {field: 'state', checkbox: true},
                    {field: 'id', title: 'ID'},
                    {field: 'name', title: '类别名称'},
                    {field: 'code', title: '类别编码'},
                    {field: 'default_package_id', title: '默认套餐', searchList: Config.packagedata, formatter: Table.api.formatter.normal},
                    {field: 'weigh', title: __('Weigh')},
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
