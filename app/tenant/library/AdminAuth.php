<?php

namespace app\tenant\library;

use app\admin\library\AdminAuth as PlatformAdminAuth;
use app\tenant\model\TenantAdmin as Admin;
use app\tenant\model\TenantAuthGroup as AuthGroup;
use app\tenant\model\TenantAuthRule as AuthRule;
use app\common\service\TenantPermissionService;
use app\common\library\Password;
use kernel\services\AuthService;
use think\facade\Config;
use think\facade\Cookie;
use think\facade\Db;
use think\facade\Event;
use think\facade\Session;
use util\Random;
use util\Tree;

class AdminAuth extends AuthService
{
    protected $_error = '';
    protected $requestUri = '';
    protected $breadcrumb = [];
    /** @var array|null 退出登录前的账号信息，供操作日志记录。 */
    public $backendlog = null;
    protected static $tableFieldCache = [];
    protected $logined = false; //登录状态

    /** 代入会话结束或失效后，阻止旧保持登录 Cookie 自动切换租户的会话标记 */
    public const AUTOLOGIN_BLOCKED_SESSION_KEY = 'tenant_autologin_blocked';

    public function __construct()
    {
        parent::__construct();
        $this->config = array_merge($this->config, [
            'auth_group'        => 'tenant_auth_group',
            'auth_group_access' => 'tenant_auth_group_access',
            'auth_rule'         => 'tenant_auth_rule',
            'auth_user'         => 'tenant',
        ]);
    }

    public function __get($name)
    {
        return Session::get('tenant.' . $name);
    }

    /**
     * 管理员登录
     *
     * @param string $username 用户名
     * @param string $password 密码
     * @param int    $keeptime 有效时长
     * @return  boolean
     */
    public function login($username, $password, $keeptime = 0)
    {
        $admin = Db::transaction(function () use ($username, $password) {
            $admin = Admin::where(['username' => $username])->lock(true)->find();
            if (!$admin) {
                $this->setError('Username is incorrect');
                return false;
            }
            if ($admin['status'] == 'hidden') {
                $this->setError('Admin is forbidden');
                return false;
            }
            if (!$this->checkTenantShopAvailable($admin)) {
                return false;
            }
            $lastFailureTime = (int)$admin->getData('updatetime');
            if (Config::get('rocket.login_failure_retry') && (int)$admin->loginfailure >= 10 && time() - $lastFailureTime < 86400) {
                $this->setError('Please try again after 1 day');
                return false;
            }
            if (!Password::verify($password, $admin->password, $admin->salt)) {
                $admin->loginfailure = (time() - $lastFailureTime >= 86400 ? 0 : (int)$admin->loginfailure) + 1;
                $admin->save();
                $this->setError('Password is incorrect');
                return false;
            }
            if (Password::needsRehash($admin->password) && !$admin->save(['password' => Password::hash($password), 'salt' => ''])) {
                throw new \RuntimeException('密码摘要更新失败');
            }
            $admin->loginfailure = 0;
            $admin->logintime = time();
            $admin->loginip = request()->ip();
            $admin->token = Random::uuid();
            if (!$admin->save()) {
                throw new \RuntimeException('管理员登录状态保存失败');
            }
            return $admin;
        });
        if (!$admin) {
            return false;
        }
        //认证成功后销毁旧会话存储并重建会话 ID，防止会话固定攻击；内存中的其他身份随新 ID 重新写入
        Session::regenerate(true);
        Session::delete(self::AUTOLOGIN_BLOCKED_SESSION_KEY);
        Session::delete("tenant");
        Session::set("tenant", $admin->toArray());
        Session::set("tenant.safecode", $this->getEncryptSafecode($admin));
        if ($keeptime) {
            $this->keeplogin($admin, $keeptime);
        } else {
            // 显式普通登录未选择保持登录时，清理其他租户遗留的保持登录凭据。
            Cookie::delete("tenant_keeplogin");
        }
        return true;
    }

    /**
     * 退出登录；平台代入会话只清理自身，不撤销主账号令牌或保持登录凭据
     */
    public function logout()
    {
        $session = Session::get('tenant');
        $impersonation = $this->isImpersonationSession($session);
        if (!$impersonation && is_array($session)) {
            $adminId = (int)($session['id'] ?? 0);
            $token = (string)($session['token'] ?? '');
            if ($adminId > 0 && $token !== '') {
                // 仅撤销仍属于当前会话的令牌，避免旧会话退出覆盖新登录。
                Admin::where('id', $adminId)->where('token', $token)->update(['token' => '']);
            }
        }
        $this->logined = false; //重置登录状态
        Session::delete("tenant");
        if ($impersonation) {
            // 保留其他租户的保持登录 Cookie，但阻止退出后无提示自动切换。
            $this->blockAutologin();
        } else {
            Session::delete(self::AUTOLOGIN_BLOCKED_SESSION_KEY);
            Cookie::delete("tenant_keeplogin");
            // 向客户端发送一个 HTTP cookie
            setcookie('tenant_userinfo', '', $_SERVER['REQUEST_TIME'] - 3600, rtrim(dirname(parse_url((string)url('index/index', [], false), PHP_URL_PATH), 2), '/\\') ?: '/');
        }

        return true;
    }

