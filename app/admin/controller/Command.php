<?php

namespace app\admin\controller;

use app\admin\library\CommandRunner;
use app\admin\library\CrudGuard;
use app\common\controller\Backend;
use think\facade\Db;

/**
 * 在线命令管理
 *
 * @icon fa fa-circle-o
 */
class Command extends Backend
{
    /** 列表页独立随机令牌字段，避免与普通表单令牌及历史令牌互相覆盖 */
    public const INDEX_TOKEN = '__token_command_index__';

    /** 命令历史下拉允许的安全字段，排除 params/content 防止令牌与执行输出经字段选择泄露 */
    protected const SELECTPAGE_SAFE_FIELDS = ['id', 'type', 'command', 'status', 'executetime', 'createtime', 'updatetime'];

    /**
     * Command模型对象
     */
    protected $model = null;
    // 菜单生成和路由入口共用，防止继承的编辑、排序等动作改写历史。
    protected const ALLOWED_ACTIONS = [
        'index', 'add', 'detail', 'command', 'execute', 'del', 'multi', 'get_controller_list', 'get_field_list',
    ];

    protected $dataLimit = 'auth';
    protected $noNeedRight = ['get_controller_list', 'get_field_list'];

    /**
     * 初始化
     * @return void
     */
    public function initialize()
    {
        parent::initialize();
        if (!in_array(strtolower((string)$this->request->action()), self::ALLOWED_ACTIONS, true)) {
            $this->error(__('Invalid parameters'));
        }
        $this->model = new \app\admin\model\Command;
        $this->view->assign("statusList", $this->model->getStatusList());
    }

    /**
     * 校验命令历史下拉请求字段在安全白名单内，拒绝 params、content 等敏感字段
     * @return void
     */
    protected function verifyHistorySelectPageFields()
    {
        $fields = [];
        foreach (['keyField', 'showField'] as $name) {
            $value = trim((string)$this->request->request($name, ''));
            if ($value !== '') {
                $fields[] = $value;
            }
        }
        foreach ((array)$this->request->request('searchField/a', []) as $item) {
            foreach (preg_split('/[&|,]/', (string)$item) as $field) {
                $field = trim($field);
                if ($field !== '') {
                    $fields[] = $field;
                }
            }
        }
        foreach ((array)$this->request->request('custom/a', []) as $field => $condition) {
            $fields[] = (string)$field;
        }
        foreach ((array)$this->request->request('orderBy/a', []) as $item) {
            if (is_array($item) && isset($item[0]) && trim((string)$item[0]) !== '') {
                $fields[] = trim((string)$item[0]);
            }
        }
        foreach ($fields as $field) {
            if (!in_array(strtolower($field), self::SELECTPAGE_SAFE_FIELDS, true)) {
                $this->error(__('Invalid parameters'));
            }
        }
    }

    /**
     * 校验命令配置辅助接口权限，保留具备命令新增或生成权限角色的正常调用
     * @param string $action 接口动作名
     * @return void
     */
    protected function requireConfigPermission(string $action)
    {
        if (!$this->auth->check('command/' . $action . ',command/add,command/command')) {
            $this->error(__('You have no permission'));
        }
    }

    /**
     * 读取本次提交的命令参数并移除跨站令牌字段
     * @return array
     */
    protected function commandPostParams()
    {
        $params = $this->request->post();
        if (!is_array($params)) {
            return [];
        }
        unset($params['__token__'], $params[self::INDEX_TOKEN], $params['admin_id']);
        return $params;
    }

    /**
     * 添加
     */
    public function add()
    {

        $tableList = [];
        $prefix = (string)Db::connect()->getConfig('prefix');
        $relationTables = [];
        foreach (Db::connect()->getTables() as $table) {
            $relationTables[] = $table;
            if (!CrudGuard::isProtected($table, $prefix)) {
                $tableList[$table] = $table;
            }
        }
        // 系统表可用作关联查询，不能作为生成目标。
        $this->assignconfig('relationTables', $relationTables);

        $this->view->assign("tableList", $tableList);
        return $this->view->fetch();
    }

