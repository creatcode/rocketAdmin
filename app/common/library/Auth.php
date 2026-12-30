<?php

namespace app\common\library;

use app\common\model\User;
use app\common\model\UserGroup;
use app\common\model\UserRule;
use Exception;
use think\facade\Config;
use think\facade\Db;
use think\facade\Event;
use think\facade\Validate;
use util\Random;
use util\Date;

class Auth
{
    protected static $instance = null;
    protected $_error = '';
    protected $_logined = false;
    protected $_user = null;
    protected $_token = '';
    //Token默认有效时长，null表示使用配置文件
    protected $keeptime = null;
    protected $requestUri = '';
    //默认配置
    protected $config = [];
    protected $options = [];
    protected $allowFields = ['id', 'username', 'nickname', 'mobile', 'avatar', 'score'];

    public function __construct($options = [])
    {
        if ($config = Config::get('user')) {
            $this->config = array_merge($this->config, $config);
        }
        $this->options = array_merge($this->config, $options);
    }

    /**
     *
     * @param array $options 参数
     * @return Auth
     */
    public static function instance($options = [])
    {
        $request = request();
        $instances = $request->authInstances ?? [];
        $instance = $instances[static::class] ??= new static($options);
        $request->authInstances = $instances;

        return $instance;
    }

    /**
     * 获取User模型
     * @return User
     */
    public function getUser()
    {
        return $this->_user;
    }

    /**
     * 兼容调用user模型的属性
     *
     * @param string $name
     * @return mixed
     */
    public function __get($name)
    {
        return $this->_user ? $this->_user->$name : null;
    }

    /**
     * 兼容调用user模型的属性
     */
    public function __isset($name)
    {
        return isset($this->_user) ? isset($this->_user->$name) : false;
    }

    /**
     * 根据Token初始化
     *
     * @param string $token Token
     * @return boolean
     */
    public function init($token)
    {
        if ($this->_logined) {
            return true;
        }
        if ($this->_error) {
            return false;
        }
        $data = Token::get($token);
        if (!$data) {
            return false;
        }
        $user_id = intval($data['user_id']);
        if ($user_id > 0) {
            $user = User::find($user_id);
            if (!$user) {
                $this->setError('Account not exist');
                return false;
            }
            if ($user['status'] != 'normal') {
                $this->setError('Account is locked');
                return false;
            }
            $this->_user = $user;
            $this->_logined = true;
            $this->_token = $token;

            //初始化成功的事件
            Event::trigger("user_init_successed", $this->_user);

            return true;
        } else {
            $this->setError('You are not logged in');
            return false;
        }
    }

    /** 消费验证码前预检占用情况，实际注册时重新校验。 */
    public function canRegister($username, $email = '', $mobile = ''): bool
    {
        // 检测用户名、昵称、邮箱、手机号是否存在
        if (User::getByUsername($username)) {
            $this->setError('Username already exist');
            return false;
        }
        if (User::getByNickname($username)) {
            $this->setError('Nickname already exist');
            return false;
        }
        if ($email && User::getByEmail($email)) {
            $this->setError('Email already exist');
            return false;
        }
        if ($mobile && User::getByMobile($mobile)) {
            $this->setError('Mobile already exist');
            return false;
        }

        return true;
    }

    /**
     * 注册用户
     *
     * @param string $username 用户名
     * @param string $password 密码
     * @param string $email    邮箱
     * @param string $mobile   手机号
     * @param array  $extend   扩展参数
     * @return boolean
     */
    public function register($username, $password, $email = '', $mobile = '', $extend = [])
    {
        if (!$this->canRegister($username, $email, $mobile)) {
            return false;
        }

        $ip = request()->ip();
        $time = time();

        $data = [
            'username' => $username,
            'password' => $password,
            'email'    => $email,
            'mobile'   => $mobile,
            'level'    => 1,
            'score'    => 0,
            'avatar'   => '',
        ];
        $params = array_merge($data, [
            'nickname'  => preg_match("/^1[3-9]{1}\d{9}$/", $username) ? substr_replace($username, '****', 3, 4) : $username,
            'salt'      => '',
            'jointime'  => $time,
            'joinip'    => $ip,
            'logintime' => $time,
            'loginip'   => $ip,
            'prevtime'  => $time,
            'status'    => 'normal'
        ]);
        return $this->issueLogin(function () use ($params, $password, $extend) {
            $params['password'] = Password::hash($password);
            $user = User::create(array_merge($params, $extend));
            return User::find($user->id);
        }, 'user_register_successed');
    }

