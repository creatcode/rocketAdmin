define(['jquery', 'bootstrap', 'backend', 'table', 'form'], function ($, undefined, Backend, Table, Form) {

    var Controller = {
        index: function () {
            var tokenName = '__token_tenant_config_group_index__';
            var tokenInput = $("input[name='" + tokenName + "']");
            if (tokenInput.length && !Fast.api.__tenantTableTokenBound) {
                Fast.api.__tenantTableTokenBound = true;
                var originalAjax = Fast.api.ajax;
                Fast.api.ajax = function (options, success, error) {
                    if (options && typeof options === 'object' && options.data && typeof options.data === 'object'
                        && (options.data.action === 'del' || options.data.action === 'multi')) {
                        var data = $.extend({}, options.data);
                        data[tokenName] = tokenInput.val();
                        options = $.extend({}, options, {data: data});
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
                    index_url: 'tenant.config_group/index',
                    add_url: 'tenant.config_group/add',
                    edit_url: 'tenant.config_group/edit',
                    del_url: 'tenant.config_group/del',
                }
            });

            var table = $("#table");
            table.bootstrapTable({
                url: $.fn.bootstrapTable.defaults.extend.index_url,
                columns: [[
                    {field: 'state', checkbox: true},
                    {field: 'id', title: 'ID'},
                    {field: 'identifier', title: '分组标识'},
                    {field: 'name', title: '分组名称'},
                    {
                        field: 'operate',
                        title: __('Operate'),
                        table: table,
                        events: Table.api.events.operate,
                        formatter: Table.api.formatter.operate
                    }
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