    /**
     * 查看命令历史列表，输出前移除历史参数中的令牌
     * @return mixed
     */
    public function index()
    {
        $this->request->filter(['strip_tags', 'trim']);
        if (false === $this->request->isAjax()) {
            // 列表页渲染时由固定常量名生成独立随机令牌赋给模板，不接受请求指定键
            $this->view->assign('indexToken', $this->buildCsrfToken(self::INDEX_TOKEN));
            return $this->view->fetch();
        }
        if ($this->request->request('keyField')) {
            // 下拉搜索提前返回前限定安全字段，防止历史参数中的令牌经字段选择输出
            $this->verifyHistorySelectPageFields();
            return $this->selectpage();
        }
        [$where, $sort, $order, $offset, $limit, $page] = $this->buildparams();
        $list = $this->model
            ->where($where)
            ->order($sort, $order)
            ->paginate(['list_rows' => $limit, 'page' => $page]);
        $rows = $list->items();
        foreach ($rows as $row) {
            $decoded = json_decode((string)$row['params'], true);
            if (is_array($decoded)) {
                unset($decoded['__token__'], $decoded[self::INDEX_TOKEN]);
                $row['params'] = json_encode($decoded, JSON_UNESCAPED_UNICODE);
            } else {
                // 损坏或截断的历史参数不回显原文，避免泄露残留令牌与脚本内容
                $row['params'] = json_encode([], JSON_UNESCAPED_UNICODE);
            }
        }
        return json(['total' => $list->total(), 'rows' => $rows]);
    }

    /**
     * 获取字段列表
     * @internal
     */
    public function get_field_list()
    {
        $this->requireConfigPermission('get_field_list');
        if (!$this->request->isPost()) {
            $this->error(__('请求方式不正确'));
        }
        $dbname = Db::connect()->getConfig('database');
        $table = $this->request->post('table', '');
        if (!is_string($table) || $table === '') {
            $this->error(__('Invalid parameters'));
        }
        //从数据库中获取表字段信息
        $sql = "SELECT * FROM `information_schema`.`columns` "
            . "WHERE TABLE_SCHEMA = ? AND table_name = ? "
            . "ORDER BY ORDINAL_POSITION";
        //加载主表的列
        $columnList = Db::query($sql, [$dbname, $table]);
        $fieldlist = [];
        foreach ($columnList as $index => $item) {
            $fieldlist[] = $item['COLUMN_NAME'];
        }
        $this->success("", null, ['fieldlist' => $fieldlist]);
    }

    /**
     * 获取控制器列表
     * @internal
     */
    public function get_controller_list()
    {
        $this->requireConfigPermission('get_controller_list');
        if (!$this->request->isPost()) {
            $this->error(__('请求方式不正确'));
        }
        //搜索关键词,客户端输入以空格分开,这里接收为数组
        $word = (array)$this->request->post("q_word/a", []);
        $search = '';
        foreach ($word as $item) {
            if (is_scalar($item)) {
                $search .= (string)$item;
            }
        }

        $adminPath = dirname(__DIR__) . DIRECTORY_SEPARATOR;
        $controllerDir = $adminPath . 'controller' . DIRECTORY_SEPARATOR;
        $list = [];
        if (is_dir($controllerDir)) {
            $basePath = str_replace('\\', '/', realpath($controllerDir) ?: $controllerDir);
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($controllerDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ($files as $file) {
                if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') {
                    continue;
                }
                $filePath = str_replace('\\', '/', $file->getRealPath());
                if (strpos($filePath, $basePath . '/') !== 0) {
                    continue;
                }
                $name = substr($filePath, strlen($basePath) + 1);
                if ($search === '' || stripos($name, $search) !== false) {
                    $list[] = ['id' => $name, 'name' => $name];
                }
            }
        }
        usort($list, function ($a, $b) {
            return strcmp($a['name'], $b['name']);
        });
        $pageNumber = max(1, (int)$this->request->param('pageNumber', 1));
        $pageSize = min(100, max(1, (int)$this->request->param('pageSize', 10)));
        return json([
            'list'  => array_slice($list, ($pageNumber - 1) * $pageSize, $pageSize),
            'total' => count($list),
        ]);
    }

    /**
     * 详情
     */
    public function detail($ids = null)
    {
        $ids = $ids === null ? $this->request->param('ids') : $ids;
        if (is_array($ids) || !preg_match('/^\d+$/', (string)$ids) || (int)$ids <= 0) {
            $this->error(__('Invalid parameters'));
        }
        $row = $this->model->where($this->getDataLimitWhere())->find((int)$ids);
        if (!$row) {
            $this->error(__('No Results were found'));
        }
        $rowData = $row->toArray();
        $decoded = json_decode((string)$rowData['params'], true);
        if (is_array($decoded)) {
            unset($decoded['__token__'], $decoded[self::INDEX_TOKEN]);
            $rowData['params'] = $decoded;
        } else {
            // 损坏或截断的历史参数仅显示空参数，避免回显残留令牌与脚本内容
            $rowData['params'] = [];
        }
        $this->view->assign("row", $rowData);
        return $this->view->fetch();
    }

