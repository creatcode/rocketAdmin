<?php

namespace app\common\controller;

use app\tenant\library\AdminAuth;
use think\facade\Config;
use think\facade\Db;
use think\facade\Event;
use think\facade\Session;
use think\Model;

/**
 * 租户后台控制器基类
 */
class TenantBackend extends BackendBase
{

    /**
     * 无需登录的方法，同时也就不需要鉴权了
     * @var array
     */
    protected $noNeedLogin = [];

    /**
     * 无需鉴权的方法，但需要登录
     * @var array
     */
    protected $noNeedRight = [];

    /**
     * 布局模板
     * @var string
     */
    protected $layout = 'default';

    /**
     * 权限控制类
     * @var AdminAuth
     */
    protected $auth = null;

    /**
     * 模型对象
     * @var \think\Model
     */
    protected $model = null;

    /**
     * 快速搜索时执行查找的字段
     */
    protected $searchFields = 'id';

    /**
     * 是否关联查询
     */
    protected $relationSearch = false;

    /**
     * 是否开启数据限制
     * 支持auth/personal
     * 表示按权限判断/仅限个人
     * 默认为启用，会根据模型字段自动识别admin_id或shop_id
     */
    protected $dataLimit = 'auth';

    /**
     * 数据限制字段
     */
    protected $dataLimitField = '';

    /**
     * 数据限制开启时自动填充限制字段值
     */
    protected $dataLimitFieldAutoFill = true;

    /**
     * 是否开启Validate验证
     */
    protected $modelValidate = false;

    /**
     * 是否开启模型场景验证
     */
    protected $modelSceneValidate = false;

    /**
     * Multi方法可批量修改的字段
     */
    protected $multiFields = 'status';

    /**
     * Selectpage可显示的字段
     */
    protected $selectpageFields = '*';

    /**
     * 前台提交过来需要排除的字段数据
     */
    protected $excludeFields = "";

    /**
     * 导入文件首行类型
     * 支持comment/name
     * 表示注释或字段名
     */
    protected $importHeadType = 'comment';

    /**
     * 是否自动附加shop_id条件
     * 为null时按模型字段自动判断
     */
    protected $shopIdAutoCondition = null;

    /**
     * 是否自动填充admin_id
     * 为null时按模型字段自动判断
     */
    protected $adminIdFieldAutoFill = null;

    /**
     * 当前数据限制对应的数据表名
     */
    protected $dataLimitTableName = '';

    /**
     * 当前数据限制对应的数据库连接名
     */
    protected $dataLimitConnectionName = '';

    /**
     * belongsTo 关联外键归属校验规则
     */
    protected $tenantBelongsToRules = [];

    /**
     * 关联筛选字段映射
     */
    protected $tenantRelationFilterMap = [];

    /**
     * 引入租户后台控制器的traits
     */
    use \app\tenant\library\traits\Backend;

