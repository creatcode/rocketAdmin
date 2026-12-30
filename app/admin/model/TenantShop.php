<?php

namespace app\admin\model;

use think\Exception;
use think\facade\Db;
use think\Model;

/**
 * 租户店铺及套餐状态模型。
 */
class TenantShop extends Model
{
    protected $name = 'tenant_shop';

    // 两版安装库的 package_expiretime 均为有符号 INT。
    private const MAX_EXPIRY = 2147483647;

    // 启用自动写入时间戳字段
    protected $autoWriteTimestamp = 'int';
    // 定义时间戳字段名
    protected $createTime = 'create_time';
    protected $updateTime = 'update_time';

    /**
     * 获取租户审核状态选项。
     *
     * @return array
     */
    public function getStatusList()
    {
        return [
            1 => __('Pending'),
            2 => __('Approved'),
            3 => __('Rejected'),
        ];
    }

    public static function getServiceActionList(): array
    {
        return ['renew' => '续期', 'package' => '变更套餐', 'suspend' => '停用服务', 'resume' => '恢复服务'];
    }

    /**
     * 表单保存前比对服务快照，拒绝重复提交和覆盖他人的服务调整。
     */
    public static function getServiceSignature(array $shop): string
    {
        return hash('sha256', implode('|', [
            $shop['id'], $shop['package_id'], $shop['package_expiretime'],
            $shop['service_status'] ?? 'normal', $shop['service_version'] ?? 0,
        ]));
    }

    /**
     * 平台独立审核：仅待审核店铺可转为通过或拒绝，拒绝必须填写原因。
     *
     * @param int $shopId 店铺ID
     * @param mixed $status 目标状态 2通过 3拒绝
     * @param mixed $reason 审核原因
     * @param int $adminId 平台审核人ID
     * @return void
     */
    public static function reviewExam(int $shopId, $status, $reason, int $adminId): void
    {
        if (!is_scalar($status) || !preg_match('/^[23]$/D', (string)$status)) {
            throw new Exception('审核状态只能为通过或拒绝');
        }
        if (!is_scalar($reason) && $reason !== null) {
            throw new Exception('审核原因格式无效');
        }
        $status = (int)$status;
        $reason = trim((string)$reason);
        if ($status === 3 && $reason === '') {
            throw new Exception('拒绝时必须填写审核原因');
        }
        if (mb_strlen($reason) > 200) {
            throw new Exception('审核原因不能超过200个字符');
        }
        if ($adminId <= 0) {
            throw new Exception('审核人无效');
        }
        Db::transaction(function () use ($shopId, $status, $reason, $adminId) {
            $shop = self::where('id', $shopId)->where('status', 1)->lock(true)->find();
            if (!$shop) {
                $exists = self::where('id', $shopId)->find();
                throw new Exception($exists ? '当前租户不是待审核状态，不能重复审核' : '租户不存在');
            }
            $changes = [
                'status' => $status,
                'reason' => $reason,
                'exam_time' => time(),
                'exam_id' => $adminId,
            ];
            if ($shop->save($changes) === false) {
                throw new Exception('租户审核保存失败');
            }
        });
    }

