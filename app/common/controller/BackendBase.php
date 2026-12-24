<?php

namespace app\common\controller;

use app\BaseController;
use app\common\library\SelectPage;
use think\Exception;

/**
 * 后台控制器公共基类
 *
 * 只保留查询条件、数据限制与 Selectpage 等与具体应用无关的能力。
 */
abstract class BackendBase extends BaseController
{
    /**
     * 权限控制类
     * @var \app\admin\library\AdminAuth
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
     * 是否是关联查询
     */
    protected $relationSearch = false;

    /**
     * 是否开启数据限制
     * 支持auth/personal
     * 表示按权限判断/仅限个人
     * 默认为禁用,若启用请务必保证表中存在admin_id字段
     */
    protected $dataLimit = false;

    /**
     * 数据限制字段
     */
    protected $dataLimitField = 'admin_id';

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
     * 前台提交过来,需要排除的字段数据
     */
    protected $excludeFields = "";

    /**
     * 导入文件首行类型
     * 支持comment/name
     * 表示注释或字段名
     */
    protected $importHeadType = 'comment';

    /**
     * 生成查询所需要的条件,排序方式
     * @param mixed   $searchfields   快速查询的字段
     * @param boolean $relationSearch 是否关联查询
     * @return array
     */
    protected function buildparams($searchfields = null, $relationSearch = null)
    {
        $searchfields = is_null($searchfields) ? $this->searchFields : $searchfields;
        $relationSearch = is_null($relationSearch) ? $this->relationSearch : $relationSearch;
        $search = $this->request->get("search", '');
        $filter = $this->request->get("filter", '');
        $op = $this->request->get("op", '', 'trim');
        $sort = $this->request->get("sort", !empty($this->model) && $this->model->getPk() ? $this->model->getPk() : 'id');
        $order = $this->request->get("order", "DESC");
        $offset = max(0, $this->request->get("offset/d", 0));
        $limit = max(0, $this->request->get("limit/d", 0));
        // 未指定 limit 时默认 20 条/页，上限 1000 防止单次分页过大拖垮内存
        $limit = min(1000, $limit ?: 20);
        //新增自动计算页码
        $page = intval($offset / $limit) + 1;
        if ($this->request->has("page")) {
            $page = max(1, $this->request->get("page/d", 1));
        }

        $filter = (array)json_decode($filter, true);
        $op = (array)json_decode($op, true);
        $filter = $filter ?: [];
        $where = [];
        $alias = [];
        $name = '';
        $aliasName = '';
        if (!empty($this->model) && $relationSearch) {
            $name = $this->model->getTable();
            $alias[$name] = parse_name(basename(str_replace('\\', '/', get_class($this->model))));
            $aliasName = $alias[$name] . '.';
        }
        $sort = preg_replace('/[^a-zA-Z0-9_\.,]/', '', (string)$sort);
        $sort = trim($sort, ',');
        $sort = $sort ?: (!empty($this->model) && $this->model->getPk() ? $this->model->getPk() : 'id');
        $order = strtoupper((string)$order) === 'ASC' ? 'ASC' : 'DESC';
        $sortArr = explode(',', $sort);
        foreach ($sortArr as $index => &$item) {
            $item = stripos($item, ".") === false ? $aliasName . trim($item) : $item;
        }
        unset($item);
        $sort = implode(',', $sortArr);
        foreach ($this->getDataLimitWhere() as $item) {
            $field = stripos($item[0], ".") === false ? $aliasName . $item[0] : $item[0];
            $where[] = [$field, $item[1], $item[2]];
        }
        if ($search) {
            $searcharr = is_array($searchfields) ? $searchfields : explode(',', $searchfields);
            foreach ($searcharr as $k => &$v) {
                $v = stripos($v, ".") === false ? $aliasName . $v : $v;
            }
            unset($v);
            $where[] = [implode("|", $searcharr), "LIKE", "%{$search}%"];
        }
        foreach ($filter as $k => $v) {
            if (!preg_match('/^[a-zA-Z0-9_\-\.]+$/', $k)) {
                continue;
            }
            $sym = $op[$k] ?? '=';
            if (stripos($k, ".") === false) {
                $k = $aliasName . $k;
            }
            $v = !is_array($v) ? trim($v) : $v;
            $sym = strtoupper($op[$k] ?? $sym);
            //null和空字符串特殊处理
            if (!is_array($v)) {
                if (in_array(strtoupper($v), ['NULL', 'NOT NULL'])) {
                    $sym = strtoupper($v);
                }
                if (in_array($v, ['""', "''"])) {
                    $v = '';
                    $sym = '=';
                }
            }

            switch ($sym) {
                case '=':
                case '<>':
                    $where[] = [$k, $sym, (string)$v];
                    break;
                case 'LIKE':
                case 'NOT LIKE':
                case 'LIKE %...%':
                case 'NOT LIKE %...%':
                    $where[] = [$k, trim(str_replace('%...%', '', $sym)), "%{$v}%"];
                    break;
                case '>':
                case '>=':
                case '<':
                case '<=':
                    if (!is_scalar($v) || !is_numeric($v)) {
                        $this->error(__('Invalid parameters'));
                    }
                    $where[] = [$k, $sym, $v];
                    break;
                case 'FINDIN':
                case 'FINDINSET':
                case 'FIND_IN_SET':
                    $v = is_array($v) ? $v : explode(',', str_replace(' ', ',', $v));
                    foreach ($v as $item) {
                        if (is_scalar($item) && $item !== '') {
                            $where[] = [$k, 'FIND IN SET', $item];
                        }
                    }
                    break;
                case 'IN':
                case 'IN(...)':
                case 'NOT IN':
                case 'NOT IN(...)':
                    $where[] = [$k, str_replace('(...)', '', $sym), is_array($v) ? $v : explode(',', $v)];
                    break;
                case 'BETWEEN':
                case 'NOT BETWEEN':
                    $arr = array_slice(explode(',', $v), 0, 2);
                    if (stripos($v, ',') === false || !array_filter($arr, function ($val) {
                        return $val != '' && $val !== false && $val !== null;
                    })) {
                        continue 2;
                    }
                    //当出现一边为空时改变操作符
                    if ($arr[0] === '') {
                        $sym = $sym == 'BETWEEN' ? '<=' : '>';
                        $arr = $arr[1];
                    } elseif ($arr[1] === '') {
                        $sym = $sym == 'BETWEEN' ? '>=' : '<';
                        $arr = $arr[0];
                    }
                    $where[] = [$k, $sym, $arr];
                    break;
                case 'RANGE':
                case 'NOT RANGE':
                    $v = str_replace(' - ', ',', $v);
                    $arr = array_slice(explode(',', $v), 0, 2);
                    if (stripos($v, ',') === false || !array_filter($arr)) {
                        continue 2;
                    }
                    //当出现一边为空时改变操作符
                    if ($arr[0] === '') {
                        $sym = $sym == 'RANGE' ? '<=' : '>';
                        $arr = $arr[1];
                    } elseif ($arr[1] === '') {
                        $sym = $sym == 'RANGE' ? '>=' : '<';
                        $arr = $arr[0];
                    }
                    $tableArr = explode('.', $k);
                    if (count($tableArr) > 1 && $tableArr[0] != $name && !in_array($tableArr[0], $alias)
                        && !empty($this->model) && $this->relationSearch) {
                        //修复关联模型下时间无法搜索的BUG
                        $relation = parse_name($tableArr[0], 1, false);
                        $alias[$this->model->$relation()->getTable()] = $tableArr[0];
                    }
                    $where[] = [$k, str_replace('RANGE', 'BETWEEN', $sym) . ' TIME', $arr];
                    break;
                case 'NULL':
                case 'IS NULL':
                case 'NOT NULL':
                case 'IS NOT NULL':
                    $where[] = [$k, strtolower(str_replace('IS ', '', $sym))];
                    break;
                default:
                    break;
            }
        }
        if (!empty($this->model)) {
            $this->model->alias($alias);
        }
        $where = function ($query) use ($where) {
            foreach ($where as $condition) {
                $query->where(...$condition);
            }
        };
        return [$where, $sort, $order, $offset, $limit, $page, $alias, []];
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
        if ($this->auth->isSuperAdmin()) {
            return null;
        }
        $adminIds = [];
        if (in_array($this->dataLimit, ['auth', 'personal'])) {
            $adminIds = $this->dataLimit == 'auth' ? $this->auth->getChildrenAdminIds(true) : [$this->auth->id];
        }
        return $adminIds;
    }

