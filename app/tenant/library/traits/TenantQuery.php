<?php

namespace app\tenant\library\traits;

use think\db\BaseQuery as Query;

/**
 * 在 TP6 ORM 查询入口应用租户模型的归属条件。
 */
trait TenantQuery
{
    /**
     * 构建查询时调用模型的租户归属条件。
     *
     * @param array $scope 查询范围
     * @return Query
     */
    public function db($scope = []): Query
    {
        $query = parent::db($scope);
        if (method_exists($this, 'base')) {
            $this->base($query);
        }
        return $query;
    }
}
