define(['jquery', 'bootstrap', 'backend', 'table', 'form', 'jstree', 'backend/tenant/listtoken'], function ($, undefined, Backend, Table, Form, undefined, ListToken) {
    $.jstree.core.prototype.get_all_checked = function (full) {
        var obj = this.get_selected(), i, j;
        for (i = 0, j = obj.length; i < j; i++) {
            obj = obj.concat(this.get_node(obj[i]).parents);
        }
        obj = $.grep(obj, function (v) {
            return v != '#';
        });
        obj = obj.filter(function (itm, i, a) {
            return i == a.indexOf(itm);
        });
        return full ? $.map(obj, $.proxy(function (i) {
            return this.get_node(i);
        }, this)) : obj;
    };

    var Controller = {
        index: function () {
            Table.api.init({
                extend: {
                    index_url: 'tenant.package/index',
                    add_url: 'tenant.package/add',
                    edit_url: 'tenant.package/edit',
                    del_url: 'tenant.package/del',
                    multi_url: 'tenant.package/multi',
                }
            });
            // 列表删除/批量操作使用独立令牌：按本表 del/multi 地址注入POST体令牌并在响应后刷新
            ListToken.bindTableToken('__token_tenant_package_index__');

            var table = $("#table");
            table.bootstrapTable({
                url: $.fn.bootstrapTable.defaults.extend.index_url,
                columns: [[
                    {field: 'state', checkbox: true},
                    {field: 'id', title: 'ID'},
                    {field: 'name', title: '套餐名称'},
                    {field: 'code', title: '套餐编码'},
                    {field: 'price', title: '价格', operate: 'BETWEEN'},
                    {field: 'billing_cycle', title: '期限类型', searchList: Config.durationTypeList},
                    {field: 'duration_days', title: '期限天数'},
                    {field: 'rules_count', title: '权限数', operate: false},
                    {field: 'status', title: __('Status'), searchList: Config.statusList, formatter: Table.api.formatter.status},
                    {field: 'createtime', title: __('Createtime'), formatter: Table.api.formatter.datetime, operate: 'RANGE', addclass: 'datetimerange', sortable: true},
                    {field: 'operate', title: __('Operate'), table: table, events: Table.api.events.operate, formatter: Table.api.formatter.operate}
                ]]
            });

            Table.api.bindevent(table);
        },
        add: function () {
            Controller.api.bindevent();
        },
        edit: function () {
            Controller.api.bindevent();
        },
        api: {
            // 只允许提交已完整渲染的套餐权限树。
            bindevent: function () {
                var form = $("form[role=form]");
                var tree = $("#treeview");
                var controls = form.find("[type=submit], #checkall, #expandall, input[name='row[rules]']");
                var ready = false;
                var originalRules = null;
                Form.api.bindevent(form, null, null, function () {
                    var rules = ready && tree.jstree("get_all_checked");
                    if (!$.isArray(rules)) {
                        Backend.api.toastr.error(__('套餐权限未加载，请刷新后重试'));
                        return false;
                    }
                    var selected = rules.slice().sort().join(',');
                    form.find("input[name='rules_unchanged']").val(selected === originalRules ? '1' : '0');
                    form.find("input[name='row[rules]']").val(rules.join(','));
                    return true;
                });
                $("#checkall").on("click", function () {
                    tree.jstree(this.checked ? "check_all" : "uncheck_all");
                });
                $("#expandall").on("click", function () {
                    tree.jstree(this.checked ? "open_all" : "close_all");
                });

                // 接口异常时保留原表单并提供重试入口。
                var failed = function (message) {
                    tree.empty().append($("<span class='text-danger'></span>").text(message || __('Operation failed')))
                        .append($("<button type='button' class='btn btn-link'></button>").text(__('点击重试')).one("click", load));
                };
                // jsTree 可能在 Worker 中解析数据，收到 JSON 时还不能提交。
                var load = function () {
                    controls.prop("disabled", true);
                    tree.text(__('Loading') + '...');
                    $.ajax({
                        url: "tenant.package/roletree",
                        type: 'post',
                        dataType: 'json',
                        data: {id: tree.data("id") || 0},
                        success: function (ret) {
                            if (!ret || ret.code !== 1 || !$.isArray(ret.data)) {
                                failed(ret && ret.msg);
                                return;
                            }
                            tree.empty().one('ready.jstree', function () {
                                originalRules = tree.jstree("get_all_checked").slice().sort().join(',');
                                ready = true;
                                controls.prop("disabled", false).removeClass("disabled");
                            });
                            Controller.api.rendertree(ret.data);
                        },
                        error: function (xhr) {
                            failed(xhr.responseJSON && xhr.responseJSON.msg);
                        }
                    });
                };
                load();
            },
            // 渲染套餐权限树。
            rendertree: function (content) {
                $("#treeview")
                    .on('redraw.jstree', function () {
                        $(".layer-footer").attr("domrefresh", Math.random());
                    })
                    .jstree({
                        "themes": {"stripes": true},
                        "checkbox": {"keep_selected_style": false},
                        "types": {
                            "root": {"icon": "fa fa-folder-open"},
                            "menu": {"icon": "fa fa-folder-open"},
                            "file": {"icon": "fa fa-file-o"}
                        },
                        "plugins": ["checkbox", "types"],
                        "core": {
                            'check_callback': true,
                            "data": content
                        }
                    });
            }
        }
    };
    return Controller;
});