    /**
     * 执行
     */
    public function execute($ids = null)
    {
        if (!$this->request->isPost()) {
            $this->error(__('请求方式不正确'));
        }
        $this->tokenNamed(self::INDEX_TOKEN);
        $ids = $ids === null ? $this->request->post('ids') : $ids;
        if (is_array($ids) || !preg_match('/^\d+$/', (string)$ids) || (int)$ids <= 0) {
            $this->error(__('Invalid parameters'));
        }
        $row = $this->model->where($this->getDataLimitWhere())->find((int)$ids);
        if (!$row) {
            $this->error(__('No Results were found'));
        }
        $decoded = json_decode((string)$row['params'], true);
        $params = is_array($decoded) ? $decoded : [];
        // 重放历史参数时排除旧令牌，且不注入当前请求令牌
        unset($params['__token__'], $params[self::INDEX_TOKEN]);
        if (!isset($params['commandtype'])) {
            $this->error('不支持1.1.3之前版本的旧命令');
        }
        $this->request->withPost($params);
        $this->handleCommand('execute');
    }

    /**
     * 生成命令
     */
    public function command($action = '')
    {
        if (!$this->request->isPost()) {
            $this->error(__('请求方式不正确'));
        }
        $this->token();
        $this->handleCommand($action);
    }

