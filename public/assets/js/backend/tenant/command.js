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
            $(document).on('click', '.btn-reexecute', function (e) {
                e.preventDefault();
                e.stopPropagation();
                var url = $(this).attr('href');
                Layer.confirm($(this).data('confirm') || __('Are you sure you want to execute this command again?'), function (index) {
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
                    }, function (data) {
                        Layer.alert($('<textarea class="form-control" cols="60" rows="5" readonly></textarea>').text(data.result || '').prop('outerHTML'), {
                            title: __('执行结果'),
                            shadeClose: true
                        });
                        table.bootstrapTable('refresh');
                        return false;
                    });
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
            $(document).on('click', '.btn-command', function () {
                var form = $(this).closest('form');
                var textarea = $("textarea[rel=command]", form);
                textarea.val('');
                Fast.api.ajax({
                    url: 'tenant.command/preview',
                    data: form.serialize(),
                    complete: refreshToken
                }, function (data) {
                    textarea.val(data.command || '');
                    return false;
                });
            });
            $(document).on('click', '.btn-execute', function () {
                var form = $(this).closest('form');
                var textarea = $("textarea[rel=result]", form);
                textarea.val('');
                Fast.api.ajax({
                    url: 'tenant.command/execute',
                    data: form.serialize(),
                    complete: refreshToken
                }, function (data) {
                    textarea.val(data.result || '');
                    if (window.parent && window.parent.$) {
                        window.parent.$('.toolbar .btn-refresh').trigger('click');
                    }
                    return false;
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
