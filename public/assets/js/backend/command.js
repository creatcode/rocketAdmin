define(['jquery', 'bootstrap', 'backend', 'table', 'form', 'template'], function ($, undefined, Backend, Table, Form, Template) {

    var indexTokenName = '__token_command_index__';

    var Controller = {
        index: function () {
            // 初始化表格参数配置
            Table.api.init({
                extend: {
                    index_url: 'command/index',
                    add_url: 'command/add',
                    edit_url: '',
                    del_url: 'command/del',
                    multi_url: 'command/multi',
                    table: 'command',
                }
            });

            var table = $("#table");
            var indexTokenInput = $("input[name='" + indexTokenName + "']");

            // 初始化表格
            table.bootstrapTable({
                url: $.fn.bootstrapTable.defaults.extend.index_url,
                pk: 'id',
                sortName: 'id',
                columns: [
                    [
                        {checkbox: true},
                        {field: 'id', title: __('Id')},
                        {field: 'admin_id', title: __('执行管理员ID')},
                        {field: 'type', title: __('Type'), formatter: Table.api.formatter.search},
                        {field: 'type_text', title: __('Type')},
                        {
                            field: 'command', title: __('Command'), renderDefault: false, formatter: function (value) {
                                var input = $('<input type="text" class="form-control" readonly>');
                                input.attr('value', value == null ? '' : String(value));
                                return input.prop('outerHTML');
                            }
                        },
                        {
                            field: 'executetime',
                            title: __('Executetime'),
                            operate: 'RANGE',
                            addclass: 'datetimerange',
                            formatter: Table.api.formatter.datetime
                        },
                        {
                            field: 'createtime',
                            title: __('Createtime'),
                            operate: 'RANGE',
                            addclass: 'datetimerange',
                            formatter: Table.api.formatter.datetime
                        },
                        {
                            field: 'updatetime',
                            title: __('Updatetime'),
                            operate: 'RANGE',
                            addclass: 'datetimerange',
                            formatter: Table.api.formatter.datetime
                        },
                        {
                            field: 'status',
                            title: __('Status'),
                            table: table,
                            custom: {"successed": 'success', "failured": 'danger'},
                            searchList: {"successed": __('Successed'), "failured": __('Failured')},
                            formatter: Table.api.formatter.status
                        },
                        {
                            field: 'operate',
                            title: __('Operate'),
                            buttons: [
                                {
                                    name: 'execute',
                                    title: __('Execute again'),
                                    text: __('Execute again'),
                                    url: 'command/execute',
                                    icon: 'fa fa-repeat',
                                    classname: 'btn btn-success btn-xs btn-reexecute'
                                },
                                {
                                    name: 'detail',
                                    title: __('Detail'),
                                    text: __('Detail'),
                                    url: 'command/detail',
                                    icon: 'fa fa-list',
                                    classname: 'btn btn-info btn-xs btn-dialog'
                                }
                            ],
                            table: table,
                            events: Table.api.events.operate,
                            formatter: Table.api.formatter.operate
                        }
                    ]
                ]
            });

            // 列表再次执行使用独立令牌，响应后刷新令牌并防止重复操作
            var reexecuteBusy = false; // 页面级忙碌状态，防止重复确认回调或跨按钮并发提交
            // 重跑失败也要显示命令输出，其他请求错误交给通用提示处理。
            var showResult = function (data, ret) {
                if (!data || data.result == null) {
                    return;
                }
                var message = ret && ret.code === 0 && ret.msg ? ret.msg + '\n\n' : '';
                Layer.alert($('<textarea class="form-control" cols="60" rows="5" readonly></textarea>').text(message + data.result).prop('outerHTML'), {
                    title: ret && ret.code === 0 ? __('Operation failed') : __("执行结果"),
                    shadeClose: true
                });
                table.bootstrapTable('refresh');
                return false;
            };

            $(document).off('click.commandReexecute', '.btn-reexecute').on('click.commandReexecute', '.btn-reexecute', function (e) {
                e.preventDefault();
                e.stopPropagation();
                var that = this;
                if (reexecuteBusy) {
                    return false;
                }
                var url = $(that).attr('href');
                if (!indexTokenInput.length || !indexTokenInput.val()) {
                    return false;
                }
                // 请求可能在弹窗关闭动画结束前完成，每个确认框只处理一次。
                var confirmed = false;
                var row = $(this).closest('tr');
                var command = row.find('input[readonly]').first().val() || '';
                var message = __('Are you sure you want to execute this command again?');
                if (/--(?:delete|force)=1(?:\s|$)/.test(command)) {
                    message += '<br>' + __('请确认强制覆盖或删除的目标，此操作可能无法恢复') +
                        $('<pre>').text(command).prop('outerHTML');
                }
                Layer.confirm(message, function (layerIndex) {
                    if (confirmed) {
                        return;
                    }
                    confirmed = true;
                    Layer.close(layerIndex);
                    if (reexecuteBusy) {
                        return;
                    }
                    var data = {};
                    data[indexTokenName] = indexTokenInput.val();
                    reexecuteBusy = true;
                    try {
                        Fast.api.ajax({
                            url: url,
                            data: data,
                            complete: function (xhr) {
                                var token = xhr && xhr.getResponseHeader ? xhr.getResponseHeader('__token__') : null;
                                if (token) {
                                    indexTokenInput.val(token);
                                }
                                reexecuteBusy = false;
                            }
                        }, showResult, showResult);
                    } catch (err) {
                        // 发送本身异常时立即释放页面忙碌状态
                        reexecuteBusy = false;
                        throw err;
                    }
                });
                return false;
            });

            // 为表格绑定事件
            Table.api.bindevent(table);
        },
        add: function () {
            require(['bootstrap-select', 'bootstrap-select-lang']);
            var mainfields = [];
            var relationfields = {};
            var maintable = Config.relationTables || [];
            var relationtable = [];
            var relationmode = ["belongsto", "hasone"];

            var renderselect = function (select, data) {
                var html = [];
                for (var i = 0; i < data.length; i++) {
                    html.push($('<option></option>').val(data[i]).text(data[i]).prop('outerHTML'));
                }
                $(select).html(html.join(""));
                select.trigger("change");
                if (select.data("selectpicker")) {
                    select.selectpicker('refresh');
                }
                return select;
            };

            var refreshFormToken = function (xhr) {
                var token = xhr && xhr.getResponseHeader ? xhr.getResponseHeader('__token__') : null;
                if (token) {
                    $("input[name='__token__']").val(token);
                }
            };

            $(document).on('change', "input[name='isrelation']", function () {
                $("#relation-zone").toggleClass("hide", !$(this).prop("checked"));
            });
            $(document).on('change', "select[name='table']", function () {
                var that = this;
                Fast.api.ajax({
                    url: "command/get_field_list",
                    data: {table: $(that).val()},
                }, function (data, ret) {
                    mainfields = data.fieldlist;
                    $("#relation-zone .relation-item").remove();
                    renderselect($("#fields"), mainfields);
                    return false;
                });
                return false;
            });
            $(document).on('click', "a.btn-newrelation", function () {
                var that = this;
                var index = parseInt($(that).data("index")) + 1;
                var content = Template("relationtpl", {index: index});
                content = $(content.replace(/\[index\]/, index));
                $(this).data("index", index);
                $(content).insertBefore($(that).closest(".row"));
                $('select', content).selectpicker();
                var exists = [$("select[name='table']").val()];
                $("select.relationtable").each(function () {
                    exists.push($(this).val());
                });
                relationtable = [];
                $.each(maintable, function (i, j) {
                    if ($.inArray(j, exists) < 0) {
                        relationtable.push(j);
                    }
                });
                renderselect($("select.relationtable", content), relationtable);
                $("select.relationtable", content).trigger("change");
            });
            $(document).on('click', "a.btn-removerelation", function () {
                $(this).closest(".row").remove();
            });
            $(document).on('change', "#relation-zone select.relationmode", function () {
                var table = $("select.relationtable", $(this).closest(".row")).val();
                var that = this;
                Fast.api.ajax({
                    url: "command/get_field_list",
                    data: {table: table},
                }, function (data, ret) {
                    renderselect($(that).closest(".row").find("select.relationprimarykey"), $(that).val() == 'belongsto' ? data.fieldlist : mainfields);
                    renderselect($(that).closest(".row").find("select.relationforeignkey"), $(that).val() == 'hasone' ? data.fieldlist : mainfields);
                    return false;
                });
            });
            $(document).on('change', "#relation-zone select.relationtable", function () {
                var that = this;
                Fast.api.ajax({
                    url: "command/get_field_list",
                    data: {table: $(that).val()},
                }, function (data, ret) {
                    renderselect($(that).closest(".row").find("select.relationmode"), relationmode);
                    renderselect($(that).closest(".row").find("select.relationfields"), mainfields)
                    renderselect($(that).closest(".row").find("select.relationforeignkey"), data.fieldlist)
                    renderselect($(that).closest(".row").find("select.relationfields"), data.fieldlist)
                    return false;
                });
            });
            // 固定预览时的业务参数，令牌轮换不改变预览内容。
            var commandFields = function (form) {
                return $.param($.grep(form.serializeArray(), function (field) {
                    return field.name !== '__token__';
                }));
            };
            // 强制覆盖或删除必须先核对本次预览，修改参数后重新预览。
            $(document).on('click', '.btn-command, .btn-execute', function () {
                var form = $(this).closest('form');
                if (form.data('executing')) {
                    return false;
                }
                var execute = $(this).hasClass('btn-execute');
                var fields = commandFields(form);
                var preview = form.data('impactPreview');
                var result = $("textarea[rel=result]", form);
                if (execute && form.find("input[name='force']:checked, input[name='delete']:checked").filter("[value='1']").length) {
                    if (!preview || preview.fields !== fields) {
                        result.val(__('请先点击生成命令行，核对当前参数和受影响文件或菜单'));
                        return false;
                    }
                    if (!window.confirm(__('确认执行强制覆盖或删除？此操作可能无法恢复') + '\n' + preview.text)) {
                        return false;
                    }
                }
                form.removeData('impactPreview').data('executing', true);
                result.val('');
                if (!execute) {
                    $("textarea[rel=command]", form).val('');
                }
                Fast.api.ajax({
                    url: execute ? 'command/command/action/execute' : 'command/command/action/command',
                    data: form.serialize(),
                    complete: function (xhr) {
                        refreshFormToken(xhr);
                        form.data('executing', false);
                    }
                }, function (data) {
                    if (!execute) {
                        var impact = (data.impact || []).join('\n');
                        $("textarea[rel=command]", form).val(data.command);
                        result.val(impact);
                        form.data('impactPreview', {fields: fields, text: data.command + '\n' + impact});
                    } else {
                        result.val(data.result || '');
                        if (window.parent && window.parent.$) {
                            window.parent.$('.toolbar .btn-refresh').trigger('click');
                        }
                        top.window.Fast.api.refreshmenu();
                    }
                    return false;
                }, function (data) {
                    if (data && data.result != null) {
                        result.val(data.result);
                        if (window.parent && window.parent.$) {
                            window.parent.$('.toolbar .btn-refresh').trigger('click');
                        }
                    }
                });
            });
            if ($("select[name='table']").val()) {
                $("select[name='table']").trigger("change");
            }
            Controller.api.bindevent();
        },
        edit: function () {
            Controller.api.bindevent();
        },
        api: {
            bindevent: function () {
                Form.api.bindevent($("form[role=form]"));
            }
        }
    };
    return Controller;
});