    /**
     * 用户登录
     *
     * @param string $account  账号,用户名、邮箱、手机号
     * @param string $password 密码
     * @return boolean
     */
    public function login($account, $password)
    {
        $field = Validate::is($account, 'email') ? 'email' : (Validate::regex($account, '/^1\d{10}$/') ? 'mobile' : 'username');
        return $this->issueLogin(function () use ($field, $account, $password) {
            $user = User::where([$field => $account])->lock(true)->find();
            if (!$user) {
                $this->setError('Account is incorrect');
                return false;
            }
            if ($user->status != 'normal') {
                $this->setError('Account is locked');
                return false;
            }
            $time = time();
            $expired = $time - (int)$user->loginfailuretime >= 86400;
            if ($user->loginfailure >= 10 && !$expired) {
                $this->setError('Please try again after 1 day');
                return false;
            }
            if (!Password::verify($password, $user->password, $user->salt)) {
                if (!$user->save(['loginfailure' => ($expired ? 0 : $user->loginfailure) + 1, 'loginfailuretime' => $time])) {
                    throw new \RuntimeException('会员登录失败次数保存失败');
                }
                $this->setError('Password is incorrect');
                return false;
            }
            if (Password::needsRehash($user->password)) {
                $user->password = Password::hash($password);
                $user->salt = '';
            }
            return $this->recordLogin($user);
        }, 'user_login_successed');
    }

    /**
     * 退出
     *
     * @return boolean
     */
    public function logout()
    {
        if (!$this->_logined) {
            $this->setError('You are not logged in');
            return false;
        }
        //设置登录标识
        $this->_logined = false;
        //删除Token
        Token::delete($this->_token);
        //退出成功的事件
        Event::trigger("user_logout_successed", $this->_user);
        return true;
    }

    /**
     * 修改密码
     * @param string $newpassword       新密码
     * @param string $oldpassword       旧密码
     * @param bool   $ignoreoldpassword 忽略旧密码
     * @return boolean
     */
    public function changepwd($newpassword, $oldpassword = '', $ignoreoldpassword = false)
    {
        if (!$this->_logined) {
            $this->setError('You are not logged in');
            return false;
        }
        try {
            return Db::transaction(function () use ($newpassword, $oldpassword, $ignoreoldpassword) {
                $user = User::where('id', $this->_user->id)->lock(true)->find();
                if (!$user || $user->status !== 'normal') {
                    $this->setError('Account is locked');
                    return false;
                }
                if (!$ignoreoldpassword && !Password::verify($oldpassword, $user->password, $user->salt)) {
                    $this->setError('Password is incorrect');
                    return false;
                }
                if (!$user->save(['loginfailure' => 0, 'password' => Password::hash($newpassword), 'salt' => ''])) {
                    throw new \RuntimeException('会员密码保存失败');
                }
                if (!Token::clear($user->id)) {
                    throw new \RuntimeException('会员令牌清理失败');
                }
                $this->_logined = false;
                $this->_token = '';
                $this->_user = $user;
                Event::trigger('user_changepwd_successed', $user);
                return true;
            });
        } catch (\Throwable $e) {
            $this->_logined = false;
            $this->_token = '';
            $this->_user = null;
            return $this->transactionError($e);
        }
    }

    /**
     * 通过验证码重置会员密码，不产生登录态
     * @param int    $userId      控制器预检阶段固定的目标会员ID
     * @param string $contact     手机号或邮箱
     * @param string $field       匹配字段 mobile/email
     * @param string $newpassword 新密码
     * @return boolean
     */
    public function resetpwd($userId, $contact, $field, $newpassword)
    {
        //严格校验匹配字段白名单与目标ID，杜绝按请求参数任意定位账号
        if (!in_array($field, ['mobile', 'email'], true) || !is_int($userId) || $userId <= 0) {
            $this->setError('Invalid parameters');
            return false;
        }
        try {
            return Db::transaction(function () use ($userId, $contact, $field, $newpassword) {
                //事务内按预检ID加锁定位目标，禁止跟随联系方式改到新持有人
                $user = User::where('id', $userId)->lock(true)->find();
                if (!$user) {
                    $this->setError('User not found');
                    return false;
                }
                //复核联系方式仍归属该账号，预检后被转绑一律拒绝
                if ((string)$user->$field !== (string)$contact) {
                    $this->setError('User not found');
                    return false;
                }
                if ($user->status !== 'normal') {
                    $this->setError('Account is locked');
                    return false;
                }
                if (!$user->save(['loginfailure' => 0, 'password' => Password::hash($newpassword), 'salt' => ''])) {
                    throw new \RuntimeException('会员密码保存失败');
                }
                if (!Token::clear($user->id)) {
                    throw new \RuntimeException('会员令牌清理失败');
                }
                Event::trigger('user_changepwd_successed', $user);
                return true;
            });
        } catch (\Throwable $e) {
            return $this->transactionError($e);
        }
    }

