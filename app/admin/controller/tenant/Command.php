<?php

namespace app\admin\controller\tenant;

use app\admin\library\CommandRunner;
use app\admin\library\TenantCommandService;
use app\admin\model\TenantCommand;
use app\common\controller\Backend;
use think\facade\Config;
use think\facade\Db;

/**
 * 租户在线命令
 *
 * @icon fa fa-terminal
 * @remark 仅对租户应用执行代码生成、菜单生成与资源压缩
 */
class Command extends Backend
{
    /** 列表页独立令牌字段名，避免新增弹窗刷新同会话令牌导致列表重跑失效 */
    public const INDEX_TOKEN = '__token_tenant_command_index__';

    /** 平台命令历史仅允许的业务动作 */
    protected const ALLOWED_ACTIONS = [
        'index',
        'add',
        'detail',
        'get_field_list',
        'get_controller_list',
        'preview',
        'execute',
        'reexecute',
    ];

    /**
     * @var TenantCommand 租户命令历史模型
     */
    protected $model = null;
    protected $dataLimit = 'auth';

    /**
     * 初始化模型与状态列表
     * @return void
     */
    public function initialize()
    {
        parent::initialize();
        $action = strtolower((string) $this->request->action());
        if ($action !== '' && !in_array($action, self::ALLOWED_ACTIONS, true)) {
            $this->error(__('Invalid parameters'));
        }
        $this->model = new TenantCommand();
        $this->view->assign('statusList', $this->model->getStatusList());
    }

    /**
     * 逐项校验平台操作权限
     * @param string $action 操作名
     * @return void
     */
    protected function requirePermission($action)
    {
        if (!$this->auth->check('tenant.command/' . $action)) {
            $this->error(__('You have no permission'));
        }
    }

    /**
     * 校验并刷新指定名称的请求令牌
     * @param string $name 令牌字段名
     * @return void
     */
    protected function commandToken(string $name = '__token__')
    {
        $check = $this->request->checkToken($name, $this->request->param());
        $token = $this->request->buildToken($name);
        header('__token__:' . $token);
        if (false === $check) {
            $this->error(__('Token verification error'), '', ['__token__' => $token]);
        }
    }

    /**
     * 读取本次提交的命令参数并移除跨站令牌
     * @return array
     */
    protected function commandPostParams()
    {
        $params = $this->request->post();
        unset($params['__token__'], $params[self::INDEX_TOKEN]);
        return is_array($params) ? $params : [];
    }

    /**
     * 查看独立历史列表
     * @return mixed
     */
    public function index()
    {
        $this->requirePermission('index');
        $this->request->filter(['strip_tags', 'trim']);
        if ($this->request->isAjax()) {
            list($where, $sort, $order, $offset, $limit) = $this->buildparams();
            $total = $this->model->where($where)->count();
            $list = $this->model->where($where)->field('id,admin_id,type,command,executetime,createtime,updatetime,status')->order($sort, $order)->limit($offset, $limit)->select();
            return json(['total' => $total, 'rows' => $list]);
        }
        return $this->view->fetch();
    }

    /**
     * 打开在线命令表单
     * @return mixed
     */
    public function add()
    {
        $this->requirePermission('add');
        if ($this->request->isPost()) {
            $this->error(__('请求方式不正确'));
        }
        $tableList = [];
        try {
            foreach (Db::connect()->getTables() as $table) {
                if (!is_string($table) || $table === '') {
                    continue;
                }
                try {
                    TenantCommandService::normalizeTableName($table);
                } catch (\Throwable $e) {
                    continue;
                }
                $tableList[$table] = $table;
            }
        } catch (\Throwable $e) {
            $tableList = [];
        }
        $this->view->assign('tableList', $tableList);
        return $this->view->fetch();
    }

    /**
     * 查看命令历史详情
     * @param mixed $ids 记录ID
     * @return mixed
     */
    public function detail($ids = null)
    {
        $this->requirePermission('detail');
        $ids = $ids === null ? $this->request->param('ids') : $ids;
        if (is_array($ids) || !preg_match('/^\d+$/', (string) $ids) || (int) $ids <= 0) {
            $this->error(__('Invalid parameters'));
        }
        $row = $this->model->where($this->getDataLimitWhere())->find((int) $ids);
        if (!$row) {
            $this->error(__('No Results were found'));
        }
        $decoded = json_decode((string) $row['params'], true);
        if (is_array($decoded)) {
            unset($decoded['__token__'], $decoded[self::INDEX_TOKEN]);
            $row['params'] = $decoded;
        } else {
            $row['params'] = [];
        }
        $this->view->assign('row', $row);
        return $this->view->fetch();
    }

    /**
     * 获取指定数据表字段列表
     * @return void
     */
    public function get_field_list()
    {
        $this->requirePermission('get_field_list');
        if (!$this->request->isPost()) {
            $this->error(__('请求方式不正确'));
        }
        try {
            $table = TenantCommandService::normalizeTableName($this->request->post('table', ''));
            $prefix = TenantCommandService::getPrefix();
            $fullTable = ($prefix !== '' && stripos($table, $prefix) === 0) ? $table : $prefix . $table;
            $fieldlist = [];
            foreach (Db::connect()->getTableFields($fullTable) as $field) {
                if (is_string($field) && $field !== '' && $field[0] !== '_') {
                    $fieldlist[] = $field;
                }
            }
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
        }
        $this->success('', null, ['fieldlist' => $fieldlist]);
    }