    public function initialize()
    {
        $modulename = $this->app->http->getName();
        $controllername = $this->request->controllerPath;
        $actionname = strtolower($this->request->action());

        // 节点名保持点号形态，与 im_auth_rule.name 一致
        $path = $controllername . '/' . $actionname;

        // 定义是否Addtabs请求
        !defined('IS_ADDTABS') && define('IS_ADDTABS', (bool) input("addtabs"));

        // 定义是否Dialog请求
        !defined('IS_DIALOG') && define('IS_DIALOG', (bool) input("dialog"));

        // 定义是否AJAX请求
        !defined('IS_AJAX') && define('IS_AJAX', $this->request->isAjax());

        // 检测IP是否允许
        check_ip_allowed();

        $this->auth = AdminAuth::instance();
        !defined('SHOP_ID') && define('SHOP_ID', (int) ($this->auth->shop_id ?? 0));

        // 设置当前请求的URI
        $this->auth->setRequestUri($path);
        // 检测是否需要验证登录
        if (!$this->auth->match($this->noNeedLogin)) {
            // 检测是否登录
            if (!$this->auth->isLogin()) {
                Event::trigger('tenant_nologin', $this);
                $url = Session::get('tenant.referer');
                $url = $url ? $url : $this->request->url();
                if (in_array($this->request->pathinfo(), ['/', 'index/index'])) {
                    $this->redirect((string) url('index/login', [], false), 302, ['referer' => $url]);
                    exit;
                }
                $this->error(__('Please login first'), (string) url('index/login', ['url' => $url]));
            }
            // 判断是否需要验证权限
            if (!$this->auth->match($this->noNeedRight)) {
                // 判断控制器和方法是否有对应权限
                if (!$this->auth->check($path)) {
                    Event::trigger('tenant_nopermission', $this);
                    $this->error(__('You have no permission'), '');
                }
            }
        }

        // 非选项卡时重定向
        if (!$this->request->isPost() && !IS_AJAX && !IS_ADDTABS && !IS_DIALOG && input("ref") == 'addtabs') {
            $url = preg_replace_callback("/([\?|&]+)ref=addtabs(&?)/i", function ($matches) {
                return $matches[2] == '&' ? $matches[1] : '';
            }, $this->request->url());
            $url = (string) url($url, [], false);
            //语言参数仅用于本次切换,不参与选项卡地址匹配
            $url = preg_replace_callback("/([\?|&]+)lang=[^&]*(&?)/i", function ($matches) {
                return $matches[2] == '&' ? $matches[1] : '';
            }, $url);
            $this->redirect((string) url('index/index', [], false), 302, ['referer' => $url]);
            exit;
        }

        // 设置面包屑导航数据
        $breadcrumb = [];
        if (!IS_DIALOG && !config('rocket.multiplenav') && config('rocket.breadcrumb')) {
            $breadcrumb = $this->auth->getBreadCrumb($path);
            array_pop($breadcrumb);
        }
        $this->view->breadcrumb = $breadcrumb;

        // 如果有使用模板布局
        if ($this->layout) {
            $this->view->engine()->layout('layout/' . $this->layout);
        }

        // 语言检测
        $lang = $this->app->lang->getLangSet();
        $lang = preg_match("/^([a-zA-Z\-_]{2,10})$/i", $lang) ? $lang : 'zh-cn';

        $site = Config::get("site");
        if ($this->auth->isLogin() && $this->auth->getShopId() > 0) {
            $tenantConfig = \app\tenant\model\TenantConfig::getValues($this->auth->getShopId());
            $site['name'] = $tenantConfig['name'] ?? $site['name'];
        }
        $site['version'] = $this->assetVersion((string)($site['version'] ?? ''));

        $upload = \app\common\model\Config::upload();

        // 上传信息配置后
        $upload = Event::trigger("upload_config_init", $upload, true) ?: $upload;

        // 配置信息
        $config = [
            'site'           => array_intersect_key($site, array_flip(['name', 'indexurl', 'cdnurl', 'version', 'timezone', 'languages'])),
            'upload'         => $upload,
            'modulename'     => $modulename,
            'controllername' => $controllername,
            'actionname'     => $actionname,
            'jsname'         => 'tenant/' . str_replace('.', '/', $controllername),
            'moduleurl'      => rtrim(dirname((string)url('index/index', [], false), 2), '/\\'),
            'language'       => $lang,
            'referer'        => Session::get("tenant.referer"),
        ];
        $config = array_merge($config, Config::get("view.tpl_replace_string") ?: []);

        Config::set(array_merge(Config::get('upload') ?: [], $upload), 'upload');

        // 配置信息后
        $config = Event::trigger("config_init", $config, true) ?: $config;
        // 加载当前控制器语言包
        $this->loadlang($controllername);
        // 渲染站点配置
        $this->view->assign('site', $site);
        // 渲染配置信息
        $this->view->assign('config', $config);
        // 渲染权限对象
        $this->view->assign('auth', $this->auth);
        // 渲染管理员对象
        $this->view->assign('admin', Session::get('tenant'));
    }