    /**
     * 自动登录
     * @return boolean
     */
    public function autologin()
    {
        if ($this->isAutologinBlocked()) {
            return false;
        }
        $keeplogin = Cookie::get('tenant_keeplogin');
        if (!$keeplogin) {
            return false;
        }
        [$id, $keeptime, $expiretime, $key] = array_pad(explode('|', $keeplogin, 4), 4, null);
        if ($id && $keeptime && $expiretime && $key && (int)$expiretime > time()) {
            $admin = Admin::find($id);
            if (!$admin || !$admin->token) {
                return false;
            }
            if ($admin['status'] == 'hidden' || !$this->checkTenantShopAvailable($admin)) {
                Cookie::delete("tenant_keeplogin");
                return false;
            }
            //token有变更
            if ($key !== $this->getKeeploginKey($admin, $keeptime, $expiretime)) {
                return false;
            }
            $ip = request()->ip();
            //IP有变动
            if ($admin->loginip !== $ip) {
                return false;
            }
            //自动登录成功后销毁旧会话存储并重建会话 ID，防止会话固定攻击
            Session::regenerate(true);
            Session::delete("tenant");
            Session::set("tenant", $admin->toArray());
            Session::set("tenant.safecode", $this->getEncryptSafecode($admin));
            //刷新自动登录的时效
            $this->keeplogin($admin, (int)$keeptime);
            return true;
        } else {
            return false;
        }
    }

    /**
     * 刷新保持登录的Cookie
     *
     * @param int $keeptime
     * @return  boolean
     */
    protected function keeplogin($admin, $keeptime = 0)
    {
        if ($keeptime) {
            $expiretime = time() + $keeptime;
            $key = $this->getKeeploginKey($admin, $keeptime, $expiretime);
            Cookie::set('tenant_keeplogin', implode('|', [$admin['id'], $keeptime, $expiretime, $key]), $keeptime);
            return true;
        }
        return false;
    }

    /**
     * 获取密码加密后的字符串
     * @param string $password 密码
     * @param string $salt     密码盐
     * @return string
     */
    public function getEncryptPassword($password, $salt = '')
    {
        return md5(md5($password) . $salt);
    }

    /**
     * 获取密码加密后的自动登录码
     * @param string $password 密码
     * @param string $salt     密码盐
     * @return string
     */
    public function getEncryptKeeplogin($params, $keeptime)
    {
        $expiretime = time() + $keeptime;
        $key = md5(md5($params['id']) . md5($keeptime) . md5($expiretime) . $params['token'] . config('token.key'));
        return implode('|', [$this->id, $keeptime, $expiretime, $key]);
    }

    /**
     * 获取自动登录Key
     * @param $params
     * @param $keeptime
     * @param $expiretime
     * @return string
     */
    public function getKeeploginKey($params, $keeptime, $expiretime)
    {
        $key = md5(md5($params['id']) . md5($keeptime) . md5($expiretime) . $params['token'] . config('token.key'));
        return $key;
    }

    /**
     * 获取加密后的安全码
     * @param $params
     * @return string
     */
    public function getEncryptSafecode($params)
    {
        $version = empty($params['shop_id']) ? 0 : (int)Db::name('tenant_shop')->where('id', $params['shop_id'])->value('service_version');
        // 版本为零保持既有会话有效；停用后即使恢复，旧会话也不能重新生效。
        return md5(md5($params['username']) . md5(Password::sessionFingerprint($params['password'])) . config('token.key') . ($version > 0 ? ':' . $version : ''));
    }

    public function check($name, $uid = '', $relation = 'or', $mode = 'url')
    {
        $uid = $uid ? $uid : $this->id;
        // 单个权限的新旧名称任选其一即可，合并检查避免反复加载同一组授权。
        if (is_string($name) && strpos($name, ',') === false && in_array($relation, ['or', 'and'], true)) {
            $name = array_unique(array_merge([$name], $this->getRuleNameAliases($name)));
            $relation = 'or';
        }
        return parent::check($name, $uid, $relation, $mode);
    }

