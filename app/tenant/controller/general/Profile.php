<?php

namespace app\tenant\controller\general;

use app\tenant\model\TenantAdmin as Admin;
use app\tenant\model\TenantAdminLog as AdminLog;
use app\common\controller\TenantBackend;
use think\facade\Db;
use think\facade\Session;
use think\facade\Validate;
use app\common\library\Password;

/**
 * 个人配置
 *
 * @icon fa fa-user
 */
class Profile extends TenantBackend
{
    /** 菜单仅收录本控制器支持的业务操作。 */
    protected const ALLOWED_ACTIONS = ['index', 'update', 'shop_update'];


    protected $searchFields = 'id,title';

    /**
     * 查看
     */
    public function index()
    {
        //设置过滤方法
        $this->request->filter(['strip_tags', 'trim']);
        if ($this->request->isAjax()) {
            $this->model = new AdminLog;
            list($where, $sort, $order, $offset, $limit, $page) = $this->buildparams();

            $list = $this->model
                ->where($where)
                ->where('admin_id', $this->auth->id)
                ->order($sort, $order)
                ->paginate(['list_rows' => $limit, 'page' => $page]);

            $result = array("total" => $list->total(), "rows" => $list->items());

            return json($result);
        }
        $shopId = $this->auth->getShopId();
        $shopInfo = $shopId > 0 ? Db::name('tenant_shop')->where('id', $shopId)->find() : null;
        $shopStatusList = [1 => '待审核', 2 => '审核通过', 3 => '审核拒绝'];
        $this->view->assign([
            'shop_info' => $shopInfo ?: [],
            'shopStatusList' => $shopStatusList,
            'shop_status_text' => $shopInfo ? ($shopStatusList[(int)$shopInfo['status']] ?? '未知') : '',
        ]);
        return $this->view->fetch();
    }

    /**
     * 更新个人信息
     */
    public function update()
    {
        if ($this->request->isPost()) {
            $this->token();
            $params = $this->request->post("row/a", []);
            $params = array_intersect_key(
                $params,
                array_flip(array('email', 'nickname', 'password', 'avatar'))
            );
            if (($params['password'] ?? '') === '') {
                unset($params['password']);
            }
            if (!Validate::is($params['email'] ?? '', "email")) {
                $this->error(__("Please input correct email"));
            }
            if (isset($params['password'])) {
                if (!Validate::is($params['password'], "/^[\S]{6,30}$/")) {
                    $this->error(__("Please input correct password"));
                }
            }
            $exist = Admin::where('email', $params['email'])->where('id', '<>', $this->auth->id)->find();
            if ($exist) {
                $this->error(__("Email already exists"));
            }
            if ($params) {
                $admin = Admin::find($this->auth->id);
                if (!$admin) {
                    $this->error(__('No Results were found'));
                }
                // 密码只在提交时以明文校验一次，未修改密码时不带入旧摘要。
                validate(\app\tenant\validate\TenantAdmin::class)
                    ->scene(isset($params['password']) ? 'edit' : 'edit_no_password')
                    ->rule(['username' => 'require|regex:/^\w{3,12}$/|unique:tenant,username,' . $admin['id'],
                        'email' => 'require|email|max:100|unique:tenant,email,' . $admin['id']])
                    ->failException()->check(array_replace($admin->getData(), $params));
                if (isset($params['password'])) {
                    $params['salt'] = '';
                    $params['password'] = Password::hash($params['password']);
                }
                if (!$admin->save($params)) {
                    $this->error('个人资料保存失败');
                }
                $sessionTenant = Session::get('tenant');
                $sessionTenant = is_array($sessionTenant) ? $sessionTenant : [];
                $tenantData = $admin->toArray();
                // 普通账号改密时模型会清空令牌，仅代入会话保留独立的登录信息。
                if (array_key_exists('from_admin', $sessionTenant)) {
                    $tenantData = array_replace($tenantData, array_intersect_key($sessionTenant, array_flip([
                        'token', 'loginip', 'logintime', 'loginfailure', 'from_admin',
                    ])));
                }
                //因为个人资料面板读取的Session显示，修改自己资料后同时更新Session
                Session::set("tenant", $tenantData);
                Session::set("tenant.safecode", $this->auth->getEncryptSafecode($admin));
                $this->success();
            }
            $this->error();
        }
        return;
    }

