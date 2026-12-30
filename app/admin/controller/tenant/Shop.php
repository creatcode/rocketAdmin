<?php

namespace app\admin\controller\tenant;

use app\admin\model\TenantCategory;
use app\admin\model\TenantPackage;
use app\admin\model\TenantShop as TenantShopModel;
use app\admin\model\AdminLog;
use app\common\controller\Backend;
use app\common\service\TenantPermissionService;
use app\tenant\library\AdminAuth as TenantAdminAuth;
use app\tenant\validate\TenantAdmin as TenantAdminValidate;
use think\facade\Db;
use think\facade\Session;
use think\facade\Validate;
use app\common\library\Password;
use util\Random;

/**
 * 租户管理
 *
 * @icon   fa fa-building
 * @remark 用于在总后台管理租户店铺、类型、基本状态等信息
 */
class Shop extends Backend
{
    /** 菜单仅收录本控制器支持的业务操作。 */
    protected const ALLOWED_ACTIONS = ['index', 'detail', 'service', 'add', 'edit', 'exam', 'del', 'directlogin'];

    /**
     * @var app\admin\model\TenantShop 租户店铺模型
     */
    protected $model = null;
    protected $searchFields = 'id,tenant_no,name,contact_name,contact_mobile,address';
    protected $noNeedRight = ['directlogin', 'service'];
    protected $excludeFields = ['id', 'create_time', 'update_time'];

    /** 列表页独立令牌字段，避免弹窗表单刷新会话令牌导致删除失败 */
    public const INDEX_TOKEN = '__token_tenant_shop_index__';

    /** 快捷代入租户的独立 CSRF 令牌字段，与列表及弹窗表单令牌隔离 */
    public const DIRECTLOGIN_TOKEN = '__token_tenant_shop_directlogin__';

    /**
     * 初始化
     *
     * @return void
     */
    public function initialize()
    {
        parent::initialize();
        $this->model = new TenantShopModel();
        $categoryList = TenantCategory::where('status', 'normal')->order('weigh', 'desc')->order('id', 'asc')->select();
        $categoryMap = [];
        $categoryPackageMap = [];
        foreach ($categoryList as $category) {
            $categoryMap[$category['id']] = $category['name'];
            $categoryPackageMap[$category['id']] = (int)($category['default_package_id'] ?? 0);
        }
        $packageMap = TenantPackage::where('status', 'normal')->order('id', 'asc')->column('name', 'id');
        $this->view->assign('statusList', $this->model->getStatusList());
        $this->view->assign('categorydata', [0 => '未分类'] + $categoryMap);
        $this->view->assign('packagedata', [0 => '未选择'] + $packageMap);
        $this->assignconfig('statusList', $this->model->getStatusList());
        $this->assignconfig('categorydata', $categoryMap);
        $this->assignconfig('categoryPackageMap', $categoryPackageMap);
        $this->assignconfig('packagedata', $packageMap);
    }

    /**
     * 查看
     */
    public function index()
    {
        $this->request->filter(['strip_tags', 'trim']);
        if ($this->request->isAjax()) {
            list($where, $sort, $order, $offset, $limit) = $this->buildparams();
            $total = $this->model->where($where)->count();
            $list = $this->model->where($where)->order($sort, $order)->limit($offset, $limit)->select();
            $categoryMap = TenantCategory::column('name', 'id');
            $packageMap = TenantPackage::column('name,max_admins,max_storage_mb', 'id');
            $shopIds = array_column($list->toArray(), 'id');
            $mainAccounts = [];
            if ($shopIds) {
                foreach (Db::name('tenant')->where('shop_id', 'in', $shopIds)->where('is_main', 1)->field('shop_id,username,status')->select() as $account) {
                    $mainAccounts[$account['shop_id']] = $account;
                }
            }
            $adminCounts = $shopIds ? Db::name('tenant')->whereIn('shop_id', $shopIds)->group('shop_id')->column('count(*)', 'shop_id') : [];
            $storageUsage = $shopIds ? Db::name('tenant_attachment')->whereIn('shop_id', $shopIds)->group('shop_id')->column('sum(filesize)', 'shop_id') : [];
            foreach ($list as &$row) {
                $row['category_text'] = $categoryMap[$row['cate_id']] ?? '';
                $package = $packageMap[$row['package_id']] ?? null;
                $row['package_text'] = $package['name'] ?? '';
                $row['admin_count'] = (int)($adminCounts[$row['id']] ?? 0);
                $row['max_admins'] = $package ? (int)$package['max_admins'] : null;
                $row['storage_bytes'] = (int)($storageUsage[$row['id']] ?? 0);
                $row['max_storage_mb'] = $package ? (int)$package['max_storage_mb'] : null;
                $row['main_username'] = $mainAccounts[$row['id']]['username'] ?? '';
            }
            unset($row);

            return json(['total' => $total, 'rows' => $list]);
        }

        // 列表页渲染时由固定常量名生成删除与快捷代入两个独立随机令牌，不接受请求指定键
        $this->view->assign('indexToken', $this->buildCsrfToken(self::INDEX_TOKEN));
        $this->view->assign('directloginToken', $this->buildCsrfToken(self::DIRECTLOGIN_TOKEN));
        return $this->view->fetch();
    }