    /**
     * 直接登录账号
     * @param int $user_id
     * @return boolean
     */
    public function direct($user_id)
    {
        return $this->issueLogin(function () use ($user_id) {
            $user = User::where('id', $user_id)->where('status', 'normal')->lock(true)->find();
            return $user ? $this->recordLogin($user) : false;
        }, 'user_login_successed');
    }

    private function recordLogin(User $user): User
    {
        if ($user->logintime < Date::unixtime('day')) {
            $user->successions = $user->logintime < Date::unixtime('day', -1) ? 1 : $user->successions + 1;
            $user->maxsuccessions = max($user->successions, $user->maxsuccessions);
        }
        $user->prevtime = $user->logintime;
        $user->loginip = request()->ip();
        $user->logintime = time();
        $user->loginfailure = 0;

        if (!$user->save()) {
            throw new \RuntimeException('会员登录状态保存失败');
        }
        return $user;
    }

    private function issueLogin(callable $loadUser, string $event): bool
    {
        $previous = [$this->_user, $this->_token, $this->_logined];
        $issued = '';
        try {
            return Db::transaction(function () use ($loadUser, $event, &$issued) {
                $user = $loadUser();
                if (!$user) {
                    return false;
                }
                $issued = $this->issueToken($user->id);
                $this->_user = $user;
                $this->_token = $issued;
                $this->_logined = true;
                Event::trigger($event, $user);
                return true;
            });
        } catch (\Throwable $e) {
            [$this->_user, $this->_token, $this->_logined] = $previous;
            // Redis 或独立数据库连接中的令牌不会随会员事务一起回滚。
            if ($issued !== '') {
                try {
                    Token::delete($issued);
                } catch (\Throwable $cleanupError) {
                    \think\facade\Log::error('会员事务失败后无法撤销新令牌');
                }
            }
            return $this->transactionError($e);
        }
    }

    private function transactionError(\Throwable $e): bool
    {
        if ($e instanceof Exception && !$e instanceof \PDOException && !$e instanceof \think\db\exception\DbException) {
            $this->setError($e->getMessage());
        } else {
            \think\facade\Log::error('会员事务失败：' . get_class($e));
            $this->setError('Operation failed');
        }
        return false;
    }

    /**
     * 检测是否是否有对应权限
     * @param string $path   控制器/方法
     * @param string $module 模块 默认为当前模块
     * @return boolean
     */
    public function check($path = null, $module = null)
    {
        if (!$this->_logined) {
            return false;
        }

        $ruleList = $this->getRuleList();
        $rules = [];
        foreach ($ruleList as $k => $v) {
            //规则名转小写参与比较，与请求路径的大小写处理保持一致，避免仅大小写不同的规则名误拒
            $rules[] = strtolower($v['name']);
        }
        $url = ($module ?: app()->http->getName()) . '/' . (is_null($path) ? $this->getRequestUri() : $path);
        $url = strtolower(str_replace('.', '/', $url));
        return in_array($url, $rules, true);
    }

    /**
     * 判断是否登录
     * @return boolean
     */
    public function isLogin()
    {
        if ($this->_logined) {
            return true;
        }
        return false;
    }

    /**
     * 获取当前Token
     * @return string
     */
    public function getToken()
    {
        return $this->_token;
    }

    /**
     * 获取会员基本信息
     */
    public function getUserinfo()
    {
        $data = $this->_user->toArray();
        $allowFields = $this->getAllowFields();
        $userinfo = array_intersect_key($data, array_flip($allowFields));
        $tokenInfo = Token::get($this->_token) ?: [];
        $userinfo = array_merge($userinfo, $tokenInfo);
        return $userinfo;
    }