    /**
     * 获取当前模型实际使用的数据表名
     * @return string
     */
    protected function getModelTableName()
    {
        if (!$this->model) {
            return '';
        }
        try {
            if ($this->model instanceof Model) {
                return (string) $this->model->db()->getTable();
            }
            if (method_exists($this->model, 'getTable')) {
                return (string) $this->model->getTable();
            }
        } catch (\Throwable $e) {
            throw new \think\Exception(__('You have no permission'));
        }
        return '';
    }

    /**
     * 获取当前模型实际使用的数据库连接名
     * @return string
     */
    protected function getModelConnectionName()
    {
        if (!$this->model) {
            return '';
        }
        if (method_exists($this->model, 'getOption')) {
            $name = $this->model->getOption('connection');
            if (is_string($name)) {
                return $name;
            }
        }
        if (method_exists($this->model, 'getConnection')) {
            $name = $this->model->getConnection();
            if (is_string($name)) {
                return $name;
            }
        }
        return '';
    }

    /**
     * 读取指定连接的字段列表，无法确认时安全拒绝
     * @param string $table 完整表名
     * @param string $connection 连接配置名
     * @return array
     */
    protected function resolveTableFieldsOrFail($table, $connection = '')
    {
        if (!$this->auth || !$table) {
            throw new \think\Exception(__('You have no permission'));
        }
        try {
            return $this->auth->getTableFields($table, $connection === '' ? null : $connection);
        } catch (\Throwable $e) {
            throw new \think\Exception(__('You have no permission'));
        }
    }

    /**
     * 构建查询条件，支持按声明的关联字段筛选当前店铺数据
     * @param mixed $searchfields 快速搜索字段
     * @param mixed $relationSearch 是否关联查询
     * @return array
     */
    protected function buildparams($searchfields = null, $relationSearch = null)
    {
        $relationMap = $this->tenantRelationFilterMap ?? [];
        if (!$relationMap) {
            return parent::buildparams($searchfields, $relationSearch);
        }
        $filters = $this->extractTenantRelationFilters($relationMap);
        $result = parent::buildparams($searchfields, $relationSearch);
        if (!$filters) {
            return $result;
        }
        $baseWhere = $result[0];
        $result[0] = function ($query) use ($baseWhere, $filters) {
            if ($baseWhere instanceof \Closure) {
                $baseWhere($query);
            }
            $this->applyTenantRelationFilters($query, $filters);
        };
        return $result;
    }