    /**
     * 获取租户模块重命名后的旧权限节点别名，兼容数据库中尚未迁移的菜单规则。
     */
    public function getRuleNameAliases($name)
    {
        $original = strtolower(trim((string)$name));
        $name = strtolower(str_replace('.', '/', trim((string)$name, '/')));
        $map = [
            'auth/tenant_admin_log'     => ['auth/adminlog', 'auth/manystorelog', 'general/log'],
            'auth/tenant_admin'         => ['auth/admin', 'auth/manystore'],
            'auth/tenant_auth_group'    => 'auth/group',
            'general/tenant_attachment' => 'general/attachment',
            'general/tenant_config'     => 'general/config',
        ];
        $aliases = [$original, $name];
        // 菜单生成使用点号分隔控制器目录，动作前保留斜杠。
        $separator = strrpos($name, '/');
        if ($separator !== false) {
            $aliases[] = str_replace('/', '.', substr($name, 0, $separator)) . substr($name, $separator);
        }
        foreach ($map as $new => $old) {
            if ($name === $new || strpos($name, $new . '/') === 0) {
                foreach ((array)$old as $path) {
                    $alias = $path . substr($name, strlen($new));
                    $aliases[] = $alias;
                    $aliases[] = str_replace('/', '.', $path) . substr($name, strlen($new));
                }
            }
        }
        return array_values(array_unique($aliases));
    }

    /**
     * 检测当前控制器和方法是否匹配传递的数组
     *
     * @param array $arr 需要验证权限的数组
     * @return bool
     */
    public function match($arr = [])
    {
        $arr = is_array($arr) ? $arr : explode(',', $arr);
        if (!$arr) {
            return false;
        }

        $arr = array_map('strtolower', $arr);
        // 是否存在
        if (in_array(strtolower(request()->action()), $arr) || in_array('*', $arr)) {
            return true;
        }

        // 没找到匹配
        return false;
    }

    /**
     * 检测是否登录
     *
     * @return boolean
     */
    public function isLogin()
    {
        if ($this->logined) {
            return true;
        }
        $admin = Session::get('tenant');
        if (!$admin) {
            return false;
        }
        $impersonation = $this->isImpersonationSession($admin);
        if (!is_array($admin) || empty($admin['id'])) {
            $this->clearLoginSession($impersonation);
            return false;
        }
        $my = Admin::find($admin['id']);
        if (!$my) {
            $this->clearLoginSession($impersonation);
            return false;
        }
        $forceLogin = false;
        if ($impersonation) {
            $source = $admin['from_admin'];
            $platformAuth = PlatformAdminAuth::instance();
            // 平台代入标记必须同时匹配当前主账号、店铺和仍有效的平台管理员权限。
            if (!is_array($source)
                || (int)($my['is_main'] ?? 0) !== 1
                || (int)($my['shop_id'] ?? 0) <= 0
                || (int)($source['shop_id'] ?? 0) !== (int)$my['shop_id']
                || (int)($source['admin_id'] ?? 0) <= 0
                || !$platformAuth->isLogin()
                || (int)($source['admin_id'] ?? 0) !== (int)$platformAuth->id
                || !$platformAuth->check('tenant.shop/directlogin')) {
                $this->clearLoginSession(true);
                return false;
            }
            $forceLogin = true;
        }
        if (($my['status'] ?? 'normal') === 'hidden') {
            $this->clearLoginSession($impersonation);
            return false;
        }
        if (!$this->checkTenantShopAvailable($my, $forceLogin)) {
            $this->clearLoginSession($impersonation);
            return false;
        }
        //校验安全码，可用于判断关键信息发生了变更需要重新登录
        if (!isset($admin['safecode']) || $this->getEncryptSafecode($my) !== $admin['safecode']) {
            $this->clearLoginSession($impersonation);
            return false;
        }
        //判断是否同一时间同一账号只能在一个地方登录；代入会话使用独立令牌，不依赖主账号数据库令牌。
        if (!$impersonation && Config::get('rocket.login_unique')) {
            if ($my['token'] !== $admin['token']) {
                // 旧会话只能清理自身，数据库中的令牌属于新会话。
                $this->clearLoginSession(false);
                return false;
            }
        }
        //判断管理员IP是否变动
        if (Config::get('rocket.loginip_check')) {
            if (!isset($admin['loginip']) || $admin['loginip'] != request()->ip()) {
                if ($impersonation) {
                    $this->clearLoginSession(true);
                } else {
                    $this->logout();
                }
                return false;
            }
        }
        $this->logined = true;
        return true;
    }

    /**
     * 判断当前租户登录态是否由平台快捷代入产生
     *
     * @param mixed $admin 租户会话数据
     * @return bool
     */
    protected function isImpersonationSession($admin): bool
    {
        return is_array($admin) && array_key_exists('from_admin', $admin);
    }

    /**
     * 判断当前会话是否已阻止保持登录 Cookie 自动恢复租户身份。
     *
     * @return bool
     */
    protected function isAutologinBlocked(): bool
    {
        return (bool) Session::get(self::AUTOLOGIN_BLOCKED_SESSION_KEY, false);
    }

