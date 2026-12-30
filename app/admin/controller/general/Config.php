<?php

namespace app\admin\controller\general;

use app\common\controller\Backend;
use app\common\library\Email;
use app\common\model\Config as ConfigModel;
use think\facade\Db;
use think\facade\Validate;

/**
 * 系统配置
 *
 * @icon   fa fa-cogs
 * @remark 可以在此增改系统的变量和分组,也可以自定义分组和变量,如果需要删除请从数据库中删除
 */
class Config extends Backend
{
    /** 菜单仅收录本控制器支持的业务操作。 */
    protected const ALLOWED_ACTIONS = [
        'index', 'add', 'edit', 'del', 'check', 'rulelist',
        'emailtest', 'selectpage', 'get_table_list', 'get_fields_list',
    ];


    /**
     * @var \app\common\model\Config
     */
    protected $model = null;
    protected $noNeedRight = ['check', 'rulelist', 'selectpage', 'get_fields_list'];

    public function initialize()
    {
        parent::initialize();
        $this->model = new ConfigModel;
    }

    /**
     * 查看
     */
    public function index()
    {
        $siteList = [];
        $groupList = ConfigModel::getGroupList();
        foreach ($groupList as $k => $v) {
            $siteList[$k]['name'] = $k;
            $siteList[$k]['title'] = $v;
            $siteList[$k]['list'] = [];
        }

        foreach ($this->model->select()->append(['extend_html']) as $k => $v) {
            if (!isset($siteList[$v['group']])) {
                continue;
            }
            $value = $v->toArray();
            $value['title'] = __($value['title']);
            if (in_array($value['type'], ['select', 'selects', 'checkbox', 'radio'])) {
                $value['value'] = (string)$value['value'] === '' ? [] : explode(',', (string)$value['value']);
            }
            $value['content'] = json_decode((string)$value['content'], true) ?: [];
            if (in_array($value['name'], ['categorytype', 'configgroup', 'attachmentcategory'])) {
                $dictValue = (array)json_decode($value['value'], true);
                foreach ($dictValue as $index => &$item) {
                    $item = __($item);
                }
                unset($item);
                $value['value'] = json_encode($dictValue, JSON_UNESCAPED_UNICODE);
            }
            $value['tip'] = htmlspecialchars((string)$value['tip']);
            // cdnurl 影响全站资源域名，不支持在线修改
            if ($value['name'] == 'cdnurl') {
                continue;
            }
            $siteList[$v['group']]['list'][] = $value;
        }
        $index = 0;
        foreach ($siteList as $k => &$v) {
            $v['active'] = !$index ? true : false;
            $index++;
        }
        $this->view->assign('siteList', $siteList);
        $this->view->assign('typeList', ConfigModel::getTypeList());
        $this->view->assign('ruleList', ConfigModel::getRegexList());
        $this->view->assign('groupList', ConfigModel::getGroupList());
        return $this->view->fetch();
    }

    /**
     * 添加
     */
    public function add()
    {
        if (!env('app_debug')) {
            $this->error(__('Only work at development environment'));
        }
        if ($this->request->isPost()) {
            $this->token();
            $params = $this->request->post("row/a", [], 'trim');
            if ($params) {
                foreach ($params as $k => &$v) {
                    $v = is_array($v) && $k !== 'setting' ? implode(',', $v) : $v;
                }
                if (in_array($params['type'], ['select', 'selects', 'checkbox', 'radio', 'array'])) {
                    $params['content'] = json_encode(ConfigModel::decode($params['content']), JSON_UNESCAPED_UNICODE);
                } else {
                    $params['content'] = '';
                }
                try {
                    ConfigModel::addAndPublish($params);
                } catch (\Throwable $e) {
                    $this->error($e->getMessage());
                }
                $this->success();
            }
            $this->error(__('Parameter %s can not be empty', ''));
        }
        return $this->view->fetch();
    }