    /**
     * 校验参数并生成命令或执行命令
     * @param string $action 操作类型
     * @return void
     */
    protected function handleCommand($action = '')
    {
        $params = $this->commandPostParams();
        $commandtype = $params['commandtype'] ?? '';
        $allowfields = [
            'crud' => 'table,controller,model,fields,force,local,delete,menu',
            'menu' => 'delete,force',
            'min'  => 'module,resource,optimize',
        ];
        if (!is_string($commandtype) || !isset($allowfields[$commandtype])) {
            $this->error(__('不支持的命令类型'));
        }
        if ($commandtype === 'min' && ($params['optimize'] ?? '') === 'closure') {
            $this->error(__('当前 Node 压缩器不支持 Closure，请重新选择 Uglify'));
        }
        $argv = [];
        $allowfields = explode(',', $allowfields[$commandtype]);
        $allowfields = array_filter(array_intersect_key($params, array_flip($allowfields)));
        if ($commandtype === 'crud' && isset($params['local']) && !$params['local']) {
            $allowfields['local'] = $params['local'];
        } else {
            unset($allowfields['local']);
        }
        $tableFields = [];
        if ($commandtype === 'crud') {
            if (!is_string($params['table'] ?? null) || !preg_match('/^[a-zA-Z0-9_]+$/D', $params['table'])) {
                $this->error(__('参数 %s 的值不正确', 'table'));
            }
            $controller = $params['controller'] ?? '';
            $model = $params['model'] ?? '';
            if (!is_string($controller) || !is_string($model)) {
                $this->error(__('Invalid parameters'));
            }
            $prefix = (string)Db::connect()->getConfig('prefix');
            $local = !isset($allowfields['local']) || (bool)$allowfields['local'];
            if (CrudGuard::isProtected($params['table'], $prefix, $controller, $model, $local)) {
                $this->error(__('不允许生成或删除系统表及内置模块文件'));
            }
            $tableFields = Db::table($params['table'])->getTableFields();
            if (isset($params['fields']) && $params['fields'] !== '') {
                $fields = is_array($params['fields']) ? $params['fields'] : explode(',', $params['fields']);
                $fields = array_filter(array_map('trim', $fields));
                $invalidFields = array_diff($fields, $tableFields);
                if ($invalidFields) {
                    $this->error(__('字段 %s 不存在于数据表中', implode(', ', $invalidFields)));
                }
            }
        }

        foreach ($allowfields as $key => $param) {
            if (in_array($key, ['force', 'delete', 'local'])) {
                if (!in_array($param, [0, 1, '0', '1'], true)) {
                    $this->error(__('参数 %s 的值不正确', $key));
                }
                $param = (int)$param;
            } elseif ($key === 'menu') {
                if (!preg_match('/^\d+$/', (string)$param)) {
                    $this->error(__('参数 %s 的值不正确', $key));
                }
                $param = (int)$param;
            } elseif ($key === 'model') {
                $param = str_replace(['.', '\\'], '/', $param);
                if (!preg_match('#^[a-zA-Z_][a-zA-Z0-9_]*(?:/[a-zA-Z_][a-zA-Z0-9_]*)*$#D', $param)) {
                    $this->error(__('参数 %s 的值不正确', $key));
                }
            } elseif ($key === 'table') {
                if (!preg_match('/^[a-zA-Z0-9_]+$/', (string)$param)) {
                    $this->error(__('参数 %s 的值不正确', $key));
                }
            } elseif ($key === 'controller') {
                if (!preg_match('/^[a-zA-Z0-9_\/]+$/', (string)$param)) {
                    $this->error(__('参数 %s 的值不正确', $key));
                }
            } elseif (in_array($key, ['module', 'resource', 'optimize'])) {
                $validValues = [
                    'module'   => ['all', 'backend', 'frontend'],
                    'resource' => ['all', 'js', 'css'],
                    'optimize' => ['uglify'],
                ];
                if (!in_array($param, $validValues[$key], true)) {
                    $this->error(__('参数 %s 的值不正确', $key));
                }
            }
            $argv[] = "--{$key}=" . (is_array($param) ? implode(',', $param) : $param);
        }
        if ($commandtype == 'crud') {
            $extend = 'setcheckboxsuffix,enumradiosuffix,imagefield,filefield,intdatesuffix,switchsuffix,citysuffix,selectpagesuffix,selectpagessuffix,ignorefields,sortfield,editorsuffix,headingfilterfield,tagsuffix,jsonsuffix,fixedcolumns';
            $extendArr = explode(',', $extend);
            foreach ($params as $index => $item) {
                if (!preg_match('/^[a-zA-Z0-9_]+$/', (string)$index)) {
                    $this->error(__('参数 %s 的值不正确', $index));
                }
                if (in_array($index, $extendArr)) {
                    if (!is_string($item)) {
                        $this->error(__('参数 %s 的值不正确', $index));
                    }
                    foreach (explode(',', $item) as $key => $value) {
                        $value = trim($value);
                        if ($value !== '') {
                            if (!preg_match('/^[a-zA-Z0-9_]+$/', $value)) {
                                $this->error(__('参数 %s 的值不正确', $index));
                            }
                            $argv[] = "--{$index}={$value}";
                        }
                    }
                }
            }
            $isrelation = (int)($params['isrelation'] ?? 0);
            if ($isrelation) {
                // 关联字段取自实际表，不能把缺失的关联配置当作单表生成。
                if (empty($params['relation']) || !is_array($params['relation'])) {
                    $this->error(__('请选择关联表'));
                }
                foreach ($params['relation'] as $relation) {
                    if (!is_array($relation) || !is_string($relation['relation'] ?? null)
                        || !preg_match('/^[a-zA-Z0-9_]+$/D', $relation['relation'])
                        || !is_string($relation['relationmode'] ?? null)
                        || !is_string($relation['relationforeignkey'] ?? null)
                        || !is_string($relation['relationprimarykey'] ?? null)) {
                        $this->error(__('Invalid parameters'));
                    }
                    $relationTableFields = Db::table($relation['relation'])->getTableFields();
                    if ($relation['relationmode'] === 'hasone') {
                        if (!in_array($relation['relationforeignkey'], $relationTableFields)) {
                            $this->error('关联字段不正确(code:2001)');
                        }

                        if (!in_array($relation['relationprimarykey'], $tableFields)) {
                            $this->error('关联字段不正确(code:2002)');
                        }

                    } elseif ($relation['relationmode'] === 'belongsto') {

                        if (!in_array($relation['relationforeignkey'], $tableFields)) {
                            $this->error('关联字段不正确(code:2003)');
                        }

                        if (!in_array($relation['relationprimarykey'], $relationTableFields)) {
                            $this->error('关联字段不正确(code:2004)');
                        }
                    } else {
                        $this->error('参数不正确');
                    }
                    // 控制台按下标配对多个关联，未选字段的关联也需要保留空位。
                    $relation['relationfields'] = $relation['relationfields'] ?? [];
                    $fields = $relation['relationfields'];
                    if (!is_array($fields) || array_filter($fields, 'is_string') !== $fields || array_diff($fields, $relationTableFields)) {
                        $this->error('关联字段不正确(code:2005)');
                    }
                    foreach ($relation as $key => $value) {
                        if (!in_array($key, ['relation', 'relationmode', 'relationforeignkey', 'relationprimarykey', 'relationfields'])) {
                            $this->error('参数不正确');
                        }
                        $argv[] = "--{$key}=" . (is_array($value) ? implode(',', $value) : $value);
                    }
                }
            }
        } elseif ($commandtype == 'menu') {

            if (!empty($params['allcontroller'])) {
                $argv[] = "--controller=all-controller";
            } else {
                $controllerfile = $params['controllerfile'] ?? '';
                if (!is_string($controllerfile) || trim($controllerfile, ', ') === '') {
                    $this->error(__('请选择控制器'));
                }
                foreach (explode(',', $controllerfile) as $param) {
                    if ($param) {
                        if (!preg_match('#^[a-zA-Z0-9_]+(?:/[a-zA-Z0-9_]+)*\.php$#D', $param)) {
                            $this->error("请输入正确的控制器名称");
                        }
                        $argv[] = "--controller=" . substr($param, 0, -4);
                    }
                }
            }
        } elseif ($commandtype == 'min') {
            $module = $params['module'] ?? '';
            if (!in_array($module, ['all', 'backend', 'frontend'], true)) {
                $this->error("请选择压缩模块");
            }
            $resource = $params['resource'] ?? '';
            if (!in_array($resource, ['all', 'js', 'css'], true)) {
                $this->error("请选择压缩资源");
            }
            $optimize = $params['optimize'] ?? '';
            if ($optimize && !in_array($optimize, ['uglify'], true)) {
                $this->error("请选择压缩模式");
            }
        } else {
            $this->error('参数类型错误');
        }
        if (in_array('--delete=1', $argv, true) && !in_array('--force=1', $argv, true)) {
            $this->error(__('网页删除无法交互确认，请核对影响范围后勾选强制模式'));
        }
        $payload = $this->historyPayload($commandtype, $argv);
        if ($action == 'execute') {
            if (stripos(implode(' ', $argv), '--controller=all-controller') !== false) {
                $this->error("只允许在命令行执行该命令，执行前请做好菜单规则备份！！！");
            }
            if ($this->app->isDebug()) {
                $result = $this->doexecute($commandtype, $argv);
                $this->success("", null, ['result' => $result]);
            } else {
                $this->error("只允许在开发环境下执行命令");
            }
        } else {
            try {
                $impact = CommandRunner::preview($commandtype, $argv);
            } catch (\Throwable $e) {
                $this->error($e->getMessage());
            }
            $this->success("", null, ['command' => $payload['command'], 'impact' => $impact]);
        }
    }