    /**
     * 标记当前会话在显式登录前禁止保持登录 Cookie 自动恢复。
     *
     * @return void
     */
    protected function blockAutologin(): void
    {
        Session::set(self::AUTOLOGIN_BLOCKED_SESSION_KEY, 1);
    }

    /**
     * 清理当前租户登录态，不再写数据库，避免禁用租户时产生额外模型过滤。
     *
     * @param bool $preserveKeeplogin 是否保留主账号的保持登录凭据
     * @return void
     */
    protected function clearLoginSession(bool $preserveKeeplogin = false): void
    {
        $this->logined = false;
        Session::delete("tenant");
        if ($preserveKeeplogin) {
            // 代入会话失效时保留主账号保持登录凭据，但禁止无提示切换。
            $this->blockAutologin();
        } else {
            Session::delete(self::AUTOLOGIN_BLOCKED_SESSION_KEY);
            Cookie::delete("tenant_keeplogin");
            setcookie('tenant_userinfo', '', $_SERVER['REQUEST_TIME'] - 3600, rtrim(dirname(parse_url((string)url('index/index', [], false), PHP_URL_PATH), 2), '/\\') ?: '/');
        }
    }

    /**
     * 获取当前请求的URI
     * @return string
     */
    public function getRequestUri()
    {
        return $this->requestUri;
    }

    /**
     * 设置当前请求的URI
     * @param string $uri
     */
    public function setRequestUri($uri)
    {
        $this->requestUri = $uri;
    }

    public function getShopId()
    {
        return (int)($this->shop_id ?? 0);
    }

    /**
     * 按指定数据库连接读取并缓存数据表字段列表。
     *
     * @param string      $table      完整表名
     * @param string|null $connection 连接配置名，省略时使用默认连接
     * @return array
     */
    public function getTableFields($table, $connection = null)
    {
        if (!is_string($table) || $table === '') {
            throw new \InvalidArgumentException('Invalid table name');
        }
        $connectionName = $connection === null ? '' : (string) $connection;
        if ($connectionName === '') {
            $connectionName = (string) Config::get('database.default', '');
        }
        // 连接名和表名可能区分大小写，字段缓存必须保留原始标识。
        $key = serialize([$connectionName, $table]);
        if (!array_key_exists($key, self::$tableFieldCache)) {
            $fields = Db::connect($connectionName === '' ? null : $connectionName)->getTableFields($table);
            if (!is_array($fields) || !$fields) {
                throw new \RuntimeException('Unable to resolve table fields');
            }
            self::$tableFieldCache[$key] = array_values($fields);
        }
        return self::$tableFieldCache[$key];
    }

    /**
     * 判断默认连接的数据表是否包含指定字段，保留原有子类签名。
     *
     * @param string      $table      完整表名
     * @param string      $field      字段名
     * @return bool
     */
    public function tableHasField($table, $field)
    {
        return in_array($field, $this->getTableFields($table), true);
    }

    /**
     * 读取账号当前有效角色，确保权限撤销立即参与后续授权判断。
     *
     * @param mixed $uid 账号ID，默认使用当前登录账号
     * @return array
     */
    public function getGroups($uid = null)
    {
        $uid = is_null($uid) ? $this->id : $uid;

        $groupAccessTable = Db::name($this->config['auth_group_access'])->getTable();
        $groupTable = Db::name($this->config['auth_group'])->getTable();
        $userTable = Db::name($this->config['auth_user'])->getTable();

        $query = Db::name($this->config['auth_group_access'])
            ->alias('aga')
            ->join($this->config['auth_group'] . ' ag', 'aga.group_id = ag.id', 'LEFT')
            ->join($this->config['auth_user'] . ' au', 'aga.uid = au.id', 'LEFT')
            ->field('aga.uid,aga.group_id,ag.id,ag.pid,ag.name,ag.rules')
            ->where('aga.uid', $uid)
            ->where('ag.status', 'normal');

        if ($this->getShopId()) {
            if ($this->tableHasField($groupAccessTable, 'shop_id')) {
                $query->where('aga.shop_id', $this->getShopId());
            }
            if ($this->tableHasField($groupTable, 'shop_id')) {
                $query->where('ag.shop_id', $this->getShopId());
            }
            if ($this->tableHasField($userTable, 'shop_id')) {
                $query->where('au.shop_id', $this->getShopId());
            }
        }

        return $query->select()->toArray();
    }

