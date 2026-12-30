define(['jquery', 'backend', 'table'], function ($, undefined, Table) {

    // 已绑定令牌的页面集合，防止同一页面重复注册注入器
    var boundTokenNames = {};

    // 租户列表页独立令牌辅助：按当前表格 del/multi 地址精确识别本表请求，
    // 以页面级 jQuery prefilter 仅向命中地址的POST体追加命名令牌，并在响应后从 __token__ 头刷新令牌值；
    // 不改写全局 Fast.api.ajax，不触碰无关请求的URL、参数与回调
    var bindTableToken = function (tokenName) {
        var extend = ($ && $.fn && $.fn.bootstrapTable && $.fn.bootstrapTable.defaults && $.fn.bootstrapTable.defaults.extend) || {};
        var tokenInput = $("input[name='" + tokenName + "']");
        // 仅以本表实际配置的 del/multi 地址为目标（Table.api.multi 的undefined/空action请求同样走 multi_url）
        var targets = [];
        [extend.del_url, extend.multi_url].forEach(function (url) {
            if (!url) {
                return;
            }
            targets.push(url);
            // 请求相对地址发出后在 beforeSend 经 fixurl 补上模块前缀，两种形态都按本表目标精确匹配
            if (typeof Fast !== 'undefined' && Fast.api && Fast.api.fixurl) {
                var fixed = Fast.api.fixurl(url);
                if (fixed !== url) {
                    targets.push(fixed);
                }
            }
        });
        if (!tokenInput.length || !targets.length || boundTokenNames[tokenName]) {
            return false;
        }
        boundTokenNames[tokenName] = true;
        // 精确匹配本表地址（允许携带查询串），其余URL、外域与排序等地址一律不命中
        var isListTarget = function (url) {
            if (typeof url !== 'string' || !url) {
                return false;
            }
            return targets.some(function (target) {
                return url === target || url.indexOf(target + '?') === 0;
            });
        };
        // 同一页面的列表操作按点击顺序发送，只有收到前一请求的响应后才取下一枚令牌。
        var pending = [];
        var active = null;
        var expired = false;
        var multi = Table.api.multi;
        Table.api.multi = function (action, ids, table, element) {
            if (active || expired) {
                var urls = table.bootstrapTable('getOptions').extend;
                var data = element ? $(element).data() : {};
                var url = typeof data.url !== 'undefined' ? data.url : (action === 'del' ? urls.del_url : urls.multi_url);
                if (isListTarget(url)) {
                    if (expired) {
                        Toastr.error(__('Please reload this page'));
                        return;
                    }
                    pending.push({context: this, args: [action, $.isArray(ids) ? ids.slice() : ids, table, element]});
                    return;
                }
            }
            return multi.apply(this, arguments);
        };
        // 仅对命中地址的POST在已序列化的POST体后追加当前令牌；已有同名令牌不覆盖，success/error/complete回调原样保留
        $.ajaxPrefilter(function (options, originalOptions, xhr) {
            if (expired || (options.type || 'GET').toUpperCase() !== 'POST' || !isListTarget(options.url)) {
                return;
            }
            var needle = encodeURIComponent(tokenName) + '=';
            var body = typeof options.data === 'string' ? options.data : '';
            if (body.indexOf(needle) !== -1) {
                return;
            }
            // 会话中间件返回 409 HTML，先替换通用状态文本，再由 Fast 的错误回调统一提示。
            xhr.fail(function () {
                if (xhr.status === 409) {
                    xhr.statusText = __('Please reload this page');
                }
            });
            active = options;
            options.data = (body ? body + '&' : '') + needle + encodeURIComponent(tokenInput.val());
        });
        // 身份变化或页面失效时终止队列，普通业务失败仍沿用轮换后的令牌。
        $(document).ajaxComplete(function (event, xhr, settings) {
            if (!settings || settings !== active) {
                return;
            }
            var data = xhr && xhr.responseJSON && xhr.responseJSON.data;
            if ((data && data.list_page_expired === true) || (xhr && xhr.status === 409)) {
                expired = true;
                active = null;
                pending.length = 0;
                tokenInput.val('');
                return;
            }
            var token = xhr && typeof xhr.getResponseHeader === 'function' ? xhr.getResponseHeader('__token__') : null;
            if (typeof token === 'string' && token !== '') {
                tokenInput.val(token);
            }
            active = null;
            while (!active && pending.length) {
                var next = pending.shift();
                multi.apply(next.context, next.args);
            }
        });
        return true;
    };

    return {
        bindTableToken: bindTableToken
    };
});