    /** 获取数据限制字段名。 */
    protected function getDataLimitFieldName()
    {
        return (string)$this->dataLimitField;
    }

    /** 获取模型查询需要附加的数据限制条件。 */
    protected function getDataLimitWhere()
    {
        $where = [];
        if (!$this->dataLimit) {
            return $where;
        }
        $field = $this->getDataLimitFieldName();
        $adminIds = $this->getDataLimitAdminIds($field);
        if ($field && is_array($adminIds)) {
            $where[] = [$field, 'in', $adminIds];
        }
        return $where;
    }

    /** 新增数据时补齐默认的数据限制归属字段。 */
    protected function fillDataLimitFields(array $params)
    {
        if ($this->dataLimit && $this->dataLimitFieldAutoFill) {
            $params[$this->dataLimitField] = $this->auth->id;
        }
        return $params;
    }

    /**
     * 下拉搜索
     */
    protected function selectpage()
    {
        //查询值保留原文，字段与 SQL 由查询类校验/绑定，HTML 仅在结果输出时编码。
        $this->request->filter(['trim']);

        $params = [
            'q_word'      => $this->request->request('q_word/a', []),
            'pageNumber'  => $this->request->request('pageNumber/d', 1),
            'pageSize'    => $this->request->request('pageSize/d', 10),
            'andOr'       => $this->request->request('andOr', 'AND'),
            'orderBy'     => $this->request->request('orderBy/a', []),
            'showField'   => $this->request->request('showField', ''),
            'keyField'    => $this->request->request('keyField', ''),
            'keyValue'    => $this->request->request('keyValue'),
            'searchField' => $this->request->request('searchField/a', []),
            'custom'      => $this->request->request('custom/a', []),
            'isTree'      => $this->request->request('isTree', 0),
            'isHtml'      => $this->request->request('isHtml', 0),
        ];

        //数据范围条件由服务端授权体系计算，不来自客户端参数
        $limitConditions = $this->getDataLimitWhere();

        $selectPage = new SelectPage($this->model, $this->selectpageFields);
        $selectPage->setLimitConditions($limitConditions);

        try {
            $result = $selectPage->execute($params);
        } catch (Exception $e) {
            $this->error(__('Invalid parameters'));
        }

        //这里一定要返回有list这个字段,total是可选的,如果total<=list的数量,则会隐藏分页按钮
        return json($result);
    }