    /**
     * 详情与分页记录共用当前租户ID，不接受跨租户子表条件。
     */
    public function detail($ids = null)
    {
        $row = $this->model->find($ids);
        if (!$row) {
            $this->error(__('No Results were found'));
        }
        $section = $this->request->get('section', '');
        $offset = max(0, (int)$this->request->get('offset', 0));
        $limit = min(100, max(1, (int)$this->request->get('limit', 20)));
        if ($this->request->isAjax() && $section === 'rules') {
            $rows = TenantPermissionService::getRuleOverview((int)$row['id'], true);
            $search = trim((string)$this->request->get('search', ''));
            if ($search !== '') {
                $rows = array_values(array_filter($rows, fn($rule) => stripos($rule['title'] . ' ' . $rule['name'], $search) !== false));
            }
            return json(['total' => count($rows), 'rows' => array_slice($rows, $offset, $limit)]);
        }
        if ($this->request->isAjax() && $section === 'history') {
            $query = Db::name('tenant_service_log')->where('shop_id', $row['id']);
            $total = (clone $query)->count();
            $rows = $query->order('id', 'desc')->limit($offset, $limit)->select()->toArray();
            foreach ($rows as &$item) {
                $item['action_text'] = TenantShopModel::getServiceActionList()[$item['action']] ?? $item['action'];
                foreach (['before_state', 'after_state'] as $field) {
                    $state = json_decode($item[$field], true, 512, JSON_THROW_ON_ERROR);
                    $item[$field] = ($state['package_name'] ?? ('套餐 #' . $state['package_id'])) . '；到期：' . ($state['package_expiretime'] ? date('Y-m-d H:i:s', $state['package_expiretime']) : '长期有效')
                        . '；服务：' . ($state['service_status'] === 'normal' ? '正常' : '停用');
                }
                $item['time_text'] = date('Y-m-d H:i:s', $item['createtime']);
            }
            unset($item);
            return json(['total' => $total, 'rows' => $rows]);
        }
        $this->view->assign([
            'row' => $row,
            'account' => Db::name('tenant')->where('shop_id', $row['id'])->where('is_main', 1)->field('username,nickname,email,status,logintime')->find(),
            'packageName' => TenantPackage::where('id', $row['package_id'])->value('name') ?: '未配置',
            'usage' => TenantPermissionService::getUsage((int)$row['id']),
            'latestLogin' => Db::name('tenant')->where('shop_id', $row['id'])->max('logintime'),
        ]);
        $this->assignconfig('shopId', (int)$row['id']);
        return $this->view->fetch();
    }

    /**
     * 四种服务操作分别鉴权，表单使用快照防止重复提交。
     */
    public function service($ids = null)
    {
        $actions = array_filter(TenantShopModel::getServiceActionList(), fn($action) => $this->auth->check('tenant.shop/' . $action), ARRAY_FILTER_USE_KEY);
        $operation = $this->request->param('operation', $this->request->isPost() ? '' : (array_key_first($actions) ?? ''));
        if (!is_string($operation) || !isset($actions[$operation])) {
            $this->error(__('You have no permission'));
        }
        $row = $this->model->find($ids);
        if (!$row) {
            $this->error(__('No Results were found'));
        }
        if ($this->request->isPost()) {
            $this->token();
            $params = $this->request->post('row/a', [], 'trim,strip_tags');
            try {
                TenantShopModel::operateService((int)$row['id'], $operation, $params, (int)$this->auth->id, (string)$this->auth->username);
            } catch (\Throwable $e) {
                $this->error($e->getMessage());
            }
            $this->success('服务操作已保存');
        }
        $this->view->assign([
            'row' => $row, 'actionList' => $actions, 'operation' => $operation,
            'signature' => TenantShopModel::getServiceSignature($row->getData()),
            'packageName' => TenantPackage::where('id', $row['package_id'])->value('name') ?: '未配置',
        ]);
        $this->assignconfig('packageCycles', TenantPackage::column('billing_cycle', 'id'));
        return $this->view->fetch();
    }