    /**
     * 获取会员组别规则列表
     * @return array|bool|\PDOStatement|string|\think\Collection
     */
    public function getRuleList()
    {
        if (!$this->_logined || !$this->_user) {
            return [];
        }
        // group 获取器会缓存首次读取的模型，同一请求内再次鉴权也要核对最新状态。
        $group = UserGroup::where('id', $this->_user->group_id)->where('status', 'normal')->find();
        if (!$group) {
            return [];
        }
        $rules = explode(',', $group->rules);
        return UserRule::where('status', 'normal')->where('id', 'in', $rules)->field('id,pid,name,title,ismenu')->select();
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

    /**
     * 获取允许输出的字段
     * @return array
     */
    public function getAllowFields()
    {
        return $this->allowFields;
    }

    /**
     * 设置允许输出的字段
     * @param array $fields
     */
    public function setAllowFields($fields)
    {
        $this->allowFields = $fields;
    }

    /**
     * 删除一个指定会员
     * @param int $user_id 会员ID
     * @return boolean
     */
    public function delete($user_id)
    {
        try {
            return Db::transaction(function () use ($user_id) {
                $user = User::where('id', $user_id)->lock(true)->find();
                if (!$user) {
                    return false;
                }
                if (!$user->delete() || !Token::clear($user_id)) {
                    throw new \RuntimeException('会员删除失败');
                }
                Event::trigger('user_delete_successed', $user);
                return true;
            });
        } catch (\Throwable $e) {
            return $this->transactionError($e);
        }
    }

    /**
     * 生成旧版密码摘要，保留插件兼容接口
     * @param string $password 密码
     * @param string $salt     密码盐
     * @return string
     */
    public function getEncryptPassword($password, $salt = '')
    {
        return md5(md5($password) . $salt);
    }

    /**
     * 检测当前控制器和方法是否匹配传递的数组
     *
     * @param array $arr 需要验证权限的数组
     * @return boolean
     */
    public function match($arr = [])
    {
        $arr = is_array($arr) ? $arr : explode(',', $arr);
        if (!$arr) {
            return false;
        }

        $action = strtolower(request()->action());
        // 使用循环早停，避免对全数组做 strtolower 映射
        foreach ($arr as $item) {
            $item = strtolower($item);
            if ($item === '*' || $item === $action) {
                return true;
            }
        }

        return false;
    }

    /**
     * 设置会话有效时间
     * @param int $keeptime 默认为永久
     */
    public function keeptime($keeptime = 0)
    {
        $this->keeptime = max(0, (int)$keeptime);
        return $this;
    }

    /**
     * 获取Token有效时长
     */
    protected function getKeepTime(): int
    {
        if ($this->keeptime !== null) {
            return (int)$this->keeptime;
        }

        return max(0, (int)Config::get('token.expire', 2592000));
    }

    /**
     * 生成并写入新 Token
     * 唯一约束/原子写入拒绝冲突时以新随机标识有限重试；
     * 其余失败按原机制向上抛出，不把数据库故障伪装为随机碰撞
     * @param int $user_id 会员ID
     * @return string
     * @throws Exception 签发失败（含重试耗尽）
     */
    protected function issueToken($user_id): string
    {
        $attempts = 0;
        while (++$attempts <= 3) {
            $token = Random::uuid();
            try {
                if (Token::set($token, $user_id, $this->getKeepTime())) {
                    return $token;
                }
            } catch (Exception $e) {
                //仅可识别的唯一约束冲突才重试
                if (!$this->isTokenDuplicateError($e)) {
                    throw $e;
                }
            }
        }
        throw new Exception('Token issuance failed');
    }

    /**
     * 判断异常是否为 Token 唯一约束冲突
     * @param Exception $e
     * @return bool
     */
    protected function isTokenDuplicateError(Exception $e): bool
    {
        //SQLSTATE 23000 还包含外键等约束错误，不能仅凭状态码或消息中的数字判作令牌碰撞
        return strpos($e->getMessage(), 'Duplicate entry') !== false;
    }

    /**
     * 渲染用户数据
     * @param array  $datalist  二维数组
     * @param mixed  $fields    加载的字段列表
     * @param string $fieldkey  渲染的字段
     * @param string $renderkey 结果字段
     * @return array
     */
    public function render(&$datalist, $fields = [], $fieldkey = 'user_id', $renderkey = 'userinfo')
    {
        $fields = !$fields
            ? ['id', 'nickname', 'level', 'avatar']
            : (is_array($fields) ? $fields : explode(',', $fields));

        // 收集所有用户ID
        $ids = [];
        foreach ($datalist as $v) {
            if (!empty($v[$fieldkey])) {
                $ids[] = $v[$fieldkey];
            }
        }

        $userMap = [];
        if ($ids) {
            if (!in_array('id', $fields, true)) {
                $fields[] = 'id';
            }
            $uniqueIds = array_unique($ids);
            $users = User::where('id', 'in', $uniqueIds)->column($fields);
            foreach ($users as $user) {
                $userMap[$user['id']] = $user;
            }
        }

        // 渲染到每条数据
        foreach ($datalist as &$v) {
            $v[$renderkey] = $userMap[$v[$fieldkey]] ?? null;
        }
        unset($v);
        return $datalist;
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