    /**
     * 获取租户控制器列表
     * @return \think\response\Json
     */
    public function get_controller_list()
    {
        $this->requirePermission('get_controller_list');
        if (!$this->request->isPost()) {
            $this->error(__('请求方式不正确'));
        }
        $word = $this->request->post('q_word/a', []);
        $word = is_array($word) ? $word : [];
        $search = '';
        foreach ($word as $item) {
            if (is_scalar($item)) {
                $search .= (string) $item;
            }
        }
        $controllerDir = app()->getBasePath() . 'tenant' . DIRECTORY_SEPARATOR . 'controller' . DIRECTORY_SEPARATOR;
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
        $pageNumber = max(1, (int) $this->request->post('pageNumber', 1));
        $pageSize = min(100, max(1, (int) $this->request->post('pageSize', 10)));
        return json([
            'list'  => array_slice($list, ($pageNumber - 1) * $pageSize, $pageSize),
            'total' => count($list),
        ]);
    }

    /**
     * 预览待执行命令
     * @return void
     */
    public function preview()
    {
        $this->requirePermission('preview');
        if (!$this->request->isPost()) {
            $this->error(__('请求方式不正确'));
        }
        $this->commandToken();
        try {
            $built = TenantCommandService::normalizeRequest($this->commandPostParams());
            $impact = CommandRunner::preview($built['type'], $built['argv'], true);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
        }
        $this->success('', null, ['command' => $built['command'], 'impact' => $impact]);
    }

    /**
     * 执行新提交的租户命令
     * @return void
     */
    public function execute()
    {
        $this->requirePermission('execute');
        if (!$this->request->isPost()) {
            $this->error(__('请求方式不正确'));
        }
        $this->commandToken();
        try {
            $built = TenantCommandService::normalizeRequest($this->commandPostParams());
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
        }
        $this->assertExecutable($built);
        $result = $this->runTenantCommand($built);
        $this->success('', null, ['result' => $result]);
    }

    /**
     * 按权限重跑历史命令
     * @return void
     */
    public function reexecute($ids = null)
    {
        $this->requirePermission('reexecute');
        if (!$this->request->isPost()) {
            $this->error(__('请求方式不正确'));
        }
        $this->commandToken(self::INDEX_TOKEN);
        $ids = $ids === null ? $this->request->param('ids') : $ids;
        if (is_array($ids) || !preg_match('/^\d+$/', (string) $ids) || (int) $ids <= 0) {
            $this->error(__('Invalid parameters'));
        }
        $row = $this->model->where($this->getDataLimitWhere())->find((int) $ids);
        if (!$row) {
            $this->error(__('No Results were found'));
        }
        try {
            $built = TenantCommandService::normalizeHistory((string) $row['type'], (string) $row['params']);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
        }
        $this->assertExecutable($built);
        $result = $this->runTenantCommand($built);
        $this->success('', null, ['result' => $result]);
    }

    /**
     * 拒绝继承自后台基类的通用历史写入动作
     * @return void
     */
    protected function denyGenericAction()
    {
        $this->error(__('Invalid parameters'));
    }

    /**
     * 禁止通过通用编辑入口改写命令历史
     * @param mixed $ids 记录ID
     * @return void
     */
    public function edit($ids = null)
    {
        $this->denyGenericAction();
    }

    /**
     * 禁止通过通用删除入口删除命令历史
     * @param mixed $ids 记录ID
     * @return void
     */
    public function del($ids = null)
    {
        $this->denyGenericAction();
    }

    /**
     * 禁止通过通用真实删除入口删除命令历史
     * @param mixed $ids 记录ID
     * @return void
     */
    public function destroy($ids = null)
    {
        $this->denyGenericAction();
    }

    /**
     * 禁止通过通用还原入口改写命令历史
     * @param mixed $ids 记录ID
     * @return void
     */
    public function restore($ids = null)
    {
        $this->denyGenericAction();
    }

    /**
     * 禁止通过通用批量更新入口改写命令历史
     * @param mixed $ids 记录ID
     * @return void
     */
    public function multi($ids = null)
    {
        $this->denyGenericAction();
    }

    /**
     * 禁止通过通用排序入口改写命令历史
     * @return void
     */
    public function weigh()
    {
        $this->denyGenericAction();
    }

    /**
     * 禁止通过回收站入口读取已删除历史
     * @return void
     */
    public function recyclebin()
    {
        $this->denyGenericAction();
    }

    /**
     * 校验可执行环境与命令安全限制
     * @param array $built 归一化命令
     * @return void
     */
    protected function assertExecutable(array $built)
    {
        if ($built['type'] === 'menu' && in_array('--controller=all-controller', $built['argv'], true)) {
            $this->error('只允许在命令行执行全部控制器菜单命令');
        }
        if (!$this->app->isDebug()) {
            $this->error('只允许在开发环境下执行命令');
        }
    }

    /**
     * 执行租户命令并记录独立历史
     * @param array $built 归一化命令
     * @return string
     */
    protected function runTenantCommand(array $built)
    {
        $record = new TenantCommand();
        if (!CommandRunner::saveHistory($record, [
            'admin_id'    => (int)$this->auth->id,
            'type'        => $built['type'],
            'params'      => $built['params_json'],
            'command'     => $built['command'],
            'executetime' => time(),
            'status'      => 'failured',
        ])) {
            $this->error(__('命令记录创建失败，未执行命令'));
        }
        $class = TenantCommandService::getCommandClass($built['type']);
        [$success, $result] = CommandRunner::run($class, $built['argv']);
        $result = TenantCommandService::sanitizeOutput($result);
        $record->status = $success ? 'successed' : 'failured';
        $record->content = $result;
        if (!CommandRunner::saveHistory($record)) {
            $this->error(__('命令已运行，结果保存失败，请核对后再试'), null, ['result' => $result]);
        }
        if (!$success) {
            $this->error(__('命令执行失败'), null, ['result' => $result]);
        }
        return $result;
    }
}
