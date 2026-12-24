define(['jquery', 'bootstrap', 'backend', 'addtabs', 'table', 'template'], function ($, undefined, Backend, Datatable, Table, Template) {

    var Controller = {
        permissions: function () {
            Table.api.init({});
            var table = $('#permissions-table');
            table.bootstrapTable({
                url: 'dashboard/permissions', escape: true, commonSearch: false,
                pagination: true, sidePagination: 'server', pageSize: 20,
                columns: [[
                    {field: 'title', title: '功能'}, {field: 'name', title: '规则节点'},
                    {field: 'source', title: '授权来源'}, {field: 'validity', title: '有效期'},
                    {field: 'reason', title: '租户状态'}, {field: 'account_status', title: '当前账号'}
                ]]
            });
            Table.api.bindevent(table);
        }
    };

    return Controller;
});
