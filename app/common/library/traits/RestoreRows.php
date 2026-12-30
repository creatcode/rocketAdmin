<?php

namespace app\common\library\traits;

/** 平台和租户共用的回收站还原流程。 */
trait RestoreRows
{
    /** 批量还原仅接受显式 POST 动作，单条沿用永久删除的主键校验。 */
    protected function restoreRecycleRows($ids, bool $tenant): void
    {
        if (!$this->request->isPost() || $this->request->method(true) !== 'POST') {
            $this->error(__('Invalid parameters'));
        }
        $post = $this->request->post();
        $all = array_key_exists('restore_all', $post);
        $pk = $this->model->getPk();
        if (!is_string($pk) || $pk === '') {
            $this->error(__('Invalid parameters'));
        }
        $where = $this->getDataLimitWhere();
        // 无法确认店铺归属时，不得扩大到跨店铺还原。
        if ($tenant && (!$this->modelHasField('shop_id') || $this->auth->getShopId() <= 0)) {
            $this->error(__('You have no permission'));
        }
        if ($tenant) {
            $where[] = ['shop_id', '=', $this->auth->getShopId()];
        }
        if ($all) {
            if ($post['restore_all'] !== '1' || $ids !== null || array_key_exists('ids', $post)
                || $this->request->get('ids') !== null
                || strtolower((string)$this->request->header('x-requested-with')) !== 'xmlhttprequest') {
                $this->error(__('Invalid parameters'));
            }
            if (!$this->auth->isLogin() || !$this->auth->check($this->request->controllerPath . '/restore')) {
                $this->error(__('You have no permission'));
            }
        } else {
            $normalized = $this->normalizeDestroyIds($ids ?? ($post['ids'] ?? ''), $pk);
        }
        $connection = $this->model->db()->getConnection();
        $connection->startTrans();
        try {
            $query = $this->model->onlyTrashed()->where($where)->lock(true);
            if (!$all) {
                if ($normalized['stringBind']) {
                    $query->whereFieldRaw('`' . str_replace('`', '``', $normalized['pkName']) . '`', 'IN', $normalized['ids']);
                } else {
                    $query->where($pk, 'in', $normalized['ids']);
                }
            }
            $count = 0;
            foreach ($query->select() as $row) {
                if (!$row->restore()) {
                    throw new \think\Exception(__('Operation failed'));
                }
                ++$count;
            }
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollback();
            $this->error($e->getMessage());
        }
        if (!$count) {
            $this->error(__('No rows were updated'));
        }
        $this->success();
    }
}