    /**
     * 更新当前租户店铺档案，仅允许安全资料字段且不改写租户配置值。
     */
    public function shop_update()
    {
        if (!$this->request->isPost()) {
            $this->error(__('Invalid parameters'));
        }
        $this->token();
        $shopId = $this->auth->getShopId();
        if ($shopId <= 0) {
            $this->error('当前账号未绑定有效的租户店铺');
        }
        $params = $this->request->post('shop/a', []);
        if (!is_array($params) || !$params) {
            $this->error(__('Parameter %s can not be empty', ''));
        }
        $allowed = ['name', 'logo', 'contact_name', 'contact_mobile', 'address', 'address_detail', 'address_city', 'province', 'city', 'district', 'longitude', 'latitude', 'content'];
        $unknown = array_diff(array_keys($params), $allowed);
        if ($unknown) {
            $this->error('包含不允许修改的商家字段');
        }
        $textFields = ['name', 'logo', 'contact_name', 'contact_mobile', 'address', 'address_detail', 'address_city', 'longitude', 'latitude', 'content'];
        $intFields = ['province', 'city', 'district'];
        $data = [];
        foreach ($allowed as $field) {
            if (!array_key_exists($field, $params)) {
                continue;
            }
            if (!is_scalar($params[$field]) && $params[$field] !== null) {
                $this->error('商家资料格式无效');
            }
            $value = trim((string)$params[$field]);
            if (in_array($field, $textFields, true)) {
                $value = trim(strip_tags($value));
                if ($field !== 'content' && preg_match('/[\x00-\x1f\x7f]/', $value)) {
                    $this->error('商家资料包含非法字符');
                }
                $data[$field] = $value;
            } elseif (in_array($field, $intFields, true)) {
                if ($value === '' || $value === 'null') {
                    $data[$field] = null;
                } elseif (!preg_match('/^\d+$/D', $value)) {
                    $this->error('商家地区编号无效');
                } else {
                    $data[$field] = (int)$value;
                }
            }
        }
        if (!$data) {
            $this->error(__('Parameter %s can not be empty', ''));
        }
        if (array_key_exists('name', $data) && $data['name'] === '') {
            $this->error('店铺名称不能为空');
        }
        $limits = [
            'name' => 100,
            'logo' => 100,
            'contact_name' => 50,
            'contact_mobile' => 30,
            'address' => 200,
            'address_detail' => 200,
            'address_city' => 255,
            'longitude' => 30,
            'latitude' => 30,
            'content' => 20000,
        ];
        foreach ($limits as $field => $limit) {
            if (array_key_exists($field, $data) && is_string($data[$field]) && mb_strlen($data[$field]) > $limit) {
                $this->error('商家资料超出长度限制');
            }
        }
        if (isset($data['logo']) && $data['logo'] !== '') {
            if (stripos($data['logo'], 'javascript:') !== false
                || !preg_match('@^(?:(?:https?:)?//|/)?[A-Za-z0-9_\-.\/~%?&=:\+#]+$@D', $data['logo'])) {
                $this->error('Logo 地址无效');
            }
        }
        foreach (['longitude', 'latitude'] as $coord) {
            if (isset($data[$coord]) && $data[$coord] !== '' && !preg_match('/^-?\d+(?:\.\d+)?$/D', $data[$coord])) {
                $this->error('经纬度格式无效');
            }
        }
        try {
            Db::transaction(function () use ($shopId, $data) {
                $shop = Db::name('tenant_shop')->where('id', $shopId)->lock(true)->find();
                if (!$shop) {
                    throw new \think\Exception('租户店铺不存在');
                }
                $data['update_time'] = time();
                if (Db::name('tenant_shop')->where('id', $shopId)->update($data) === false) {
                    throw new \think\Exception('商家资料保存失败');
                }
            });
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
        }
        $this->success();
    }
}