    /**
     * 获取账号当前可用的规则名称，缓存同时受套餐与角色权限约束。
     *
     * @param mixed $uid 账号ID，默认使用当前登录账号
     * @return array
     */
    public function getRuleList($uid = null)
    {
        $uid = is_null($uid) ? $this->id : $uid;
        $_rulelist = &$this->ruleListCache;
        $ids = $this->getRuleIds($uid);
        $shopId = $this->getShopId();
        $cacheKey = $uid . ':' . $shopId . ':' . TenantPermissionService::getPermissionSignature($shopId, $ids);
        $sessionKey = '_tenant_rule_list_' . $cacheKey;
        if (isset($_rulelist[$cacheKey])) {
            return $_rulelist[$cacheKey];
        }
        if (2 == $this->config['auth_type'] && Session::has($sessionKey)) {
            return Session::get($sessionKey);
        }

        if (empty($ids)) {
            $_rulelist[$cacheKey] = [];
            return [];
        }

        $ruleTable = Db::name($this->config['auth_rule'])->getTable();
        $query = Db::name($this->config['auth_rule'])->where('status', 'normal');
        if (!in_array('*', $ids)) {
            $query->whereIn('id', $ids);
        }
        if ($this->getShopId() && $this->tableHasField($ruleTable, 'shop_id')) {
            $query->where('shop_id', $this->getShopId());
        }
        $this->rules = $query->field('id,pid,condition,icon,name,title,ismenu')->select();

        $rulelist = [];
        if (in_array('*', $ids)) {
            $rulelist[] = '*';
        }
        foreach ($this->rules as $rule) {
            if (TenantPermissionService::isRuleHardDeniedForNormalShop((string)($rule['name'] ?? ''))) {
                continue;
            }
            if (!empty($rule['condition']) && !in_array('*', $ids)) {
                $user = $this->getUserInfo($uid);
                $nums = 0;
                $condition = str_replace(['&&', '||'], "\r\n", $rule['condition']);
                $condition = preg_replace('/\{(\w*?)\}/', '\\1', $condition);
                $conditionArr = explode("\r\n", $condition);
                foreach ($conditionArr as $index => $item) {
                    preg_match("/^(\w+)\s?([\>\<\=]+)\s?(.*)$/", trim($item), $matches);
                    if ($matches && isset($user[$matches[1]]) && version_compare($user[$matches[1]], $matches[3], $matches[2])) {
                        $nums++;
                    }
                }
                if ($conditionArr && ((stripos($rule['condition'], "||") !== false && $nums > 0) || count($conditionArr) == $nums)) {
                    $rulelist[$rule['id']] = strtolower($rule['name']);
                }
            } else {
                $rulelist[$rule['id']] = strtolower($rule['name']);
            }
        }
        $_rulelist[$cacheKey] = array_unique($rulelist);
        if (2 == $this->config['auth_type']) {
            Session::set($sessionKey, $_rulelist[$cacheKey]);
        }
        return $_rulelist[$cacheKey];
    }

    public function getUserInfo($uid = null)
    {
        $uid = is_null($uid) ? $this->id : $uid;

        return $uid != $this->id ? Admin::find(intval($uid)) : Session::get('tenant');
    }

    public function getRuleIds($uid = null)
    {
        $uid = is_null($uid) ? $this->id : $uid;
        $groupRuleIds = parent::getRuleIds($uid);
        $shopId = $this->getShopId();
        $availableRuleIds = TenantPermissionService::getAvailableRuleIds($shopId);
        if (in_array('*', $groupRuleIds, true)) {
            return $availableRuleIds;
        }

        return array_values(array_intersect(array_map('intval', $groupRuleIds), $availableRuleIds));
    }

    /**
     * 校验租户店铺是否允许进入租户后台
     *
     * @param mixed $admin 租户账号
     * @param bool $allowDisabled 是否允许平台代入禁用租户
     * @return bool
     */
    protected function checkTenantShopAvailable($admin, bool $allowDisabled = false): bool
    {
        $shopId = (int)($admin['shop_id'] ?? 0);
        if ($shopId <= 0) {
            return true;
        }

        $shop = Db::name('tenant_shop')->where('id', $shopId)->find();
        if (!$shop) {
            $this->setError('Tenant shop does not exist');
            return false;
        }

        if (!$allowDisabled && ($shop['service_status'] ?? 'normal') !== 'normal') {
            $this->setError('租户服务已停用：' . ($shop['service_reason'] ?: '请联系平台管理员'));
            return false;
        }
        $status = $shop['status'] ?? null;
        if (!$allowDisabled && !in_array($status, [2, '2', 'approved', 'normal'], true)) {
            $this->setError('Tenant shop is not approved');
            return false;
        }

        return true;
    }

    /**
     * 按管理员组判断租户内的超级管理员身份。
     *
     * @return bool
     */
    public function isSuperAdmin()
    {
        // 套餐过滤的是可用菜单，不改变管理员组身份。
        return in_array('*', parent::getRuleIds($this->id), true);
    }

