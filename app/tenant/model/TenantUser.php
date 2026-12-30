<?php

namespace app\tenant\model;

use app\tenant\library\traits\TenantQuery;

use app\tenant\library\AdminAuth;
use app\common\library\Token;
use app\common\model\MoneyLog;
use app\common\model\ScoreLog;
use app\common\library\Password;
use think\Model;
use util\Random;

class TenantUser extends Model
{
    use \app\common\model\traits\UserIdentity;

    use TenantQuery;

    // 表名
    protected $name = 'user';
    // 自动写入时间戳字段
    protected $autoWriteTimestamp = 'int';
    // 定义时间戳字段名
    protected $createTime = 'createtime';
    protected $updateTime = 'updatetime';

    // ORM 4 将 bigint 保留为字符串类型，自动时间字段需明确使用整数。
    protected $type = ['createtime' => 'integer', 'updatetime' => 'integer'];
    // 追加属性
    protected $append = [
        'prevtime_text',
        'logintime_text',
        'jointime_text',
    ];

    protected function base($query)
    {
        $auth = AdminAuth::instance();
        if ($auth->isLogin() && $auth->tableHasField($query->getTable(), 'shop_id')) {
            $query->where('shop_id', $auth->getShopId());
        }
    }

    public static function onBeforeInsert($row)
    {
        $auth = AdminAuth::instance();
        if ($auth->isLogin() && $auth->tableHasField($row->getTable(), 'shop_id') && !isset($row['shop_id'])) {
            $row['shop_id'] = $auth->getShopId();
        }
        if (isset($row['password']) && $row['password'] !== '') {
            $row['salt'] = '';
            $row['password'] = Password::hash($row['password']);
        }
        if (!isset($row['token']) || $row['token'] === '') {
            $row['token'] = Random::uuid();
        }
        if (!isset($row['jointime']) || !$row['jointime']) {
            $row['jointime'] = time();
        }
        if (!isset($row['joinip']) || $row['joinip'] === '') {
            $row['joinip'] = request()->ip();
        }
        if (!isset($row['status']) || $row['status'] === '') {
            $row['status'] = 'normal';
        }
    }

    public function getOriginData()
    {
        return $this->getOrigin();
    }

    public static function onBeforeUpdate($row)
    {
        $changed = $row->getChangedData();
        //如果有修改密码
        if (isset($changed['password'])) {
            if ($changed['password']) {
                $row->password = Password::hash($changed['password']);
                $row->salt = '';
                Token::clear($row->id);
            } else {
                unset($row->password);
            }
        }

        $changedata = $row->getChangedData();
        if (isset($changedata['money'])) {
            $origin = $row->getOrigin();
            MoneyLog::create([
                'user_id' => $row['id'], 'money' => $changedata['money'] - ($origin['money'] ?? 0),
                'before'  => $origin['money'] ?? 0, 'after' => $changedata['money'], 'memo' => '管理员变更金额',
            ]);
        }
        if (isset($changedata['score'])) {
            $origin = $row->getOrigin();
            ScoreLog::create(['user_id' => $row['id'], 'score' => $changedata['score'] - ($origin['score'] ?? 0), 'before' => $origin['score'] ?? 0, 'after' => $changedata['score'], 'memo' => '管理员变更积分']);
        }
    }

    public function getGenderList()
    {
        return ['1' => __('Male'), '0' => __('Female')];
    }

    public function getStatusList()
    {
        return ['normal' => __('Normal'), 'hidden' => __('Hidden')];
    }

    public function getPrevtimeTextAttr($value, $data)
    {
        $value = $value ? $value : ($data['prevtime'] ?? '');

        return is_numeric($value) ? date('Y-m-d H:i:s', $value) : $value;
    }

    public function getLogintimeTextAttr($value, $data)
    {
        $value = $value ? $value : ($data['logintime'] ?? '');

        return is_numeric($value) ? date('Y-m-d H:i:s', $value) : $value;
    }

    public function getJointimeTextAttr($value, $data)
    {
        $value = $value ? $value : ($data['jointime'] ?? '');

        return is_numeric($value) ? date('Y-m-d H:i:s', $value) : $value;
    }

    protected function setPrevtimeAttr($value)
    {
        return $value && !is_numeric($value) ? strtotime($value) : $value;
    }

    protected function setLogintimeAttr($value)
    {
        return $value && !is_numeric($value) ? strtotime($value) : $value;
    }

    protected function setJointimeAttr($value)
    {
        return $value && !is_numeric($value) ? strtotime($value) : $value;
    }

    public function group()
    {
        return $this->belongsTo(TenantUserGroup::class, 'group_id', 'id')->joinType('LEFT');
    }
}
