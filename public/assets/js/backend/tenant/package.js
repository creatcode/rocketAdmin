define(['jquery', 'bootstrap', 'backend', 'table', 'form', 'jstree'], function ($, undefined, Backend, Table, Form, undefined) {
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
            bindevent: function () {
                Form.api.bindevent($("form[role=form]"), null, null, function () {
                    if ($("#treeview").length > 0) {
                        var rules = $("#treeview").jstree("get_all_checked");
                        $("input[name='row[rules]']").val(rules.join(','));
                    }
                    return true;
                });
                $(document).on("click", "#checkall", function () {
                    $("#treeview").jstree($(this).prop("checked") ? "check_all" : "uncheck_all");
                });
                $(document).on("click", "#expandall", function () {
                    $("#treeview").jstree($(this).prop("checked") ? "open_all" : "close_all");
                });
                Controller.api.loadtree();
            },
            loadtree: function () {
                $.ajax({
                    url: "tenant.package/roletree",
                    type: 'post',
                    dataType: 'json',
                    data: {id: $("#treeview").data("id") || 0},
                    success: function (ret) {
                        if (ret.code === 1) {
                            Controller.api.rendertree(ret.data || []);
                        } else {
                            Backend.api.toastr.error(ret.msg);
                        }
                    },
                    error: function (e) {
                        Backend.api.toastr.error(e.message);
                    }
                });
            },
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
