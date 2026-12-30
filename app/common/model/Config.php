<?php

namespace app\common\model;

use app\admin\library\AdminAuth;
use think\Model;

/**
 * 配置模型
 */
class Config extends Model
{

    // 表名,不含前缀
    protected $name = 'config';
    // 自动写入时间戳字段
    protected $autoWriteTimestamp = false;
    // 定义时间戳字段名
    protected $createTime = false;
    protected $updateTime = false;
    // 追加属性
    protected $append = [
        'extend_html'
    ];
    protected $type = [
        'setting' => 'json',
    ];

    /**
     * 读取配置类型
     * @return array
     */
    public static function getTypeList()
    {
        $typeList = [
            'string'        => __('String'),
            'password'      => __('Password'),
            'text'          => __('Text'),
            'editor'        => __('Editor'),
            'number'        => __('Number'),
            'date'          => __('Date'),
            'time'          => __('Time'),
            'datetime'      => __('Datetime'),
            'datetimerange' => __('Datetimerange'),
            'select'        => __('Select'),
            'selects'       => __('Selects'),
            'image'         => __('Image'),
            'images'        => __('Images'),
            'file'          => __('File'),
            'files'         => __('Files'),
            'switch'        => __('Switch'),
            'checkbox'      => __('Checkbox'),
            'radio'         => __('Radio'),
            'city'          => __('City'),
            'selectpage'    => __('Selectpage'),
            'selectpages'   => __('Selectpages'),
            'array'         => __('Array'),
            'custom'        => __('Custom'),
        ];
        return $typeList;
    }

    public static function getRegexList()
    {
        $regexList = [
            'required' => '必选',
            'digits'   => '数字',
            'letters'  => '字母',
            'date'     => '日期',
            'time'     => '时间',
            'email'    => '邮箱',
            'url'      => '网址',
            'qq'       => 'QQ号',
            'IDcard'   => '身份证',
            'tel'      => '座机电话',
            'mobile'   => '手机号',
            'zipcode'  => '邮编',
            'chinese'  => '中文',
            'username' => '用户名',
            'password' => '密码'
        ];
        return $regexList;
    }

    public function getExtendHtmlAttr($value, $data)
    {
        $result = preg_replace_callback("/\{([a-zA-Z]+)\}/", function ($matches) use ($data) {
            if (isset($data[$matches[1]])) {
                return $data[$matches[1]];
            }
        }, $data['extend']);
        return $result;
    }

    /**
     * 读取分类分组列表
     * @return array
     */
    public static function getGroupList()
    {
        $groupList = config('site.configgroup') ?: [];
        foreach ($groupList as $k => &$v) {
            $v = __($v);
        }
        unset($v); // 解除引用，防止后续意外修改
        return $groupList;
    }

    public static function getArrayData($data)
    {
        if (!isset($data['value'])) {
            $result = [];
            foreach ($data as $index => $datum) {
                $result['field'][$index] = $datum['key'];
                $result['value'][$index] = $datum['value'];
            }
            $data = $result;
        }
        $fieldarr = $valuearr = [];
        $field = $data['field'] ?? ($data['key'] ?? []);
        $value = $data['value'] ?? [];
        foreach ($field as $m => $n) {
            if ($n != '') {
                $fieldarr[] = $field[$m];
                $valuearr[] = $value[$m];
            }
        }
        return $fieldarr ? array_combine($fieldarr, $valuearr) : [];
    }

    /**
     * 将字符串解析成键值数组
     * @param string $text
     * @return array
     */
    public static function decode($text, $split = "\r\n")
    {
        $content = explode($split, $text);
        $arr = [];
        foreach ($content as $k => $v) {
            if (stripos($v, "|") !== false) {
                $item = explode('|', $v);
                $arr[$item[0]] = $item[1];
            }
        }
        return $arr;
    }

    /**
     * 将键值数组转换为字符串
     * @param array $array
     * @return string
     */
    public static function encode($array, $split = "\r\n")
    {
        $content = '';
        if ($array && is_array($array)) {
            $arr = [];
            foreach ($array as $k => $v) {
                $arr[] = "{$k}|{$v}";
            }
            $content = implode($split, $arr);
        }
        return $content;
    }

    /**
     * 本地上传配置信息
     * @return array
     */
    public static function upload()
    {
        $uploadcfg = config('upload');

        $uploadurl = app()->http->getName() ? $uploadcfg['uploadurl'] : ($uploadcfg['uploadurl'] === 'ajax/upload' ? 'index/' . $uploadcfg['uploadurl'] : $uploadcfg['uploadurl']);

        if (!preg_match("/^((?:[a-z]+:)?\/\/)(.*)/i", $uploadurl) && substr($uploadurl, 0, 1) !== '/') {
            $uploadurl = (string)url($uploadurl, [], false);
        }
        $uploadcfg['fullmode'] = isset($uploadcfg['fullmode']) && $uploadcfg['fullmode'];
        $uploadcfg['thumbstyle'] = $uploadcfg['thumbstyle'] ?? '';

        $upload = [
            'cdnurl'     => $uploadcfg['cdnurl'],
            'uploadurl'  => $uploadurl,
            'bucket'     => 'local',
            'maxsize'    => $uploadcfg['maxsize'],
            'mimetype'   => $uploadcfg['mimetype'],
            'chunking'   => $uploadcfg['chunking'],
            'chunksize'  => $uploadcfg['chunksize'],
            'savekey'    => $uploadcfg['savekey'],
            'multipart'  => [],
            'multiple'   => $uploadcfg['multiple'],
            'fullmode'   => $uploadcfg['fullmode'],
            'thumbstyle' => $uploadcfg['thumbstyle'],
            'storage'    => 'local'
        ];
        return $upload;
    }