    /**
     * 刷新Token
     */
    protected function token()
    {
        $check = $this->request->checkToken('__token__', $this->request->param());
        // 刷新token
        $token = $this->request->buildToken();
        header('__token__:' . $token);
        if (false === $check) {
            $this->error(__('Token verification error'), '', ['__token__' =>  $token]);
        }
    }

    /**
     * 校验并刷新指定名称的CSRF令牌，避免列表页与弹窗表单互相覆盖会话令牌。
     *
     * @param string $name 令牌字段名
     * @return void
     */
    protected function tokenNamed(string $name = '__token__')
    {
        $check = $this->request->checkToken($name, $this->request->param());
        $token = $this->request->buildToken($name);
        header('__token__:' . $token);
        if (false === $check) {
            $this->error(__('Token verification error'), '', ['__token__' => $token]);
        }
    }

    /**
     * 优先校验列表独立令牌，兼容标准 __token__ 提交。
     *
     * @param string $name 独立令牌字段名
     * @return void
     */
    protected function tokenAny(string $name)
    {
        $value = $this->request->param($name);
        if (is_scalar($value) && $value !== '') {
            $this->tokenNamed($name);
            return;
        }
        $this->token();
    }

    /**
     * 加载语言文件
     * @param string $name
     */
    protected function loadlang($name)
    {
        $name = parse_name($name);
        $name = preg_match("/^([a-zA-Z0-9_\.\/]+)\$/i", $name) ? $name : 'index';
        $lang = $this->app->lang->getLangSet();
        $lang = preg_match("/^([a-zA-Z\-_]{2,10})\$/i", $lang) ? $lang : 'zh-cn';
        $this->app->lang->load(app_path()  . '/lang/' . $lang . '/' . str_replace('.', '/', $name) . '.php');
    }

    /**
     * 渲染配置信息
     * @param mixed $name  键名或数组
     * @param mixed $value 值
     */
    protected function assignconfig($name, $value = '')
    {
        $this->view->config = array_merge($this->view->config ? $this->view->config : [], is_array($name) ? $name : [$name => $value]);
    }
}
