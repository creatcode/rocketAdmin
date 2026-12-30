define(['jquery', 'bootstrap', 'backend', 'table', 'form', 'jstree'], function ($, undefined, Backend, Table, Form, undefined) {
    // 读取选中的栏目
    $.jstree.core.prototype.get_all_checked = function (full) {
        var obj = this.get_selected(), i, j;
        for (i = 0, j = obj.length; i < j; i++) {
            obj = obj.concat(this.get_node(obj[i]).parents);
        }
        obj = $.grep(obj, function (v, i, a) {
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
            // 初始化表格参数配置
            Table.api.init({
                extend: {
                    "index_url": "auth.tenant_auth_group/index",
                    "add_url": "auth.tenant_auth_group/add",
                    "edit_url": "auth.tenant_auth_group/edit",
                    "del_url": "auth.tenant_auth_group/del",
                    "multi_url": "auth.tenant_auth_group/multi",
                }
            });

            var table = $("#table");

            // 在表格内容渲染完成后的回调事件
            table.on('post-body.bs.table', function (e, json) {
                $("tbody tr[data-index]", this).each(function () {
                    if (Config.tenant.group_ids.indexOf(parseInt(parseInt($("td:eq(1)", this).text()))) > -1) {
                        $("input[type=checkbox]", this).prop("disabled", true);
                    }
                });
            });

            // 初始化表格
            table.bootstrapTable({
                url: $.fn.bootstrapTable.defaults.extend.index_url,
                columns: [
                    [
                        {field: 'state', checkbox: true,},
                        {field: 'id', title: 'ID'},
                        {field: 'pid', title: __('Parent')},
                        {field: 'name', title: __('Name'), align: 'left', formatter:function (value, row, index) {
                                return value.toString().replace(/(&|&amp;)nbsp;/g, '&nbsp;');
                            }
                        },
                        {field: 'status', title: __('Status'), formatter: Table.api.formatter.status},
                        {
                            field: 'operate', title: __('Operate'), table: table, events: Table.api.events.operate, formatter: function (value, row, index) {
                                if (Config.tenant.group_ids.indexOf(parseInt(row.id)) > -1) {
                                    return '';
                                }
                                return Table.api.formatter.operate.call(this, value, row, index);
                            }
                        }
                    ]
                ],
                pagination: false,
                search: false,
                commonSearch: false,
            });

            // 为表格绑定事件
            Table.api.bindevent(table); // 当内容渲染完成后

        },
        add: function () {
            Controller.api.bindevent();
        },
        edit: function () {
            Controller.api.bindevent();
        },
        api: {
            bindevent: function () {
                if (typeof Controller.api._disposeRoleTree === "function") {
                    Controller.api._disposeRoleTree();
                }
                var $form = $("form[role=form]");
                var state = {
                    status: "idle",
                    requestSeq: 0,
                    readySeq: 0,
                    activeXhr: null,
                    loadedPid: null,
                    treeInstance: null,
                    disposed: false
                };

                // 获取当前权限树容器对应的 jsTree 实例
                var getTreeInstance = function ($treeview) {
                    if ($treeview.length === 0) {
                        return null;
                    }
                    if ($.jstree && typeof $.jstree.reference === "function") {
                        return $.jstree.reference($treeview) || null;
                    }
                    if (typeof $treeview.jstree === "function") {
                        var instance = $treeview.jstree(true);
                        return (instance && instance !== $treeview) ? instance : null;
                    }
                    return null;
                };

                // 同步提交按钮禁用状态，避免权限树未就绪时误提交
                var setSubmitDisabled = function (disabled) {
                    var isDisabled = !!disabled;
                    $(".layer-footer [type=submit],.fixed-footer [type=submit],.normal-footer [type=submit]", $form)
                        .prop("disabled", isDisabled)
                        .toggleClass("disabled", isDisabled);
                };

                // 销毁已有权限树实例并清空容器内容
                var destroyTree = function ($treeview) {
                    if ($treeview.length === 0) {
                        return;
                    }
                    $treeview.off("redraw.jstree ready.jstree.roletree");
                    $treeview.jstree("destroy");
                    $treeview.empty();
                };

                // 在权限树容器内展示加载中或加载失败重试提示
                var renderTreeStatus = function ($treeview, type, message) {
                    destroyTree($treeview);
                    if ($treeview.length === 0) {
                        return;
                    }
                    if (type === "loading") {
                        $treeview.append($('<div class="text-muted roletree-status"></div>').text(message));
                        return;
                    }
                    var $box = $('<div class="text-danger roletree-status"></div>');
                    $box.append($('<span class="roletree-error-text"></span>').text(message));
                    $box.append(' ');
                    $box.append($('<a href="javascript:;" class="btn-roletree-retry"></a>').text(__('点击重试')));
                    $treeview.append($box);
                };

                // 提取异步请求失败提示文本，兼容 jQuery jqXHR 与异常对象
                var extractAjaxError = function (e, errorThrown) {
                    if (e && e.responseJSON && e.responseJSON.msg) {
                        return e.responseJSON.msg;
                    }
                    if (e && e.message) {
                        return e.message;
                    }
                    if (errorThrown && typeof errorThrown === "string") {
                        return errorThrown;
                    }
                    if (e && e.statusText && e.statusText !== "error") {
                        return e.statusText;
                    }
                    return __('Operation failed');
                };

                // 清理未完成的权限树请求与事件绑定，防止弹窗关闭后旧回调写回
                var dispose = function () {
                    if (state.disposed) {
                        return;
                    }
                    state.disposed = true;
                    state.requestSeq++;
                    state.readySeq = 0;
                    state.treeInstance = null;
                    if (state.activeXhr && typeof state.activeXhr.abort === "function") {
                        state.activeXhr.abort();
                    }
                    state.activeXhr = null;
                    $("#treeview").off("redraw.jstree ready.jstree.roletree");
                    $(document).off(".roletree");
                    if (typeof window !== "undefined") {
                        $(window).off(".roletree");
                    }
                    $form.off(".roletree");
                };

                // 按当前上级角色异步加载权限树，仅接受最新请求与当次树就绪事件
                var loadRoleTree = function ($select) {
                    if (state.disposed || $select.length === 0) {
                        return false;
                    }
                    var pid = $select.data("pid");
                    var id = $select.data("id");
                    var selectedPid = $select.val();
                    if (typeof id !== "undefined" && id !== "" && selectedPid == id) {
                        $("option[value='" + pid + "']", $select).prop("selected", true).change();
                        Backend.api.toastr.error(__('Can not change the parent to self'));
                        return false;
                    }
                    if (state.activeXhr && typeof state.activeXhr.abort === "function") {
                        state.activeXhr.abort();
                    }
                    state.activeXhr = null;
                    var currentSeq = ++state.requestSeq;
                    var requestPid = selectedPid === null || typeof selectedPid === "undefined" ? "" : String(selectedPid);
                    state.status = "loading";
                    state.loadedPid = null;
                    state.readySeq = 0;
                    state.treeInstance = null;
                    $("#checkall, #expandall").prop("checked", false);
                    setSubmitDisabled(true);
                    renderTreeStatus($("#treeview"), "loading", __('Loading') + '...');

                    var xhr = $.ajax({
                        url: "auth.tenant_auth_group/roletree",
                        type: 'post',
                        dataType: 'json',
                        data: {id: id, pid: selectedPid},
                        success: function (ret) {
                            if (state.disposed || currentSeq !== state.requestSeq) {
                                return;
                            }
                            var $treeview = $("#treeview");
                            if ($treeview.length === 0) {
                                state.status = "error";
                                state.loadedPid = null;
                                state.readySeq = 0;
                                state.treeInstance = null;
                                setSubmitDisabled(true);
                                return;
                            }
                            if (ret && ret.hasOwnProperty("code") && ret.code === 1 && ret.hasOwnProperty("data") && $.isArray(ret.data)) {
                                destroyTree($treeview);
                                var expectedInstance = null;
                                $treeview.on("ready.jstree.roletree", function (e, eventData) {
                                    if (state.disposed || currentSeq !== state.requestSeq) {
                                        return;
                                    }
                                    var currentInstance = getTreeInstance($treeview);
                                    if (expectedInstance && currentInstance && currentInstance !== expectedInstance) {
                                        return;
                                    }
                                    if (eventData && eventData.instance && expectedInstance && eventData.instance !== expectedInstance) {
                                        return;
                                    }
                                    var $pidSelect = $("select[name='row[pid]']", $form);
                                    var currentPid = $pidSelect.length > 0 && $pidSelect.val() !== null && typeof $pidSelect.val() !== "undefined" ? String($pidSelect.val()) : "";
                                    if ($pidSelect.length > 0 && currentPid !== requestPid) {
                                        return;
                                    }
                                    $treeview.off("ready.jstree.roletree");
                                    state.status = "ready";
                                    state.loadedPid = requestPid;
                                    state.readySeq = currentSeq;
                                    state.treeInstance = (eventData && eventData.instance) || currentInstance || expectedInstance;
                                    setSubmitDisabled(false);
                                });
                                Controller.api.rendertree(ret.data);
                                expectedInstance = getTreeInstance($treeview);
                                if (state.status === "ready" && state.readySeq === currentSeq && !state.treeInstance) {
                                    state.treeInstance = expectedInstance;
                                }
                            } else {
                                var msg = (ret && ret.msg) ? ret.msg : __('Operation failed');
                                state.status = "error";
                                state.loadedPid = null;
                                state.readySeq = 0;
                                state.treeInstance = null;
                                renderTreeStatus($treeview, "error", msg);
                                setSubmitDisabled(true);
                                Backend.api.toastr.error(msg);
                            }
                        },
                        error: function (e, textStatus, errorThrown) {
                            if (state.disposed || currentSeq !== state.requestSeq || textStatus === "abort") {
                                return;
                            }
                            var msg = extractAjaxError(e, errorThrown);
                            state.status = "error";
                            state.loadedPid = null;
                            state.readySeq = 0;
                            state.treeInstance = null;
                            renderTreeStatus($("#treeview"), "error", msg);
                            setSubmitDisabled(true);
                            Backend.api.toastr.error(msg);
                        },
                        complete: function () {
                            if (currentSeq === state.requestSeq) {
                                state.activeXhr = null;
                            }
                        }
                    });
                    if (state.status === "loading" && currentSeq === state.requestSeq && !state.disposed) {
                        state.activeXhr = xhr;
                    }
                    return true;
                };

                Controller.api._disposeRoleTree = dispose;

                Form.api.bindevent($form, null, null, function () {
                    var $treeview = $("#treeview");
                    if ($treeview.length > 0) {
                        var $pidSelect = $("select[name='row[pid]']", $form);
                        var currentPid = $pidSelect.length > 0 && $pidSelect.val() !== null && typeof $pidSelect.val() !== "undefined" ? String($pidSelect.val()) : "";
                        var currentInstance = getTreeInstance($treeview);
                        var instanceMismatch = !!(state.treeInstance && currentInstance && currentInstance !== state.treeInstance);
                        if (
                            state.status !== "ready" ||
                            state.readySeq !== state.requestSeq ||
                            ($pidSelect.length > 0 && state.loadedPid !== currentPid) ||
                            instanceMismatch
                        ) {
                            Backend.api.toastr.error(state.status === "loading" ? __('权限树正在加载中，请稍候再提交') : __('权限树加载失败，请重试后再提交'));
                            return false;
                        }
                        var r = $treeview.jstree("get_all_checked");
                        if (!$.isArray(r)) {
                            Backend.api.toastr.error(__('权限树加载失败，请重试后再提交'));
                            return false;
                        }
                        $("input[name='row[rules]']", $form).val(r.join(','));
                    }
                    return true;
                });
                // 渲染权限节点树
                // 变更级别后需要重建节点树
                $(document).off(".roletree");
                $(document).on("change.roletree", "select[name='row[pid]']", function () {
                    return loadRoleTree($(this));
                });
                $(document).on("click.roletree", "#treeview .btn-roletree-retry", function (e) {
                    if (e && typeof e.preventDefault === "function") {
                        e.preventDefault();
                    }
                    var $pidSelect = $("select[name='row[pid]']", $form);
                    if ($pidSelect.length > 0) {
                        loadRoleTree($pidSelect);
                    }
                });
                // 全选和展开
                $(document).on("click.roletree", "#checkall", function () {
                    if (state.status !== "ready") {
                        return;
                    }
                    $("#treeview").jstree($(this).prop("checked") ? "check_all" : "uncheck_all");
                });
                $(document).on("click.roletree", "#expandall", function () {
                    if (state.status !== "ready") {
                        return;
                    }
                    $("#treeview").jstree($(this).prop("checked") ? "open_all" : "close_all");
                });
                $form.off(".roletree").on("click.roletree", ".layer-close", dispose);
                if (typeof window !== "undefined") {
                    $(window).off(".roletree").on("beforeunload.roletree unload.roletree", dispose);
                }
                $("select[name='row[pid]']").trigger("change");
            },
            rendertree: function (content) {
                $("#treeview")
                    .off('redraw.jstree')
                    .on('redraw.jstree', function (e) {
                        $(".layer-footer").attr("domrefresh", Math.random());
                    })
                    .jstree({
                        "themes": {"stripes": true},
                        "checkbox": {
                            "keep_selected_style": false,
                        },
                        "types": {
                            "root": {
                                "icon": "fa fa-folder-open",
                            },
                            "menu": {
                                "icon": "fa fa-folder-open",
                            },
                            "file": {
                                "icon": "fa fa-file-o",
                            }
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