    /**
     * 从请求筛选中提取关联字段条件并移除原始关联键
     * @param array $relationMap 关联筛选映射
     * @return array
     */
    protected function extractTenantRelationFilters(array $relationMap)
    {
        $rawFilter = $this->request->get('filter', '');
        $filter = is_array($rawFilter) ? $rawFilter : (array) json_decode((string) $rawFilter, true);
        if (!$filter) {
            return [];
        }
        $rawOp = $this->request->get('op', '');
        $op = is_array($rawOp) ? $rawOp : (array) json_decode((string) $rawOp, true);
        $filters = [];
        $remaining = [];
        $hadRelation = false;
        foreach ($filter as $key => $value) {
            if (!is_string($key) || strpos($key, '.') === false) {
                $remaining[$key] = $value;
                continue;
            }
            if (!preg_match('/^[a-zA-Z0-9_\-\.]+$/', $key)) {
                $this->error(__('Invalid parameters'));
            }
            [$prefix, $field] = explode('.', $key, 2);
            if (!isset($relationMap[$prefix])) {
                $remaining[$key] = $value;
                continue;
            }
            $rule = $relationMap[$prefix];
            if (!is_array($rule)) {
                $this->error(__('Invalid parameters'));
            }
            $allowedFields = array_map('strtolower', (array) ($rule['fields'] ?? []));
            if ($field === '' || !in_array(strtolower($field), $allowedFields, true)) {
                $this->error(__('Invalid parameters'));
            }
            $sym = $op[$key] ?? '=';
            $conditions = $this->buildTenantRelationConditions($field, $value, $sym);
            if (!$conditions) {
                $this->error(__('Invalid parameters'));
            }
            $filters[] = [
                'table'      => (string) ($rule['table'] ?? ''),
                'mainKey'    => (string) ($rule['mainKey'] ?? ''),
                'relationKey'=> (string) ($rule['relationKey'] ?? ''),
                'conditions' => $conditions,
            ];
            unset($op[$key]);
            $hadRelation = true;
        }
        if (!$hadRelation) {
            return [];
        }
        $get = $this->request->get(false);
        if (!is_array($get)) {
            $get = [];
        }
        $get['filter'] = json_encode($remaining, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($op) {
            $get['op'] = json_encode($op, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } else {
            unset($get['op']);
        }
        $this->request->withGet($get);
        return $filters;
    }

    /**
     * 将关联字段筛选值转换为安全的查询条件列表
     * @param string $field 关联表字段
     * @param mixed $value 筛选值
     * @param string $sym 操作符
     * @return array
     */
    protected function buildTenantRelationConditions($field, $value, $sym)
    {
        $sym = strtoupper(trim((string) $sym));
        if ($sym === '') {
            $sym = '=';
        }
        $v = is_array($value) ? $value : (is_scalar($value) || $value === null ? trim((string) $value) : null);
        if ($v === null) {
            $this->error(__('Invalid parameters'));
        }
        if (!is_array($v)) {
            if (in_array(strtoupper($v), ['NULL', 'NOT NULL'], true)) {
                $sym = strtoupper($v);
            }
            if (in_array($v, ['""', "''"], true)) {
                $v = '';
                $sym = '=';
            }
        }
        switch ($sym) {
            case '=':
            case '<>':
                return [[$field, $sym, (string) $v]];
            case 'LIKE':
            case 'NOT LIKE':
            case 'LIKE %...%':
            case 'NOT LIKE %...%':
                if (is_array($v)) {
                    return [];
                }
                return [[$field, trim(str_replace('%...%', '', $sym)), '%' . $v . '%']];
            case '>':
            case '>=':
            case '<':
            case '<=':
                if (!is_scalar($v) || !is_numeric($v)) {
                    $this->error(__('Invalid parameters'));
                }
                return [[$field, $sym, $v]];
            case 'FINDIN':
            case 'FINDINSET':
            case 'FIND_IN_SET':
                $items = is_array($v) ? $v : explode(',', str_replace(' ', ',', (string) $v));
                $conditions = [];
                foreach ($items as $item) {
                    if (is_scalar($item) && (string) $item !== '') {
                        $conditions[] = [$field, 'FIND IN SET', $item];
                    }
                }
                return $conditions;
            case 'IN':
            case 'IN(...)':
            case 'NOT IN':
            case 'NOT IN(...)':
                return [[$field, str_replace('(...)', '', $sym), is_array($v) ? $v : explode(',', (string) $v)]];
            case 'BETWEEN':
            case 'NOT BETWEEN':
                $arr = array_slice(explode(',', (string) $v), 0, 2);
                if (stripos((string) $v, ',') === false || !array_filter($arr, function ($val) {
                    return $val != '' && $val !== false && $val !== null;
                })) {
                    return [];
                }
                if ($arr[0] === '') {
                    $sym = $sym === 'BETWEEN' ? '<=' : '>';
                    $arr = $arr[1];
                } elseif ($arr[1] === '') {
                    $sym = $sym === 'BETWEEN' ? '>=' : '<';
                    $arr = $arr[0];
                }
                return [[$field, $sym, $arr]];
            case 'RANGE':
            case 'NOT RANGE':
                $rangeValue = str_replace(' - ', ',', (string) $v);
                $arr = array_slice(explode(',', $rangeValue), 0, 2);
                if (stripos($rangeValue, ',') === false || !array_filter($arr)) {
                    return [];
                }
                if ($arr[0] === '') {
                    $sym = $sym === 'RANGE' ? '<=' : '>';
                    $arr = $arr[1];
                } elseif ($arr[1] === '') {
                    $sym = $sym === 'RANGE' ? '>=' : '<';
                    $arr = $arr[0];
                }
                return [[$field, str_replace('RANGE', 'BETWEEN', $sym) . ' TIME', $arr]];
            case 'NULL':
            case 'IS NULL':
            case 'NOT NULL':
            case 'IS NOT NULL':
                return [[$field, strtolower(str_replace('IS ', '', $sym))]];
            default:
                return [];
        }
    }

    /**
     * 以当前店铺约束的关联子查询过滤主表记录
     * @param mixed $query 主查询对象
     * @param array $filters 关联筛选条件
     * @return void
     */
    protected function applyTenantRelationFilters($query, array $filters)
    {
        $shopId = (int) $this->auth->getShopId();
        foreach ($filters as $filter) {
            $table = (string) ($filter['table'] ?? '');
            $mainKey = (string) ($filter['mainKey'] ?? '');
            $relationKey = (string) ($filter['relationKey'] ?? '');
            $conditions = (array) ($filter['conditions'] ?? []);
            if (!preg_match('/^[A-Za-z0-9_]+$/', $table)
                || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $mainKey)
                || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $relationKey)
                || !$conditions) {
                throw new \think\Exception(__('Invalid parameters'));
            }
            $query->whereIn($mainKey, function ($sub) use ($table, $relationKey, $shopId, $conditions) {
                $sub->table($table)->where('shop_id', $shopId)->field($relationKey);
                foreach ($conditions as $condition) {
                    $sub->where(...$condition);
                }
            });
        }
    }

