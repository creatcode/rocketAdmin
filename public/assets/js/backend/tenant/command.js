define(['jquery', 'bootstrap', 'backend', 'table', 'form'], function ($, undefined, Backend, Table, Form) {

    var indexTokenName = '__token_tenant_command_index__';

    var Controller = {
        index: function () {
            Table.api.init({
                extend: {
                    index_url: 'tenant.command/index',
                    add_url: 'tenant.command/add',
                    edit_url: '',
                    del_url: '',
                    multi_url: '',
                    table: 'tenant_command'
                }
            });

            var table = $("#table");
            table.bootstrapTable({
                url: $.fn.bootstrapTable.defaults.extend.index_url,
                pk: 'id',
                sortName: 'id',
                columns: [[
                    {checkbox: true},
                    {field: 'id', title: __('Id')},
                    {field: 'admin_id', title: __('执行管理员ID')},
                    {field: 'type', title: __('Type'), formatter: Table.api.formatter.search},
                    {field: 'type_text', title: __('Type'), operate: false},
                    {
                        field: 'command', title: __('Command'), operate: false, formatter: function (value) {
                            var input = $('<input type="text" class="form-control" readonly>');
                            input.attr('value', value == null ? '' : String(value));
                            return input.prop('outerHTML');
                        }
                    },
                    {
                        field: 'executetime', title: __('Executetime'), operate: 'RANGE',
                        addclass: 'datetimerange', formatter: Table.api.formatter.datetime
                    },
                    {
                        field: 'status', title: __('Status'), table: table,
                        custom: {successed: 'success', failured: 'danger'},
                        searchList: {successed: __('Successed'), failured: __('Failured')},
                        formatter: Table.api.formatter.status
                    },
                    {
                        field: 'createtime', title: __('Createtime'), operate: 'RANGE',
                        addclass: 'datetimerange', formatter: Table.api.formatter.datetime
                    },
                    {
                        field: 'operate', title: __('Operate'), table: table, events: Table.api.events.operate,
                        buttons: [
                            {
                                name: 'detail', title: __('Detail'), text: __('Detail'),
                                url: 'tenant.command/detail', icon: 'fa fa-list',
                                classname: 'btn btn-info btn-xs btn-dialog'
                            },
                            {
                                name: 'reexecute', title: __('Execute again'), text: __('Execute again'),
                                url: 'tenant.command/reexecute', icon: 'fa fa-repeat',
                                classname: 'btn btn-success btn-xs btn-reexecute',
                                confirm: __('Are you sure you want to execute this command again?')
                            }
                        ],
                        formatter: Table.api.formatter.operate
                    }
                ]]
            });

            Table.api.bindevent(table);
            var tokenInput = $("input[name='" + indexTokenName + "']");
            // 重跑失败也要显示命令输出，其他请求错误交给通用提示处理。
            var showResult = function (data, ret) {
                if (!data || data.result == null) {
                    return;
                }
                var message = ret && ret.code === 0 && ret.msg ? ret.msg + '\n\n' : '';
                Layer.alert($('<textarea class="form-control" cols="60" rows="5" readonly></textarea>').text(message + data.result).prop('outerHTML'), {
                    title: ret && ret.code === 0 ? __('Operation failed') : __('执行结果'),
                    shadeClose: true
                });
                table.bootstrapTable('refresh');
                return false;
            };

            $(document).on('click', '.btn-reexecute', function (e) {
                e.preventDefault();
                e.stopPropagation();
                var url = $(this).attr('href');
                var row = $(this).closest('tr');
                var command = row.find('input[readonly]').first().val() || '';
                var message = __('Are you sure you want to execute this command again?');
                if (/--(?:delete|force)=1(?:\s|$)/.test(command)) {
                    message += '<br>' + __('请确认强制覆盖或删除的目标，此操作可能无法恢复') +
                        $('<pre>').text(command).prop('outerHTML');
                }
                Layer.confirm(message, function (index) {
                    Layer.close(index);
                    var data = {};
                    data[indexTokenName] = tokenInput.val();
                    Fast.api.ajax({
                        url: url,
                        data: data,
                        complete: function (xhr) {
                            var token = xhr.getResponseHeader('__token__');
                            if (token) {
                                tokenInput.val(token);
                            }
                        }
                    }, showResult, showResult);
                });
                return false;
            });
        },
        add: function () {
            require(['bootstrap-select', 'bootstrap-select-lang']);
            var renderselect = function (select, data) {
                var html = [];
                for (var i = 0; i < data.length; i++) {
                    html.push($('<option></option>').val(data[i]).text(data[i]).prop('outerHTML'));
                }
                $(select).html(html.join(''));
                select.trigger('change');
                if (select.data('selectpicker')) {
                    select.selectpicker('refresh');
                }
                return select;
            };
            var refreshToken = function (xhr) {
                var token = xhr.getResponseHeader('__token__');
                if (token) {
                    $("input[name='__token__']").val(token);
                }
            };
            $(document).on('change', "select[name='table']", function () {
                var that = this;
                Fast.api.ajax({
                    url: 'tenant.command/get_field_list',
                    data: {table: $(that).val()}
                }, function (data) {
                    renderselect($('#fields'), data.fieldlist || []);
                    return false;
                });
                return false;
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
                    url: execute ? 'tenant.command/execute' : 'tenant.command/preview',
                    data: form.serialize(),
                    complete: function (xhr) {
                        refreshToken(xhr);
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
            if ($("select[name='table']").length) {
                $("select[name='table']").trigger('change');
            }
            Form.api.bindevent($("form[role=form]"));
        },
        detail: function () {
        },
        api: {
            bindevent: function () {
            }
        }
    };
    return Controller;
});