    /** 新增操作只能创建新记录，不能指定已有主键。 */
    public static function addAndPublish(array $params): void
    {
        unset($params['id']);
        self::publishChange('general.config/add', function () use ($params) {
            if (!(new self())->save($params)) {
                throw new \RuntimeException(__('Operation failed'));
            }
        });
    }

    /** 删除配置项时保留系统预置项。 */
    public static function deleteAndPublish(string $name): void
    {
        self::publishChange('general.config/del', function ($rows) use ($name) {
            foreach ($rows as $row) {
                if ($row->getAttr('name') === $name && (int)$row->id > 18) {
                    if (!$row->delete()) {
                        throw new \RuntimeException(__('Operation failed'));
                    }
                    return;
                }
            }
            throw new \RuntimeException(__('Invalid parameters'));
        });
    }

    /** 通用配置变更始终要求编辑权限。 */
    public static function changeAndPublish(callable $change): void
    {
        self::publishChange('general.config/edit', $change);
    }

    /** 按固定操作授权并串行发布，提交异常时按回滚后的数据库内容重新发布。 */
    private static function publishChange(string $permission, callable $change): void
    {
        if (!AdminAuth::instance()->check($permission)) {
            throw new \RuntimeException('发布配置文件失败，请检查操作权限');
        }
        $published = false;
        try {
            \think\facade\Db::transaction(function () use ($change, &$published) {
                $rows = self::order('id')->lock(true)->select();
                $change($rows);
                if (!self::writeConfigFile()) {
                    throw new \RuntimeException('发布配置文件失败');
                }
                $published = true;
            });
        } catch (\Throwable $e) {
            if ($published) {
                \think\facade\Db::transaction(function () {
                    self::order('id')->lock(true)->select();
                    if (!self::writeConfigFile()) {
                        throw new \RuntimeException('提交异常，重新发布配置失败');
                    }
                });
            }
            throw $e;
        }
    }

    /** 从锁定的当前版本递增资源版本，避免并发请求覆盖。 */
    public static function advanceVersion(): void
    {
        self::publishChange('ajax/wipecache', function ($rows) {
            foreach ($rows as $row) {
                if ($row->getAttr('name') !== 'version') {
                    continue;
                }
                $version = (string)$row->value;
                if (!preg_match('/^(.*\.)([0-9]+)$/D', $version, $match) || $match[2] >= PHP_INT_MAX) {
                    throw new \RuntimeException('当前资源版本无法递增');
                }
                if (!$row->save(['value' => $match[1] . ((int)$match[2] + 1)])) {
                    throw new \RuntimeException('保存资源版本失败');
                }
                return;
            }
            throw new \RuntimeException('未找到资源版本配置');
        });
    }

    /**
     * 刷新配置文件
     */
    public static function refreshFile()
    {
        return AdminAuth::instance()->check('general.config/edit') && self::writeConfigFile();
    }

    /** 原子替换配置文件，仅由已校验对应权限的入口调用。 */
    private static function writeConfigFile(): bool
    {
        $config = [];
        $configList = self::select();
        foreach ($configList as $k => $v) {
            $value = $v->toArray();
            if (in_array($value['type'], ['selects', 'checkbox', 'images', 'files'])) {
                $value['value'] = (string)$value['value'] === '' ? [] : explode(',', (string)$value['value']);
            }
            if ($value['type'] == 'array') {
                $value['value'] = (array)json_decode((string)$value['value'], true);
            }
            $config[$value['name']] = $value['value'];
        }
        $filename = app()->getConfigPath() . 'site.php';
        $contents = '<?php' . "\n\nreturn " . var_export_short($config) . ";\n";
        $temporary = tempnam(dirname($filename), 'site_');
        if ($temporary === false) {
            throw new \RuntimeException('创建配置临时文件失败');
        }
        try {
            if (file_put_contents($temporary, $contents) !== strlen($contents)) {
                throw new \RuntimeException('写入配置文件失败');
            }
            if (is_file($filename) && !chmod($temporary, fileperms($filename) & 0777)) {
                throw new \RuntimeException('设置配置文件权限失败');
            }
            // 同目录原子替换，其他请求始终读取完整的 PHP 配置。
            if (!rename($temporary, $filename)) {
                throw new \RuntimeException('发布配置文件失败');
            }
            if (function_exists('opcache_invalidate')) {
                opcache_invalidate($filename, true);
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
        return true;
    }

}
