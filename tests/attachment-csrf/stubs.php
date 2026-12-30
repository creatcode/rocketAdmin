<?php

/**
 * 附件 CSRF 隔离测试替身：内存记录模型、事件与权限调用，不访问真实数据库、不执行真实删除或文件操作。
 */

namespace {
    class AttachmentTestState
    {
        public static $records = [];
        public static $nextId = 1;
        public static $updates = [];
        public static $deletes = [];
        public static $events = [];
        public static $listeners = [];
        public static $checks = [];
        public static $currentShopId = 0;

        public static function reset()
        {
            self::$records = [];
            self::$nextId = 1;
            self::$updates = [];
            self::$deletes = [];
            self::$events = [];
            self::$listeners = [];
            self::$checks = [];
            self::$currentShopId = 0;
        }

        public static function seed(array $row)
        {
            if (!isset($row['id'])) {
                $row['id'] = self::$nextId++;
            }
            $id = (int)$row['id'];
            if ($id >= self::$nextId) {
                self::$nextId = $id + 1;
            }
            $row += [
                'shop_id' => 1,
                'url' => '/uploads/test-' . $id . '.jpg',
                'storage' => 'oss',
                'category' => '',
            ];
            self::$records[$id] = $row;
            return $id;
        }
    }

    class AttachmentTestRow implements \ArrayAccess, \JsonSerializable
    {
        public $data;

        public function __construct(array $data)
        {
            $this->data = $data;
        }

        public function offsetExists($offset)
        {
            return array_key_exists($offset, $this->data);
        }

        public function offsetGet($offset)
        {
            return $this->data[$offset] ?? null;
        }

        public function offsetSet($offset, $value)
        {
            $this->data[$offset] = $value;
        }

        public function offsetUnset($offset)
        {
            unset($this->data[$offset]);
        }

        public function jsonSerialize()
        {
            return $this->data;
        }

        public function delete()
        {
            $id = (int)($this->data['id'] ?? 0);
            \AttachmentTestState::$deletes[] = $id;
            unset(\AttachmentTestState::$records[$id]);
            return 1;
        }
    }

    class AttachmentTestQuery
    {
        public $wheres = [];
        public $shopId = null;

        public function __construct($shopId = null)
        {
            $this->shopId = $shopId;
        }

        public function where(...$args)
        {
            if (count($args) === 1) {
                $arg = $args[0];
                if (is_array($arg)) {
                    foreach ($arg as $cond) {
                        if (is_array($cond) && count($cond) >= 2) {
                            $this->addWhere($cond[0], isset($cond[1]) ? $cond[1] : '=', isset($cond[2]) ? $cond[2] : null);
                        }
                    }
                }
                // 列表查询使用的闭包条件在替身中忽略。
                return $this;
            }
            $field = $args[0];
            if (count($args) === 2) {
                return $this->addWhere($field, '=', $args[1]);
            }
            return $this->addWhere($field, $args[1], $args[2]);
        }

        public function addWhere($field, $op, $value)
        {
            $this->wheres[] = [$field, $op, $value];
            return $this;
        }

        public function whereIn($field, $values)
        {
            return $this->addWhere($field, 'in', $values);
        }

        public function alias($alias = [])
        {
            return $this;
        }

        public function order($field = null, $dir = null)
        {
            return $this;
        }

        public function limit($offset = null, $length = null)
        {
            return $this;
        }

        public function field($field = null)
        {
            return $this;
        }

        protected function matchedRows()
        {
            $rows = [];
            foreach (\AttachmentTestState::$records as $row) {
                if ($this->matches($row)) {
                    $rows[] = $row;
                }
            }
            return $rows;
        }

        protected function matches(array $row)
        {
            if ($this->shopId !== null && (int)($row['shop_id'] ?? 0) !== (int)$this->shopId) {
                return false;
            }
            foreach ($this->wheres as $where) {
                list($field, $op, $value) = $where;
                $actual = $row[$field] ?? null;
                $op = strtolower((string)$op);
                if ($op === '=') {
                    if ((string)$actual !== (string)$value) {
                        return false;
                    }
                } elseif ($op === '<>' || $op === '!=') {
                    if ((string)$actual === (string)$value) {
                        return false;
                    }
                } elseif ($op === 'in') {
                    $values = is_array($value) ? $value : explode(',', (string)$value);
                    $values = array_map('strval', $values);
                    if (!in_array((string)$actual, $values, true)) {
                        return false;
                    }
                }
            }
            return true;
        }

        public function find()
        {
            $rows = $this->matchedRows();
            return $rows ? new \AttachmentTestRow($rows[0]) : null;
        }

        public function select()
        {
            $rows = [];
            foreach ($this->matchedRows() as $row) {
                $rows[] = new \AttachmentTestRow($row);
            }
            return $rows;
        }

        public function count()
        {
            return count($this->matchedRows());
        }

        public function column($field)
        {
            $values = [];
            foreach ($this->matchedRows() as $row) {
                $values[] = $row[$field] ?? null;
            }
            return $values;
        }

        public function update($data)
        {
            $ids = [];
            foreach ($this->matchedRows() as $row) {
                $id = (int)$row['id'];
                $ids[] = $id;
                foreach ($data as $key => $value) {
                    \AttachmentTestState::$records[$id][$key] = $value;
                }
            }
            \AttachmentTestState::$updates[] = ['ids' => $ids, 'data' => $data];
            return count($ids);
        }
    }

    class AttachmentTestEvent extends \think\Event
    {
        public function __construct(\think\App $app)
        {
            parent::__construct($app);
        }

        public function listen($event, $listener, $first = false)
        {
            \AttachmentTestState::$listeners[] = $event;
            return $this;
        }

        public function trigger($event, $params = null, $once = false)
        {
            \AttachmentTestState::$events[] = ['event' => $event, 'params' => $params];
            return null;
        }

        public function hasListener(string $event): bool
        {
            return in_array($event, \AttachmentTestState::$listeners, true);
        }
    }
}

namespace app\common\model {
    class Attachment
    {
        public static function where(...$args)
        {
            $query = new \AttachmentTestQuery(null);
            return $query->where(...$args);
        }

        public static function getCategoryList()
        {
            return ['image' => 'Image', 'file' => 'File', 'unclassed' => 'Unclassed'];
        }

        public static function getMimetypeList()
        {
            return ['image/*' => 'Image'];
        }

        public static function getPk()
        {
            return 'id';
        }

        public static function alias($alias = [])
        {
            return null;
        }
    }
}

namespace app\tenant\model {
    class TenantAttachment extends \app\common\model\Attachment
    {
        public static function where(...$args)
        {
            $query = new \AttachmentTestQuery((int)\AttachmentTestState::$currentShopId);
            return $query->where(...$args);
        }
    }
}

namespace app\common\controller {
    class Backend extends BackendBase
    {
        protected $auth = null;
        protected $model = null;
    }

    class TenantBackend extends BackendBase
    {
        protected $auth = null;
        protected $model = null;

        /**
         * 租户数据隔离替身：按当前登录店铺附加过滤条件。
         */
        protected function getDataLimitWhere()
        {
            $shopId = $this->auth && method_exists($this->auth, 'getShopId') ? $this->auth->getShopId() : 0;
            return [['shop_id', '=', $shopId]];
        }
    }
}