    /**
     * 获取管理员所属于的分组ID
     * @param int $uid
     * @return array
     */
    public function getGroupIds($uid = null)
    {
        $groups = $this->getGroups($uid);
        $groupIds = [];
        foreach ($groups as $K => $v) {
            $groupIds[] = (int)$v['group_id'];
        }
        return $groupIds;
    }

    /**
     * 取出当前管理员所拥有权限的分组
     * @param boolean $withself 是否包含当前所在的分组
     * @return array
     */
    public function getChildrenGroupIds($withself = false)
    {
        //取出当前管理员所有的分组
        $groups = $this->getGroups();
        $groupIds = array_column(collect($groups)->toArray(), 'id');
        $originGroupIds = $groupIds;
        foreach ($groups as $k => $v) {
            if (in_array($v['pid'], $originGroupIds)) {
                $groupIds = array_diff($groupIds, [$v['id']]);
                unset($groups[$k]);
            }
        }
        // 取出所有分组
        $groupList = AuthGroup::where($this->isSuperAdmin() ? '1=1' : ['status' => 'normal'])->select();
        $objList = [];
        foreach ($groups as $k => $v) {
            if ($v['rules'] === '*') {
                $objList = $groupList;
                break;
            }
            // 取出包含自己的所有子节点
            $childrenList = Tree::instance()->init($groupList, 'pid')->getChildren($v['id'], true);
            $obj = Tree::instance()->init($childrenList, 'pid')->getTreeArray($v['pid']);
            $objList = array_merge($objList, Tree::instance()->getTreeList($obj));
        }
        $childrenGroupIds = [];
        foreach ($objList as $k => $v) {
            $childrenGroupIds[] = $v['id'];
        }
        if (!$withself) {
            $childrenGroupIds = array_diff($childrenGroupIds, $groupIds);
        }
        return $childrenGroupIds;
    }

    /**
     * 取出当前管理员所拥有权限的管理员
     * @param boolean $withself 是否包含自身
     * @return array
     */
    public function getChildrenAdminIds($withself = false)
    {
        $childrenAdminIds = [];
        if (!$this->isSuperAdmin()) {
            $groupIds = array_values(array_unique(array_map('intval', $this->getChildrenGroupIds(false))));
            if ($groupIds) {
                $accessTable = $this->config['auth_group_access'];
                $candidateUids = Db::name($accessTable)
                    ->where('group_id', 'in', $groupIds)
                    ->column('uid');
                $candidateUids = array_values(array_unique(array_map('intval', $candidateUids)));
                if ($candidateUids) {
                    $managedGroups = array_flip($groupIds);
                    $userGroups = [];
                    $accessRows = Db::name($accessTable)->where('uid', 'in', $candidateUids)->field('uid,group_id')->select()->toArray();
                    foreach ($accessRows as $access) {
                        $userGroups[(int)$access['uid']][] = (int)$access['group_id'];
                    }
                    $manageableUids = [];
                    foreach ($userGroups as $uid => $userGroupIds) {
                        if ($userGroupIds && !array_diff($userGroupIds, array_keys($managedGroups))) {
                            $manageableUids[] = (int)$uid;
                        }
                    }
                    if ($manageableUids) {
                        $adminQuery = Db::name($this->config['auth_user'])->where('id', 'in', $manageableUids);
                        $adminTable = Db::name($this->config['auth_user'])->getTable();
                        if ($this->tableHasField($adminTable, 'shop_id')) {
                            $adminQuery->where('shop_id', $this->getShopId());
                        }
                        $childrenAdminIds = array_map('intval', $adminQuery->column('id'));
                    }
                }
            }
        } else {
            //超级管理员拥有所有人的权限
            $childrenAdminIds = array_map('intval', Admin::column('id'));
        }
        if ($withself) {
            if (!in_array((int)$this->id, $childrenAdminIds, true)) {
                $childrenAdminIds[] = (int)$this->id;
            }
        } else {
            $childrenAdminIds = array_diff($childrenAdminIds, [(int)$this->id]);
        }
        return array_values($childrenAdminIds);
    }

