<?php

namespace app\tenant\model;

use app\tenant\library\traits\TenantQuery;

use app\tenant\library\AdminAuth;
use think\Model;
use util\Tree;

class TenantUserRule extends Model
{
    use TenantQuery;


    // 表名
    protected $name = 'user_rule';
    // 自动写入时间戳字段
    protected $autoWriteTimestamp = 'int';
    // 定义时间戳字段名
    protected $createTime = 'createtime';
    protected $updateTime = 'updatetime';
    // 追加属性
    protected $append = [
        'status_text'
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
    }

    /** 新增规则未指定排序时使用主键，保留显式非零权重。 */
    public static function onAfterInsert(Model $row): void
    {
        if (empty($row['weigh'])) {
            $pk = $row->getPk();
            $id = $row->getData($pk);
            if (!$id || !static::where($pk, $id)->update(['weigh' => $id])) {
                throw new \think\Exception('会员规则排序保存失败');
            }
            $row->setAttr('weigh', $id);
        }
    }

    public function getTitleAttr($value, $data)
    {
        return __($value);
    }

    public function getStatusList()
    {
        return ['normal' => __('Normal'), 'hidden' => __('Hidden')];
    }

    public function getStatusTextAttr($value, $data)
    {
        $value = $value ? $value : $data['status'];
        $list = $this->getStatusList();
        return $list[$value] ?? '';
    }

    public static function getTreeList($selected = [])
    {
        $ruleList = collect(self::where('status', 'normal')->order('weigh desc,id desc')->select())->toArray();
        $nodeList = [];
        Tree::instance()->init($ruleList);
        $ruleList = Tree::instance()->getTreeList(Tree::instance()->getTreeArray(0), 'name');
        $hasChildrens = [];
        foreach ($ruleList as $k => $v) {
            if ($v['haschild'])
                $hasChildrens[] = $v['id'];
        }
        foreach ($ruleList as $k => $v) {
            $state = array('selected' => in_array($v['id'], $selected) && !in_array($v['id'], $hasChildrens));
            $nodeList[] = array('id' => $v['id'], 'parent' => $v['pid'] ? $v['pid'] : '#', 'text' => __($v['title']), 'type' => 'menu', 'state' => $state);
        }
        return $nodeList;
    }
}