    /**
     * 获取数据限制的管理员ID
     * @return mixed
     */
    protected function getDataLimitAdminIds($field = null)
    {
        if (!$this->dataLimit) {
            return null;
        }
        $field = $field ?: $this->getDataLimitFieldName();
        if (!$field) {
            return null;
        }
        if ($field === 'shop_id') {
            return [$this->auth->getShopId()];
        }
        $adminIds = [];
        if (in_array($this->dataLimit, ['auth', 'personal'])) {
            if (in_array($field, ['id', 'admin_id'])) {
                if ($this->auth->isSuperAdmin()) {
                    return null;
                }
                $adminIds = $this->dataLimit == 'auth' ? $this->auth->getChildrenAdminIds(true) : [$this->auth->id];
            }
        }
        return $adminIds;
    }

    /**
     * 获取数据限制字段名
     * @return string
     */
    protected function getDataLimitFieldName()
    {
        if (!empty($this->dataLimitField) && $this->modelHasField($this->dataLimitField)) {
            return $this->dataLimitField;
        }
        foreach (['admin_id', 'shop_id'] as $field) {
            if ($this->modelHasField($field)) {
                return $field;
            }
        }
        return '';
    }

    /**
     * 获取模型需要附加的数据限制条件
     * @return array
     */
    protected function getDataLimitWhere()
    {
        $this->setShopAutoRelation();
        $where = [];
        if ($this->auth->isLogin() && $this->shopIdAutoCondition) {
            $where[] = ['shop_id', '=', $this->auth->getShopId()];
        }
        if (!$this->dataLimit) {
            return $where;
        }
        $field = $this->getDataLimitFieldName();
        $adminIds = $this->getDataLimitAdminIds($field);
        if ($field && is_array($adminIds) && !($field === 'shop_id' && $this->modelHasField('shop_id'))) {
            $where[] = [$field, 'in', $adminIds];
        }
        return $where;
    }

