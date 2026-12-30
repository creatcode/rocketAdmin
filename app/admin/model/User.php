<?php

namespace app\admin\model;

use app\common\library\Token;
use app\common\model\MoneyLog;
use app\common\model\ScoreLog;
use app\common\model\User as UserModel;
use app\common\library\Password;

/**
 * 后台会员模型
 *
 * 共用 common 会员模型的表定义与获取器，仅保留后台写入钩子和列表追加字段。
 */
class User extends UserModel
{
    // 追加属性
    protected $append = [
        'prevtime_text',
        'logintime_text',
        'jointime_text',
    ];

    /**
     * 新增会员使用与登录校验一致的加盐密码格式。
     */
    public static function onBeforeInsert($row)
    {
        $row->password = Password::hash($row->password);
        $row->salt = '';
    }

    /** 会员表使用无符号 INT，拒绝隐式类型转换和溢出。 */
    public static function validMemberId($id): bool
    {
        return (is_int($id) || is_string($id)) && preg_match('/^[1-9][0-9]{0,9}$/D', (string)$id)
            && $id <= 4294967295 && (string)(int)$id === (string)$id;
    }

    /**
     * 更新会员时处理密码哈希与令牌撤销，清理失败则中止保存交由事务回滚。
     */
    public static function onBeforeUpdate($row)
    {
        $changed = $row->getChangedData();
        $origin = $row->getOrigin();

        // 令牌、余额及积分日志必须归属同一条已持久化的会员记录。
        $userId = $origin['id'] ?? null;
        if (array_intersect_key($changed, array_flip(['id', 'status', 'password', 'money', 'score']))) {
            $currentId = $row->id;
            if (!self::validMemberId($userId) || !self::validMemberId($currentId) || (string)$currentId !== (string)$userId) {
                throw new \RuntimeException('会员ID无效，无法清理令牌');
            }
        }

        $clearToken = false;
        //如果有修改密码
        if (isset($changed['password'])) {
            if ($changed['password']) {
                $row->password = Password::hash($changed['password']);
                $row->salt = '';
                $clearToken = true;
            } elseif (is_array($origin) && array_key_exists('password', $origin)) {
                // 恢复原密码值，避免空白密码写入并保持普通编辑不触发令牌清理。
                $row->password = $origin['password'];
            } else {
                unset($row->password);
            }
        }

        // 状态变化时撤销登录令牌，确保停用后重新启用时旧令牌不会恢复有效。
        if (array_key_exists('status', $changed)) {
            $clearToken = true;
        }

        if ($clearToken) {
            if (!Token::clear((int)$userId)) {
                throw new \RuntimeException('会员令牌清理失败');
            }
        }

        if (isset($changed['money'])) {
            MoneyLog::create([
                'user_id' => $row['id'],
                'money'   => $changed['money'] - $origin['money'],
                'before'  => $origin['money'],
                'after'   => $changed['money'],
                'memo'    => '管理员变更金额',
            ]);
        }
        if (isset($changed['score'])) {
            ScoreLog::create([
                'user_id' => $row['id'],
                'score'  => $changed['score'] - $origin['score'],
                'before' => $origin['score'],
                'after'  => $changed['score'],
                'memo'   => '管理员变更积分',
            ]);
        }
    }

    // 编辑表单保留存储原值，避免将默认头像数据写回数据库。
    public function getAvatarAttr($value, $data)
    {
        return $value;
    }

    public function group()
    {
        return $this->belongsTo(\app\common\model\UserGroup::class, 'group_id', 'id')->joinType('LEFT');
    }

    /**
     * 后台沿用原始字符串，避免共享获取器改变列表输出结构。
     */
    public function getVerificationAttr($value, $data)
    {
        return $value;
    }
}
