<?php

namespace app\common\library;

use think\facade\Db;
use think\facade\Event;
use util\Random;

/**
 * 邮箱验证码类
 */
class Ems
{

    /**
     * 验证码有效时长
     * @var int
     */
    protected static $expire = 120;

    /**
     * 最大允许检测的次数
     * @var int
     */
    protected static $maxCheckNums = 10;

    /**
     * 全局过期清理单批删除上限
     * @var int
     */
    protected static $purgeBatchSize = 100;

    /**
     * 单次发送最多执行的全局清理批次数
     * @var int
     */
    protected static $purgeMaxBatches = 5;

    /**
     * 获取最后一次邮箱发送的数据
     *
     * @param int    $email 邮箱
     * @param string $event 事件
     * @return  Ems|null
     */
    public static function get($email, $event = 'default')
    {
        $ems = \app\common\model\Ems::where(['email' => $email, 'event' => $event])
            ->order('id', 'DESC')
            ->find();
        Event::trigger('ems_get', $ems, true);
        return $ems ?: null;
    }

    /**
     * 发送验证码
     *
     * @param int    $email 邮箱
     * @param int    $code  验证码,为空时自动生成
     * @param string $event 事件
     * @return  boolean
     */
    public static function send($email, $code = null, $event = 'default')
    {
        $connection = Db::connect();
        $scope = $connection->getConfig('database') . ':' . $connection->getConfig('prefix');
        $locks = [];
        try {
            // 使用同一主库连接占用发送名额，跨进程保护 IP 配额和接收地址的发送间隔。
            foreach ([request()->ip(), strtolower((string)$email) . ':' . $event] as $identity) {
                $key = 'rocket:ems:' . sha1($scope . ':' . $identity);
                $result = $connection->query('SELECT GET_LOCK(?, 5) AS acquired', [$key], true);
                if ((int)($result[0]['acquired'] ?? 0) !== 1) {
                    return false;
                }
                $locks[] = $key;
            }
            // 发送前跨收件人全局分批清理过期记录，避免消费后不再发送的收件人记录永久残留
            self::purgeExpired($connection, $scope);
            $last = self::get($email, $event);
            if (($last && time() - $last['createtime'] < 60)
                || \app\common\model\Ems::where('ip', request()->ip())->where('createtime', '>=', time() - 3600)->count() >= 5) {
                return false;
            }
            $code = is_null($code) ? Random::numeric((int)config('rocket.ems_captcha_length') ?: 6) : $code;
            $time = time();
            $ip = request()->ip();
            $ems = \app\common\model\Ems::create(['event' => $event, 'email' => $email, 'code' => $code, 'ip' => $ip, 'createtime' => $time]);
        } finally {
            foreach (array_reverse($locks) as $key) {
                $connection->query('SELECT RELEASE_LOCK(?)', [$key], true);
            }
        }
        if (!Event::hasListener('ems_send')) {
            //采用框架默认的邮件推送
            Event::listen('ems_send', function ($params) {
                $obj = new Email();
                $result = $obj
                    ->to($params->email)
                    ->subject(__('Please check your verification code'))
                    ->message(__('Your verification code is: %s, valid for %d minutes.', $params->code, ceil(self::$expire / 60)))
                    ->send();
                return $result;
            });
        }
        $sent = false;
        try {
            $sent = (bool)Event::trigger('ems_send', $ems, true);
            return $sent;
        } finally {
            // 监听器抛出异常时同样撤销本次记录，异常仍交由上层处理。
            if (!$sent) {
                $ems->delete();
            }
        }
    }

    /**
     * 发送通知
     *
     * @param mixed  $email    邮箱,多个以,分隔
     * @param string $msg      消息内容
     * @param string $template 消息模板
     * @return  boolean
     */
    public static function notice($email, $msg = '', $template = null)
    {
        $params = [
            'email'    => $email,
            'msg'      => $msg,
            'template' => $template
        ];
        if (!Event::hasListener('ems_notice')) {
            //采用框架默认的邮件推送
            Event::listen('ems_notice', function ($params) {
                $subject = '你收到一封新的邮件！';
                $content = $params['msg'];
                $email = new Email();
                $result = $email->to($params['email'])
                    ->subject($subject)
                    ->message($content)
                    ->send();
                return $result;
            });
        }
        $result = Event::trigger('ems_notice', $params, true);
        return (bool)$result;
    }

    /**
     * 计算过期记录清理边界：同时覆盖每小时配额窗口与验证码有效期，保留边界及之后的记录
     *
     * @return int
     */
    protected static function purgeBoundary()
    {
        return time() - max(3600, (int)self::$expire);
    }