    protected function filterMultiFields(array $values): array
    {
        return array_intersect_key($values, ['status' => true]);
    }

    /**
     * 添加
     *
     * @return string
     */
    public function add()
    {
        if (!$this->request->isPost()) {
            return $this->view->fetch();
        }

        $this->token();
        $params = $this->preExcludeFields($this->request->post('row/a', []));
        if (array_key_exists('status', $params) && (string)$params['status'] !== '' && (string)$params['status'] !== '1') {
            $this->error('新建租户初始状态必须为待审核');
        }
        $params['status'] = 1;
        $params['reason'] = '';
        $params['exam_time'] = null;
        $params['exam_id'] = null;
        $params['service_status'] = 'normal';
        $params['service_reason'] = '';
        $params['service_version'] = 0;
        $account = $this->request->post('account/a', []);
        $accountStatus = trim((string)($account['status'] ?? 'normal'));
        if ($accountStatus === '') {
            $accountStatus = 'normal';
        }
        if (!in_array($accountStatus, ['normal', 'hidden'], true)) {
            $this->error('主账号状态无效');
        }
        $params['tenant_no'] = trim((string)($params['tenant_no'] ?? ''));
        if (!$params['tenant_no'] || strlen($params['tenant_no']) > 50 || empty($params['name'])) {
            $this->error('请填写租户编号和名称，编号不能超过50个字符');
        }
        if (!Validate::is($account['password'] ?? '', '/^\S{6,30}$/')) {
            $this->error('主账号密码须为6至30位非空白字符');
        }

        $adminData = [
            'username' => trim((string)($account['username'] ?? '')),
            'nickname' => trim((string)($account['nickname'] ?? '')),
            'email' => trim((string)($account['email'] ?? '')),
            'password' => $account['password'],
            'salt' => '',
            'is_main' => 1,
            'status' => $accountStatus,
            'avatar' => '/assets/img/avatar.png',
        ];
        $validator = validate(TenantAdminValidate::class)->scene('add');
        if (!$validator->check($adminData)) {
            $this->error($validator->getError());
        }
        $adminData['password'] = Password::hash($adminData['password']);

        Db::startTrans();
        try {
            if (!$this->model->allowField($this->getModelAllowFields())->save($params)) {
                throw new \Exception('租户创建失败');
            }
            if (!TenantPackage::where('id', $this->model['package_id'])->where('status', 'normal')->find()) {
                throw new \Exception('请选择可用的租户套餐');
            }
            $shopId = (int)$this->model->id;
            $now = time();
            $adminData['shop_id'] = $shopId;
            $adminData['createtime'] = $now;
            $adminData['updatetime'] = $now;
            $adminId = Db::name('tenant')->insertGetId($adminData);
            $groupId = Db::name('tenant_auth_group')->insertGetId([
                'shop_id' => $shopId,
                'pid' => 0,
                'name' => '超级管理员',
                'rules' => '*',
                'createtime' => $now,
                'updatetime' => $now,
                'status' => 'normal',
            ]);
            if (!$adminId || !$groupId || !Db::name('tenant_auth_group_access')->insert(['uid' => $adminId, 'group_id' => $groupId])) {
                throw new \Exception('主账号权限创建失败');
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            $this->error($e->getMessage());
        }

        $this->success();
    }

    /**
     * 编辑
     *
     * @param mixed $ids 租户ID
     * @return string
     */
    public function edit($ids = null)
    {
        $row = $this->model->find($ids);
        if (!$row) {
            $this->error(__('No Results were found'));
        }
        $account = Db::name('tenant')->where('shop_id', $row['id'])->where('is_main', 1)->order('id')->find();
        if (!$account) {
            $this->error('该租户没有主账号');
        }
        if (!$this->request->isPost()) {
            // 停用的历史关联仍需回显，避免编辑基本资料时被下拉框自动替换。
            $categoryMap = TenantCategory::column('name', 'id');
            $packageMap = TenantPackage::column('name', 'id');
            $this->view->assign('categorydata', [0 => '未分类'] + $categoryMap);
            $this->view->assign('packagedata', [0 => '未选择'] + $packageMap);
            $this->view->assign('packageName', $packageMap[$row['package_id']] ?? '未配置');
            $this->view->assign('row', $row);
            $this->view->assign('account', $account);
            return $this->view->fetch();
        }

        $this->token();
        $params = $this->request->post('row/a', []);
        $params = is_array($params) ? $params : [];
        if (array_intersect(['package_id', 'package_expiretime', 'service_status', 'service_reason', 'service_version', 'exam_time', 'exam_id'], array_keys($params))) {
            $this->error('套餐、续期、停用及审核信息请使用对应操作');
        }
        // 兼容旧页面提交未变化的审核状态，但禁止通过编辑接口变更审核结果。
        if (array_key_exists('status', $params) || array_key_exists('reason', $params)) {
            $postedStatus = array_key_exists('status', $params) ? trim((string)$params['status']) : (string)$row['status'];
            $postedReason = array_key_exists('reason', $params) ? trim((string)$params['reason']) : (string)($row['reason'] ?? '');
            if ($postedStatus !== (string)$row['status'] || $postedReason !== (string)($row['reason'] ?? '')) {
                $this->error('审核状态与原因请使用审核操作');
            }
            unset($params['status'], $params['reason']);
        }
        $accountParams = $this->request->post('account/a', []);
        $accountParams = is_array($accountParams) ? $accountParams : [];
        $nickname = trim((string)($accountParams['nickname'] ?? ''));
        $email = trim((string)($accountParams['email'] ?? ''));
        $password = $accountParams['password'] ?? '';
        $accountStatus = array_key_exists('status', $accountParams)
            ? trim((string)$accountParams['status']) : (string)($account['status'] ?? 'normal');
        if (!in_array($accountStatus, ['normal', 'hidden'], true)) {
            $this->error('主账号状态无效');
        }
        if (!$params || !$nickname || !Validate::is($email, 'email')) {
            $this->error('请填写有效的租户信息、主账号昵称和邮箱');
        }
        if (Db::name('tenant')->where('email', $email)->where('id', '<>', $account['id'])->find()) {
            $this->error('主账号邮箱已被使用');
        }
        if ($password !== '' && !Validate::is($password, '/^\S{6,30}$/')) {
            $this->error('主账号密码须为6至30位非空白字符');
        }

        $adminData = ['nickname' => $nickname, 'email' => $email, 'status' => $accountStatus, 'updatetime' => time()];
        if ($password !== '') {
            $adminData['salt'] = '';
            $adminData['password'] = Password::hash($password);
            $adminData['token'] = '';
        }
        if ($accountStatus === 'hidden') {
            $adminData['token'] = '';
        }
        Db::startTrans();
        try {
            if ($row->allowField(['tenant_no', 'name', 'cate_id', 'logo', 'contact_name', 'contact_mobile', 'address', 'content'])->save($this->preExcludeFields($params)) === false) {
                throw new \Exception('租户更新失败');
            }
            if (Db::name('tenant')->where('id', $account['id'])->where('shop_id', $row['id'])->where('is_main', 1)->update($adminData) === false) {
                throw new \Exception('主账号更新失败');
            }
            if ($accountStatus === 'hidden') {
                Db::name('tenant')->where('shop_id', $row['id'])->where('is_main', 0)->update(['token' => '']);
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            $this->error($e->getMessage());
        }
        $this->success();
    }

    /**
     * 平台独立审核
     *
     * @param mixed $ids 租户ID
     * @return string|void
     */
    public function exam($ids = null)
    {
        $this->request->filter(['strip_tags', 'trim']);
        $shopId = $ids === null ? (int)$this->request->param('ids', 0) : (int)$ids;
        $row = $shopId > 0 ? $this->model->find($shopId) : null;
        if (!$row) {
            $this->error(__('No Results were found'));
        }
        if (!$this->request->isPost()) {
            $this->view->assign('row', $row);
            return $this->view->fetch();
        }
        $this->token();
        $params = $this->request->post('row/a', []);
        if (!is_array($params) || !$params) {
            $params = [
                'status' => $this->request->post('status'),
                'reason' => $this->request->post('reason', ''),
            ];
        }
        $status = $params['status'] ?? '';
        $reason = $params['reason'] ?? '';
        try {
            TenantShopModel::reviewExam((int)$row['id'], $status, $reason, (int)$this->auth->id);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
        }
        $this->success();
    }

    /**
     * 禁止通过批量更新绕过独立审核。
     */
    public function multi($ids = null)
    {
        $this->error(__('Invalid parameters'));
    }

    /**
     * 禁止通用排序改写租户。
     */
    public function weigh()
    {
        $this->error(__('Invalid parameters'));
    }

    /**
     * 禁止通用真实删除入口。
     */
    public function destroy($ids = null)
    {
        $this->error(__('Invalid parameters'));
    }

    /**
     * 禁止通用还原入口。
     */
    public function restore($ids = null)
    {
        $this->error(__('Invalid parameters'));
    }

    /**
     * 禁止回收站入口。
     */
    public function recyclebin()
    {
        $this->error(__('Invalid parameters'));
    }

    /**
     * 删除
     *
     * @param mixed $ids 租户ID
     * @return void
     */
    public function del($ids = null)
    {
        if (!$this->request->isPost()) {
            $this->error(__('Invalid parameters'));
        }
        $this->tokenAny(self::INDEX_TOKEN);
        $shopIds = $this->normalizeIds($ids ?: $this->request->post('ids'));
        if (!$shopIds) {
            $this->error(__('Invalid parameters'));
        }
        foreach (['tenant', 'tenant_attachment', 'tenant_auth_group', 'tenant_log', 'tenant_rule_grant', 'tenant_value', 'tenant_service_log'] as $table) {
            if (Db::name($table)->where('shop_id', 'in', $shopIds)->count()) {
                $this->error('租户下仍有账号或业务数据，不能直接删除');
            }
        }
        return parent::del($ids);
    }

    /**
     * 总后台免密进入租户后台，必须原始 POST 并校验独立 CSRF 令牌
     */
    public function directlogin($ids = null)
    {
        if ($this->request->method(true) !== 'POST' || $this->request->method() !== 'POST') {
            $this->error(__('Invalid parameters'));
        }
        if (!$this->auth->check('tenant.shop/directlogin')) {
            $this->error(__('You have no permission'));
        }
        $this->tokenNamed(self::DIRECTLOGIN_TOKEN);

        $rawIds = $ids === null || $ids === '' ? $this->request->param('ids') : $ids;
        $shopId = $this->normalizeShopId($rawIds);
        if ($shopId <= 0) {
            $this->error(__('Invalid parameters'));
        }
        $shop = $this->model->find($shopId);
        if (!$shop) {
            $this->error(__('No Results were found'));
        }

        $tenantAdmin = Db::name('tenant')
            ->where('shop_id', $shopId)
            ->where('is_main', 1)
            ->order('id', 'asc')
            ->find();
        if (!$tenantAdmin) {
            $this->error('该租户下没有主账号');
        }
        if (($tenantAdmin['status'] ?? 'normal') === 'hidden') {
            $this->error('租户主账号已禁用');
        }

        // 代入会话使用独立令牌与当前IP，仅写入会话，不改写主账号登录状态和保持登录凭据。
        $now = time();
        $tenantAdmin['loginfailure'] = 0;
        $tenantAdmin['logintime'] = $now;
        $tenantAdmin['loginip'] = $this->request->ip();
        $tenantAdmin['token'] = Random::uuid();

        $tenantAuth = new TenantAdminAuth();
        Session::delete('tenant');
        Session::regenerate(true);
        Session::set('tenant', $tenantAdmin);
        Session::set('tenant.safecode', $tenantAuth->getEncryptSafecode($tenantAdmin));
        Session::set('tenant.from_admin', [
            'admin_id'       => (int)$this->auth->id,
            'admin_username' => (string)$this->auth->username,
            'shop_id'        => $shopId,
            'shop_name'      => (string)($shop['name'] ?? ''),
            'time'           => $now,
        ]);
        Session::set(TenantAdminAuth::AUTOLOGIN_BLOCKED_SESSION_KEY, 1);

        AdminLog::setTitle('总后台进入租户后台');
        AdminLog::setContent([
            'shop_id'         => $shopId,
            'shop_name'       => $shop['name'] ?? '',
            'shop_status'     => $shop['status'] ?? '',
            'tenant_admin_id' => (int)$tenantAdmin['id'],
            'tenant_username' => $tenantAdmin['username'] ?? '',
        ]);
        AdminLog::record();

        $url = '/tenant/index/index';
        if ($this->request->isAjax()) {
            $this->success('', $url, ['url' => $url]);
        }
        $this->redirect($url);
    }

    /**
     * 严格校验单个数据库范围内的正整数租户 ID，不接受宽松类型转换。
     *
     * @param mixed $value 原始租户 ID
     * @return int 合法 ID，无效时返回 0
     */
    protected function normalizeShopId($value): int
    {
        if (is_int($value)) {
            return $value >= 1 && $value <= 2147483647 ? $value : 0;
        }
        if (!is_string($value) || !preg_match('/^[1-9][0-9]{0,9}$/D', $value)) {
            return 0;
        }
        $max = '2147483647';
        if (strlen($value) > strlen($max) || (strlen($value) === strlen($max) && strcmp($value, $max) > 0)) {
            return 0;
        }
        return (int)$value;
    }
}