    /**
     * 自动填充数据限制相关字段
     * @param array $params
     * @return array
     */
    protected function fillDataLimitFields(array $params)
    {
        $this->setShopAutoRelation();
        if (!$this->auth->isLogin()) {
            return $params;
        }
        if ($this->shopIdAutoCondition) {
            $params['shop_id'] = $this->auth->getShopId();
        }
        if (!$this->dataLimit || !$this->dataLimitFieldAutoFill) {
            return $params;
        }
        if ($this->adminIdFieldAutoFill && !array_key_exists('admin_id', $params)) {
            $params['admin_id'] = $this->auth->id;
        }
        $dataLimitField = $this->getDataLimitFieldName();
        if ($dataLimitField === 'shop_id' && !array_key_exists('shop_id', $params)) {
            $params['shop_id'] = $this->auth->getShopId();
        }
        return $params;
    }

    /**
     * 获取数据表真实表名
     * @param string $table
     * @return string
     */
    protected function getRealTableName($table)
    {
        if (!$table) {
            return '';
        }
        $prefix = Config::get('database.connections.' . Config::get('database.default') . '.prefix');
        if ($prefix && stripos($table, $prefix) === 0) {
            return $table;
        }
        return Db::name($table)->getTable();
    }

    /**
     * 判断数据表是否存在 shop_id 字段
     * @param string $table
     * @return bool
     */
    protected function tableHasShopId($table)
    {
        $table = $this->getRealTableName($table);
        if (!$this->auth || !$table) {
            return false;
        }
        try {
            return $this->auth->tableHasField($table, 'shop_id');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 为查询对象追加当前租户 shop_id 条件
     * @param mixed  $query
     * @param string $table
     * @param string $field
     * @return mixed
     */
    protected function applyTenantShopWhere($query, $table, $field = 'shop_id')
    {
        if ($this->auth && $this->auth->isLogin() && $this->tableHasShopId($table)) {
            $query->where($field, '=', $this->auth->getShopId());
        }
        return $query;
    }

    /**
     * 判断模型是否包含指定字段
     * @param string $field
     * @return bool
     */
    protected function modelHasField($field)
    {
        $this->setShopAutoRelation();
        if (!$this->model || !$field) {
            return false;
        }
        if ($field === 'shop_id' && $this->shopIdAutoCondition !== null) {
            return $this->shopIdAutoCondition;
        }
        if ($field === 'admin_id' && $this->adminIdFieldAutoFill !== null) {
            return $this->adminIdFieldAutoFill;
        }
        $table = $this->getModelTableName();
        if (!$table) {
            throw new \think\Exception(__('You have no permission'));
        }
        $fields = $this->resolveTableFieldsOrFail($table, $this->getModelConnectionName());
        return in_array($field, $fields, true);
    }

    /**
     * 根据当前模型设置店铺自动关联信息
     * @return void
     */
    protected function setShopAutoRelation()
    {
        if (!$this->model) {
            return;
        }
        $table = $this->getModelTableName();
        if (!$table) {
            throw new \think\Exception(__('You have no permission'));
        }
        $connection = $this->getModelConnectionName();
        if ($this->dataLimitTableName !== $table || $this->dataLimitConnectionName !== $connection) {
            $this->dataLimitTableName = $table;
            $this->dataLimitConnectionName = $connection;
            $this->shopIdAutoCondition = null;
            $this->adminIdFieldAutoFill = null;
        }
        if ($this->shopIdAutoCondition !== null && $this->adminIdFieldAutoFill !== null) {
            return;
        }
        $fields = $this->resolveTableFieldsOrFail($table, $connection);
        if ($this->shopIdAutoCondition === null) {
            $this->shopIdAutoCondition = in_array('shop_id', $fields, true);
        }
        if ($this->adminIdFieldAutoFill === null) {
            $this->adminIdFieldAutoFill = in_array('admin_id', $fields, true);
        }
    }
}