    /**
     * 跨收件人全局有界分批清理过期验证码记录
     *
     * @param   \think\db\ConnectionInterface $connection 当前数据库连接
     * @param   string $scope 当前数据库与表前缀作用域
     * @return  void
     */
    protected static function purgeExpired($connection, $scope)
    {
        $lockKey = 'rocket:ems:purge:' . sha1($scope);
        try {
            $result = $connection->query('SELECT GET_LOCK(?, 0) AS acquired', [$lockKey], true);
        } catch (\Throwable $e) {
            return;
        }
        if ((int)($result[0]['acquired'] ?? 0) !== 1) {
            return;
        }
        try {
            $boundary = self::purgeBoundary();
            $batchSize = max(1, (int)self::$purgeBatchSize);
            $maxBatches = max(1, (int)self::$purgeMaxBatches);
            for ($batch = 0; $batch < $maxBatches; $batch++) {
                $deleted = \app\common\model\Ems::where('createtime', '<', $boundary)
                    ->limit($batchSize)
                    ->delete();
                if ((int)$deleted < $batchSize) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            // 过期清理为发送前的最佳努力操作，失败不阻断本次验证码发送
        } finally {
            try {
                $connection->query('SELECT RELEASE_LOCK(?)', [$lockKey], true);
            } catch (\Throwable $e) {
            }
        }
    }

    /**
     * 校验验证码
     *
     * @param int     $email 邮箱
     * @param int     $code  验证码
     * @param string  $event 事件
     * @param boolean $flush 校验成功是否消费作废验证码
     * @return  boolean
     */
    public static function check($email, $code, $event = 'default', $flush = false)
    {
        //严格校验输入类型，拒绝数组等非法输入与空码
        if (!is_string($email) && !is_numeric($email)) {
            return false;
        }
        if (!is_string($code) && !is_numeric($code)) {
            return false;
        }
        $email = (string)$email;
        $code = (string)$code;
        if ($email === '' || $code === '') {
            return false;
        }
        $expireTime = time() - self::$expire;
        //事务加行锁，避免同一验证码被并发重复校验
        Db::startTrans();
        try {
            $ems = \app\common\model\Ems::where(['email' => $email, 'event' => $event])
                ->order('id', 'DESC')
                ->lock(true)
                ->find();
            if (!$ems) {
                Db::rollback();
                return false;
            }
            //过期则作废该邮箱的验证码
            if ($ems['createtime'] <= $expireTime) {
                self::flush($email, $event);
                Db::commit();
                return false;
            }
            if ($ems['times'] >= self::$maxCheckNums) {
                Db::rollback();
                return false;
            }
            //无论校验成功与否均计数，避免并发绕过次数上限
            \app\common\model\Ems::where('id', $ems['id'])->inc('times')->update();
            if ($code !== (string)$ems['code']) {
                Db::commit();
                return false;
            }
            if ($flush) {
                //校验成功即在锁定记录上原子消费，仅作废明文码，保留行以维持发送间隔与每小时IP配额
                self::consume($ems);
                //对齐历史行为：消费成功后触发一次无参数作废事件，监听异常随事务回滚，不按接收方重复作废误伤新码
                Event::trigger('ems_flush');
            }
            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            return false;
        }
        Event::trigger('ems_check', $ems, true);
        return true;
    }

    /**
     * 消费已通过校验的锁定记录：原子覆盖明文码使其不可重用，保留行以维持发送间隔与每小时IP配额
     *
     * @param \app\common\model\Ems $ems 已加行锁且验证通过的记录
     * @return  void
     */
    protected static function consume($ems)
    {
        // 作废时同时耗尽校验次数，随机替换值本身也不能通过校验。
        $affected = \app\common\model\Ems::where(['id' => $ems['id'], 'code' => $ems['code']])
            ->update(['code' => self::consumedCode(), 'times' => self::$maxCheckNums]);
        if ($affected !== 1) {
            throw new \RuntimeException('验证码消费失败');
        }
    }

    /**
     * 生成作废标记：10位随机串与数字验证码不同长度且不可预测，防止旧码或标记被重放
     *
     * @return  string
     */
    protected static function consumedCode()
    {
        return Random::alnum(10);
    }

    /**
     * 作废指定邮箱验证码：最近一小时内的记录仅作废明文码以保留发送间隔与IP配额统计，更早的旧记录直接清理
     *
     * @param int    $email 邮箱
     * @param string $event 事件
     * @return  boolean
     */
    public static function flush($email, $event = 'default')
    {
        $connection = Db::connect();
        $scope = $connection->getConfig('database') . ':' . $connection->getConfig('prefix');
        // 作废时跨收件人全局清理过期记录，避免其他不再发送的收件人残留
        self::purgeExpired($connection, $scope);
        //单次清理统一时间边界，同时覆盖配额窗口与验证码有效期，避免两次取时跨越秒界误删临界记录
        $boundary = self::purgeBoundary();
        \app\common\model\Ems::where(['email' => $email, 'event' => $event])
            ->where('createtime', '>=', $boundary)
            ->update(['code' => self::consumedCode(), 'times' => self::$maxCheckNums]);
        \app\common\model\Ems::where(['email' => $email, 'event' => $event])
            ->where('createtime', '<', $boundary)
            ->delete();
        Event::trigger('ems_flush');
        return true;
    }
}