    /**
     * 获得面包屑导航
     * @param string $path
     * @return array
     */
    public function getBreadCrumb($path = '')
    {
        if ($this->breadcrumb || !$path) {
            return $this->breadcrumb;
        }
        $titleArr = [];
        $menuArr = [];
        $moduleurl = rtrim(dirname((string)url('index/index', [], false), 2), '/\\');
        $urlArr = explode('/', $path);
        foreach ($urlArr as $index => $item) {
            $pathArr[implode('/', array_slice($urlArr, 0, $index + 1))] = $index;
        }
        if (!$this->rules && $this->id) {
            $this->getRuleList();
        }
        foreach ($this->rules as $rule) {
            if (isset($pathArr[$rule['name']])) {
                $rule['title'] = __($rule['title']);
                $rule['url'] = $moduleurl . '/' . $rule['name'] . (strpos($rule['name'], '/') === false ? '/index' : '');
                $titleArr[$pathArr[$rule['name']]] = $rule['title'];
                $menuArr[$pathArr[$rule['name']]] = $rule;
            }
        }
        if (!$menuArr) {
            foreach ($this->getRuleNameAliases($path) as $aliasPath) {
                $aliasUrlArr = explode('/', $aliasPath);
                $aliasPathArr = [];
                foreach ($aliasUrlArr as $index => $item) {
                    $aliasPathArr[implode('/', array_slice($aliasUrlArr, 0, $index + 1))] = $index;
                }
                foreach ($this->rules as $rule) {
                    if (isset($aliasPathArr[$rule['name']])) {
                        $rule['title'] = __($rule['title']);
                        $rule['url'] = $moduleurl . '/' . $rule['name'] . (strpos($rule['name'], '/') === false ? '/index' : '');
                        $menuArr[$aliasPathArr[$rule['name']]] = $rule;
                    }
                }
                if ($menuArr) {
                    break;
                }
            }
        }
        ksort($menuArr);
        $this->breadcrumb = $menuArr;
        return $this->breadcrumb;
    }