    /**
     * 编辑
     * @param null $ids
     */
    public function edit($ids = null)
    {
        if ($this->request->isPost()) {
            $this->token();
            $row = $this->request->post("row/a", [], 'trim');
            if ($row) {
                try {
                    ConfigModel::changeAndPublish(function ($rows) use ($row) {
                        foreach ($rows as $config) {
                            if ($config->name === 'cdnurl' || !isset($row[$config->name])) {
                                continue;
                            }
                            $value = $row[$config->name];
                            if (is_array($value) && isset($value['field'])) {
                                $value = json_encode(ConfigModel::getArrayData($value), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                            } elseif (is_array($value)) {
                                $value = implode(',', $value);
                            }
                            if (!$config->save(['value' => $value])) {
                                throw new \RuntimeException(__('Operation failed'));
                            }
                        }
                    });
                } catch (\Throwable $e) {
                    $this->error($e->getMessage());
                }
                $this->success();
            }
            $this->error(__('Parameter %s can not be empty', ''));
        }
    }

    /**
     * 删除
     * @param string $ids
     */
    public function del($ids = "")
    {
        if (!env('app_debug')) {
            $this->error(__('Only work at development environment'));
        }
        $name = $this->request->post('name');
        if (!$this->request->isPost() || !is_string($name) || $name === '') {
            $this->error(__('Invalid parameters'));
        }
        $this->tokenNamed('__token_config_delete__');
        try {
            ConfigModel::deleteAndPublish($name);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
        }
        $this->success();
    }

    /**
     * 检测配置项是否存在
     * @internal
     */
    public function check()
    {
        $params = $this->request->post("row/a");
        if ($params) {
            $config = $this->model->where($params)->find();
            if (!$config) {
                $this->success();
            } else {
                $this->error(__('Name already exist'));
            }
        } else {
            $this->error(__('Invalid parameters'));
        }
    }

    /**
     * 规则列表
     * @internal
     */
    public function rulelist()
    {
        //主键
        $primarykey = $this->request->request("keyField");
        //主键值
        $keyValue = $this->request->request("keyValue", "");

        $keyValueArr = array_filter(explode(',', $keyValue));
        $regexList = \app\common\model\Config::getRegexList();
        $list = [];
        foreach ($regexList as $k => $v) {
            if ($keyValueArr) {
                if (in_array($k, $keyValueArr)) {
                    $list[] = ['id' => $k, 'name' => $v];
                }
            } else {
                $list[] = ['id' => $k, 'name' => $v];
            }
        }
        return json(['list' => $list]);
    }

    /**
     * 发送测试邮件
     * @internal
     */
    public function emailtest()
    {
        $row = $this->request->post('row/a');
        $receiver = $this->request->post("receiver");
        if ($receiver) {
            if (!Validate::is($receiver, "email")) {
                $this->error(__('Please input correct email'));
            }
            \think\facade\Config::set(array_merge(\think\facade\Config::get('site') ?: [], $row ?: []), 'site');
            $email = new Email;
            $result = $email
                ->to($receiver)
                ->subject(__("This is a test mail", config('site.name')))
                ->message('<div style="min-height:550px; padding: 100px 55px 200px;">' . __('This is a test mail content', config('site.name')) . '</div>')
                ->send();
            if ($result) {
                $this->success();
            } else {
                $this->error($email->getError());
            }
        } else {
            $this->error(__('Invalid parameters'));
        }
    }

    public function selectpage()
    {
        $id = $this->request->get("id/d");
        $config = \app\common\model\Config::find($id);
        if (!$config) {
            $this->error(__('Invalid parameters'));
        }
        $setting = $config['setting'] ?: [];
        if (empty($setting['table']) || empty($setting['field']) || empty($setting['primarykey'])
            || !$this->isValidIdentifier($setting['table'])
            || !$this->isValidIdentifier($setting['field'])
            || !$this->isValidIdentifier($setting['primarykey'])) {
            $this->error(__('Invalid parameters'));
        }
        $default = \think\facade\Config::get('database.default');
        $dbname = \think\facade\Config::get('database.connections.' . $default . '.database');
        // 核实当前库元数据中的表与字段精确名称，避免将未确认名称拼入SQL
        $table = $this->resolveTableName($setting['table'], $dbname);
        $field = $table === null ? null : $this->resolveColumnName($table, $setting['field'], $dbname);
        $primarykey = $table === null ? null : $this->resolveColumnName($table, $setting['primarykey'], $dbname);
        if ($table === null || $field === null || $primarykey === null) {
            $this->error(__('Invalid parameters'));
        }
        // 自定义条件：仅忽略空条件，保留 0、"0"、false 等有效筛选值
        $custom = [];
        if (isset($setting['conditions'])) {
            $decoded = json_decode((string)$setting['conditions'], true);
            if (is_array($decoded)) {
                foreach ($decoded as $key => $condition) {
                    if ($condition === null || $condition === '' || $condition === []) {
                        continue;
                    }
                    $custom[$key] = $condition;
                }
            }
        }

        // Request::request(array) 仅读取参数，服务端配置须通过覆盖参数注入下拉查询
        $this->selectpageParams = [
            'showField'   => $field,
            'keyField'    => $primarykey,
            'custom'      => $custom,
            'filterOnInit' => true,
            'searchField' => [$field, $primarykey],
            'andOr'       => 'OR',
        ];
        //think-orm 2.x 的 connect() 返回连接对象，须通过 table() 获取查询对象
        $this->model = Db::connect()->table($table);
        return parent::selectpage();
    }

    /**
     * 获取表列表
     * @internal
     */
    public function get_table_list()
    {
        $tableList = [];
        $default = \think\facade\Config::get('database.default');
        $dbname = \think\facade\Config::get('database.connections.' . $default . '.database');
        // 使用参数绑定防止SQL注入
        $tableList = Db::query("SELECT `TABLE_NAME` AS `name`,`TABLE_COMMENT` AS `title` FROM `information_schema`.`TABLES` where `TABLE_SCHEMA` = ?", [$dbname]);
        $this->success('', null, ['tableList' => $tableList]);
    }

    /**
     * 获取表字段列表
     * @internal
     */
    public function get_fields_list()
    {
        $table = $this->request->request('table');
        // 验证表名合法性，允许Unicode字母、数字与下划线
        if (!$this->isValidIdentifier($table)) {
            $this->error(__('Invalid parameters'));
        }
        $default = \think\facade\Config::get('database.default');
        $dbname = \think\facade\Config::get('database.connections.' . $default . '.database');
        // 核实当前库元数据中的精确表名
        $table = $this->resolveTableName($table, $dbname);
        if ($table === null) {
            $this->error(__('Invalid parameters'));
        }
        //从数据库中获取表字段信息
        $sql = "SELECT `COLUMN_NAME` AS `name`,`COLUMN_COMMENT` AS `title`,`DATA_TYPE` AS `type` FROM `information_schema`.`columns` WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION";
        //加载主表的列
        $fieldList = Db::query($sql, [$dbname, $table]);
        $this->success("", null, ['fieldList' => $fieldList]);
    }

    /**
     * 校验标识符仅包含Unicode字母、数字与下划线
     */
    protected function isValidIdentifier($identifier)
    {
        return is_string($identifier) && preg_match('/^[\p{L}\p{N}_]+\z/u', $identifier) === 1;
    }

    /**
     * 从当前库元数据核实表存在并返回精确表名
     */
    protected function resolveTableName($table, $dbname)
    {
        if (!$this->isValidIdentifier($table)) {
            return null;
        }
        $rows = Db::query(
            "SELECT `TABLE_NAME` AS `name` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = ? AND `TABLE_NAME` = ? LIMIT 1",
            [$dbname, $table]
        );
        return $rows ? (string)$rows[0]['name'] : null;
    }

    /**
     * 从当前库元数据核实字段存在并返回精确字段名
     */
    protected function resolveColumnName($table, $column, $dbname)
    {
        if (!$this->isValidIdentifier($table) || !$this->isValidIdentifier($column)) {
            return null;
        }
        $rows = Db::query(
            "SELECT `COLUMN_NAME` AS `name` FROM `information_schema`.`columns` WHERE `TABLE_SCHEMA` = ? AND `TABLE_NAME` = ? AND `COLUMN_NAME` = ? LIMIT 1",
            [$dbname, $table, $column]
        );
        return $rows ? (string)$rows[0]['name'] : null;
    }
}
