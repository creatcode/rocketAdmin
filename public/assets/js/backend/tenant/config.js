define(['jquery', 'bootstrap', 'backend', 'table', 'form'], function ($, undefined, Backend, Table, Form) {

    var Controller = {
        index: function () {
            var tokenName = '__token_tenant_config_index__';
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
                    index_url: 'tenant.config/index',
                    add_url: 'tenant.config/add',
                    edit_url: 'tenant.config/edit',
                    del_url: 'tenant.config/del',
                }
            });

            var table = $("#table");
            table.bootstrapTable({
                url: $.fn.bootstrapTable.defaults.extend.index_url,
                columns: [[
                    {field: 'state', checkbox: true},
                    {field: 'id', title: 'ID'},
                    {field: 'name', title: '配置名称'},
                    {field: 'group_text', title: '配置分组', operate: false},
                    {field: 'title', title: '配置标题'},
                    {field: 'type', title: '配置类型', operate: false},
                    {field: 'default', title: '默认值', operate: false},
                    {field: 'rule', title: '验证规则', operate: false},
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