    /**
     * 获取左侧和顶部菜单栏
     *
     * @param array  $params    URL对应的badge数据
     * @param string $fixedPage 默认页
     * @return array
     */
    public function getSidebar($params = [], $fixedPage = 'dashboard')
    {
        // 边栏开始
        $params = Event::trigger("tenant_sidebar_begin", $params, true) ?: $params;
        $colorArr = ['red', 'green', 'yellow', 'blue', 'teal', 'orange', 'purple'];
        $colorNums = count($colorArr);
        $badgeList = [];
        $moduleurl = rtrim(dirname((string)url('index/index', [], false), 2), '/\\');
        // 生成菜单的badge
        foreach ($params as $k => $v) {
            $url = $k;
            if (is_array($v)) {
                $nums = $v[0] ?? 0;
                $color = $v[1] ?? $colorArr[(is_numeric($nums) ? $nums : strlen($nums)) % $colorNums];
                $class = $v[2] ?? 'label';
            } else {
                $nums = $v;
                $color = $colorArr[(is_numeric($nums) ? $nums : strlen($nums)) % $colorNums];
                $class = 'label';
            }
            //必须nums大于0才显示
            if ($nums) {
                $badgeList[$url] = '<small class="' . $class . ' pull-right bg-' . $color . '">' . $nums . '</small>';
            }
        }

        // 读取管理员当前拥有的权限节点
        $userRule = $this->getRuleList();
        $selected = $referer = [];
        $refererUrl = Session::get('tenant.referer');
        // 必须将结果集转换为数组
        $ruleList = collect(AuthRule::where('status', 'normal')
            ->where('ismenu', 1)
            ->order('weigh', 'desc')
            ->cache("__tenant_menu__")
            ->select())->toArray();
        $indexRuleList = AuthRule::where('status', 'normal')
            ->where('ismenu', 0)
            ->where('name', 'like', '%/index')
            ->column('name,pid');
        $pidArr = array_unique(array_filter(array_column($ruleList, 'pid')));
        foreach ($ruleList as $k => &$v) {
            if (TenantPermissionService::isRuleHardDeniedForNormalShop((string)($v['name'] ?? ''))) {
                unset($ruleList[$k]);
                continue;
            }
            if ($v['name'] !== 'dashboard' && !in_array(strtolower($v['name']), $userRule)) {
                unset($ruleList[$k]);
                continue;
            }
            $v['extend'] = $v['extend'] ?? '';
            $v['menutype'] = $v['menutype'] ?? 'addtabs';
            $v['url'] = $v['url'] ?? '';
            $v['py'] = $v['py'] ?? '';
            $v['pinyin'] = $v['pinyin'] ?? '';
            $indexRuleName = $v['name'] . '/index';
            if ($v['name'] !== 'dashboard' && isset($indexRuleList[$indexRuleName]) && !in_array($indexRuleName, $userRule)) {
                unset($ruleList[$k]);
                continue;
            }
            $v['icon'] = $v['icon'] . ' fa-fw';
            if (!empty($v['url'])) {
                $v['url'] = preg_match("/^((?:[a-z]+:)?\/\/|data:image\/)(.*)/i", $v['url']) ? $v['url'] : (string)url($v['url'], [], false);
            } else {
                $v['url'] = $moduleurl . '/' . $v['name'] . (strpos($v['name'], '/') === false ? '/index' : '');
            }
            $v['badge'] = $badgeList[$v['name']] ?? '';
            $v['title'] = __($v['title']);
            $v['menuclass'] = in_array($v['menutype'], ['dialog', 'ajax']) ? 'btn-' . $v['menutype'] : '';
            $v['menutabs'] = !$v['menutype'] || in_array($v['menutype'], ['default', 'addtabs']) ? 'addtabs="' . $v['id'] . '"' : '';
            $selected = $v['name'] == $fixedPage ? $v : $selected;
            $referer = $v['url'] == $refererUrl ? $v : $referer;
        }
        $lastArr = array_unique(array_filter(array_column($ruleList, 'pid')));
        $pidDiffArr = array_diff($pidArr, $lastArr);
        foreach ($ruleList as $index => $item) {
            if (in_array($item['id'], $pidDiffArr)) {
                unset($ruleList[$index]);
            }
        }
        if ($selected == $referer) {
            $referer = [];
        }

        $select_id = $referer ? $referer['id'] : ($selected ? $selected['id'] : 0);
        $menu = $nav = '';
        $showSubmenu = config('rocket.show_submenu');
        if (Config::get('rocket.multiplenav')) {
            $topList = [];
            foreach ($ruleList as $index => $item) {
                if (!$item['pid']) {
                    $topList[] = $item;
                }
            }
            $selectParentIds = [];
            $tree = Tree::instance();
            $tree->init($ruleList);
            if ($select_id) {
                $selectParentIds = $tree->getParentsIds($select_id, true);
            }
            foreach ($topList as $index => $item) {
                $childList = Tree::instance()->getTreeMenu(
                    $item['id'],
                    '<li class="@class" pid="@pid"><a @extend href="@url@addtabs" addtabs="@id" class="@menuclass" url="@url" py="@py" pinyin="@pinyin"><i class="@icon"></i> <span>@title</span> <span class="pull-right-container">@caret @badge</span></a> @childlist</li>',
                    $select_id,
                    '',
                    'ul',
                    'class="treeview-menu' . ($showSubmenu ? ' menu-open' : '') . '"'
                );
                $current = in_array($item['id'], $selectParentIds);
                $url = $childList ? 'javascript:;' : $item['url'];
                $addtabs = $childList || !$url ? "" : (stripos($url, "?") !== false ? "&" : "?") . "ref=" . ($item['menutype'] ? $item['menutype'] : 'addtabs');
                $childList = str_replace(
                    '" pid="' . $item['id'] . '"',
                    ' ' . ($current ? '' : 'hidden') . '" pid="' . $item['id'] . '"',
                    $childList
                );
                $nav .= '<li class="' . ($current ? 'active' : '') . '"><a ' . $item['extend'] . ' href="' . $url . $addtabs . '" ' . $item['menutabs'] . ' class="' . $item['menuclass'] . '" url="' . $url . '" title="' . $item['title'] . '"><i class="' . $item['icon'] . '"></i> <span>' . $item['title'] . '</span> <span class="pull-right-container"> </span></a> </li>';
                $menu .= $childList;
            }
        } else {
            // 构造菜单数据
            Tree::instance()->init($ruleList);
            $menu = Tree::instance()->getTreeMenu(
                0,
                '<li class="@class"><a @extend href="@url@addtabs" @menutabs class="@menuclass" url="@url" py="@py" pinyin="@pinyin"><i class="@icon"></i> <span>@title</span> <span class="pull-right-container">@caret @badge</span></a> @childlist</li>',
                $select_id,
                '',
                'ul',
                'class="treeview-menu' . ($showSubmenu ? ' menu-open' : '') . '"'
            );
            if ($selected) {
                $nav .= '<li role="presentation" id="tab_' . $selected['id'] . '" class="' . ($referer ? '' : 'active') . '"><a href="#con_' . $selected['id'] . '" node-id="' . $selected['id'] . '" aria-controls="' . $selected['id'] . '" role="tab" data-toggle="tab"><i class="' . $selected['icon'] . ' fa-fw"></i> <span>' . $selected['title'] . '</span> </a></li>';
            }
            if ($referer) {
                $nav .= '<li role="presentation" id="tab_' . $referer['id'] . '" class="active"><a href="#con_' . $referer['id'] . '" node-id="' . $referer['id'] . '" aria-controls="' . $referer['id'] . '" role="tab" data-toggle="tab"><i class="' . $referer['icon'] . ' fa-fw"></i> <span>' . $referer['title'] . '</span> </a> <i class="close-tab fa fa-remove"></i></li>';
            }
        }

        return [$menu, $nav, $selected, $referer];
    }

    /**
     * 设置错误信息
     *
     * @param string $error 错误信息
     * @return Auth
     */
    public function setError($error)
    {
        $this->_error = $error;
        return $this;
    }

    /**
     * 获取错误信息
     * @return string
     */
    public function getError()
    {
        return $this->_error ? __($this->_error) : '';
    }
}