    /**
     * 仅接收服务操作字段；状态、套餐和变更记录在同一事务内保存。
     */
    public static function operateService(int $shopId, string $action, array $params, int $adminId, string $adminName): void
    {
        if (!is_string($params['remark'] ?? null) || trim($params['remark']) === '' || !is_string($params['signature'] ?? null)) {
            throw new Exception('请填写有效的操作理由和状态快照');
        }
        $params['remark'] = trim($params['remark']);
        validate([
            'action' => 'require|in:renew,package,suspend,resume',
            'remark|操作理由' => 'require|max:255',
            'signature' => 'require|regex:/^[a-f0-9]{64}$/',
        ])->failException()->check(['action' => $action] + $params);
        if ($adminId <= 0) {
            throw new Exception('操作人无效');
        }
        Db::transaction(function () use ($shopId, $action, $params, $adminId, $adminName) {
            $shop = self::where('id', $shopId)->lock(true)->find();
            if (!$shop) {
                throw new Exception('租户不存在');
            }
            $before = array_intersect_key($shop->getData(), array_flip(['id', 'package_id', 'package_expiretime', 'service_status', 'service_reason', 'service_version']));
            if (!hash_equals(self::getServiceSignature($before), (string)$params['signature'])) {
                throw new Exception('租户服务状态已变化，请刷新后重新操作');
            }
            $before['package_name'] = TenantPackage::where('id', $shop['package_id'])->value('name') ?: '未配置';
            $changes = [];
            if ($action === 'suspend') {
                if ($shop['service_status'] === 'suspended') {
                    throw new Exception('租户服务已经停用');
                }
                $changes = ['service_status' => 'suspended', 'service_reason' => $params['remark'], 'service_version' => $shop['service_version'] + 1];
            } elseif ($action === 'resume') {
                if ($shop['service_status'] !== 'suspended') {
                    throw new Exception('租户服务没有停用');
                }
                $changes = ['service_status' => 'normal', 'service_reason' => ''];
            } elseif ($action === 'renew') {
                validate(['days|续期天数' => 'require|integer|between:1,36500'])->failException()->check($params);
                $package = TenantPackage::where('id', $shop['package_id'])->where('status', 'normal')->lock(true)->find();
                if (!$package || $package['billing_cycle'] === 'permanent') {
                    throw new Exception('请选择可续期的有效期限套餐，永久套餐无需续期');
                }
                $changes['package_expiretime'] = strtotime('+' . $params['days'] . ' days', max(time(), (int)$shop['package_expiretime']));
            } else {
                validate(['package_id|租户套餐' => 'require|integer|gt:0'])->failException()->check($params);
                $package = TenantPackage::where('id', $params['package_id'])->where('status', 'normal')->lock(true)->find();
                if (!$package || $package['id'] == $shop['package_id']) {
                    throw new Exception('请选择不同的可用套餐');
                }
                if (isset($params['expiretime']) && !is_scalar($params['expiretime'])) {
                    throw new Exception('新到期时间无效');
                }
                $expiretime = $package['billing_cycle'] === 'permanent' ? 0 : $shop->setPackageExpiretimeAttr($params['expiretime'] ?? 0);
                if ($package['billing_cycle'] !== 'permanent' && $expiretime <= time()) {
                    throw new Exception('请明确选择变更后的有效到期时间');
                }
                $changes = ['package_id' => $package['id'], 'package_expiretime' => $expiretime];
            }
            $expiry = $changes['package_expiretime'] ?? 0;
            if ($expiry === false || $expiry < 0 || $expiry > self::MAX_EXPIRY) {
                throw new Exception('到期时间超出数据库支持范围');
            }
            if (!$shop->save($changes)) {
                throw new Exception('租户服务更新失败');
            }
            $after = array_intersect_key($shop->getData(), $before);
            $after['package_name'] = TenantPackage::where('id', $shop['package_id'])->value('name') ?: '未配置';
            if (!Db::name('tenant_service_log')->insert([
                'shop_id' => $shopId, 'action' => $action, 'admin_id' => $adminId,
                'admin_name' => $adminName, 'remark' => $params['remark'],
                'before_state' => json_encode($before, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'after_state' => json_encode($after, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'createtime' => time(),
            ])) {
                throw new Exception('租户服务变更记录保存失败');
            }
        });
    }

    /**
     * 写入前校验租户资料、类别及套餐关联。
     *
     * @param Model $row 待写入的租户
     * @return void
     */
    protected static function onBeforeWrite($row)
    {
        if (array_key_exists('package_expiretime', $row->getData())) {
            $row['package_expiretime'] = $row->setPackageExpiretimeAttr($row->getData('package_expiretime'));
        }
        validate([
            'tenant_no|租户编号' => 'require|max:50|unique:tenant_shop,tenant_no,' . ($row['id'] ?? 0),
            'name|租户名称' => 'require|max:100',
            'cate_id|租户类别' => 'integer|egt:0',
            'status|审核状态' => 'require|in:1,2,3',
            'contact_name|联系人' => 'max:50',
            'contact_mobile|联系电话' => 'max:30',
            'address|地址' => 'max:200',
            'reason|审核原因' => 'max:200',
            'service_status|服务状态' => 'in:normal,suspended',
            'service_reason|停用原因' => 'max:255',
            'package_id|租户套餐' => 'integer|egt:0',
            'package_expiretime|套餐到期时间' => 'integer|egt:0',
        ])->failException()->check($row->getData());
        $changed = $row->getChangedData();
        if (!empty($row['cate_id']) && array_key_exists('cate_id', $changed)
            && !TenantCategory::where('id', $row['cate_id'])->where('status', 'normal')->lock(true)->find()) {
            throw new Exception('请选择可用的租户类别');
        }
        if (empty($row['package_id']) && !empty($row['cate_id'])) {
            $defaultPackageId = (int)TenantCategory::where('id', (int)$row['cate_id'])->lock(true)->value('default_package_id');
            if ($defaultPackageId > 0) {
                $row['package_id'] = $defaultPackageId;
            }
        }
        if (empty($row['package_id'])) {
            throw new Exception('请选择租户套餐');
        }
        $package = TenantPackage::where('id', $row['package_id'])->lock(true)->find();
        if (!$package) {
            throw new Exception('租户套餐不存在');
        }
        $packageChanged = !$row->isExists() || array_key_exists('package_id', $changed);
        // 停用套餐允许保留历史关联，新增或换套餐时必须选择可用套餐。
        if ($packageChanged && $package['status'] !== 'normal') {
            throw new Exception('请选择可用的租户套餐');
        }
        if ($packageChanged) {
            $row['package_starttime'] = time();
        }
        if (empty($row['package_expiretime']) && ($packageChanged || array_key_exists('package_expiretime', $changed))) {
            $expiry = $package['billing_cycle'] === 'permanent'
                ? 0 : strtotime('+' . $package['duration_days'] . ' days');
            if ($expiry === false || $expiry < 0 || $expiry > self::MAX_EXPIRY) {
                throw new Exception('到期时间超出数据库支持范围');
            }
            $row['package_expiretime'] = $expiry;
        }
    }

    /**
     * 审核状态变化后失效租户账号的登录凭据。
     *
     * @param Model $row 已写入的租户
     * @return void
     */
    protected static function onAfterWrite($row)
    {
        $changed = $row->getChangedData();
        // 同时失效持久登录凭据，避免恢复服务后旧 Cookie 自动重新登录。
        if ((array_key_exists('status', $changed) && !in_array($row['status'], [2, '2', 'approved', 'normal'], true))
            || (array_key_exists('service_status', $changed) && $row['service_status'] === 'suspended')) {
            Db::name('tenant')->where('shop_id', (int)$row['id'])->update(['token' => '']);
        }
    }

    /**
     * 将套餐到期时间转换为时间戳，空值表示长期有效。
     *
     * @param mixed $value 时间戳或日期字符串
     * @return int
     */
    public function setPackageExpiretimeAttr($value)
    {
        if (in_array($value, [null, '', 0, '0'], true)) {
            return 0;
        }
        if (!is_int($value) && !is_string($value)) {
            throw new Exception('套餐到期时间无效');
        }
        if (is_numeric($value)) {
            if (!ctype_digit((string)$value) || (int)$value > self::MAX_EXPIRY) {
                throw new Exception('套餐到期时间无效');
            }
            return (int)$value;
        }

        $expiretime = strtotime((string)$value);
        if ($expiretime === false || $expiretime < 0 || $expiretime > self::MAX_EXPIRY) {
            throw new Exception('套餐到期时间无效');
        }
        return $expiretime;
    }
}