    /** 使用同一编码校验预览和实际存储内容。 */
    protected function historyPayload(string $type, array $argv): array
    {
        $command = "php think {$type} " . implode(' ', $argv);
        try {
            $encoded = json_encode($this->commandPostParams(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            CommandRunner::assertHistorySize($command, $encoded);
        } catch (\JsonException $e) {
            $this->error(__('命令参数格式无效'));
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());
        }
        return ['command' => $command, 'params' => $encoded];
    }

    /**
     * 执行命令并保存输出和执行状态
     * @param string $commandtype 命令类型
     * @param array $argv 命令参数
     * @return string
     */
    protected function doexecute($commandtype, $argv)
    {
        if (!$this->app->isDebug()) {
            $this->error("只允许在开发环境下执行命令");
        }
        if (preg_match("/([;\|&]+)/", implode(' ', $argv))) {
            $this->error("不支持的命令参数");
        }
        if (!$this->auth->isSuperAdmin()) {
            $this->error("仅允许超级管理员执行命令");
        }
        $commandName = "\\app\\admin\\command\\" . ucfirst($commandtype);
        $data = $this->historyPayload($commandtype, $argv) + [
            'admin_id'    => (int)$this->auth->id,
            'type'        => $commandtype,
            'executetime' => time(),
            'status'      => 'failured',
        ];
        if (!CommandRunner::saveHistory($this->model, $data)) {
            $this->error(__('命令记录创建失败，未执行命令'));
        }
        [$success, $result] = CommandRunner::run($commandName, $argv);
        $this->model->status = $success ? 'successed' : 'failured';
        $this->model->content = $result;
        if (!CommandRunner::saveHistory($this->model)) {
            $this->error(__('命令已运行，结果保存失败，请核对后再试'), null, ['result' => $result]);
        }
        if (!$success) {
            $this->error(__('命令执行失败'), null, ['result' => $result]);
        }
        return $result;
    }

    /**
     * 检查字符串是否仅包含允许的字符
     * @param string $string 待检查字符串
     * @return int|false
     */
    protected function validateString($string)
    {
        // 匹配中文、英文、数字、下划线、连字符、空格和感叹号
        $pattern = '/^[a-zA-Z0-9_\-\.\s\x{4e00}-\x{9fa5}!]+$/u';
        return preg_match($pattern, $string);
    }

}
