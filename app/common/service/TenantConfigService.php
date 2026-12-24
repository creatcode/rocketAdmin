<?php

namespace app\common\service;

use app\common\model\Config as ConfigModel;
use think\facade\Db;
use think\facade\Validate;

/**
 * 租户配置定义与配置值校验服务。
 *
 * 平台只维护公共定义，租户只按安全类型、规则和选项读写本店配置值。
 */
class TenantConfigService
{
    /**
     * 允许平台配置的安全类型白名单。
     */
    public const SAFE_TYPES = [
        'string', 'password', 'text', 'number', 'date', 'time', 'datetime',
        'datetimerange', 'select', 'selects', 'checkbox', 'radio', 'image',
        'images', 'file', 'files', 'switch', 'bool', 'array',
    ];

    /**
     * 以键值选项字典保存 content 的类型。
     */
    public const OPTION_TYPES = ['select', 'selects', 'checkbox', 'radio'];

    /**
     * 返回平台表单与租户渲染共用的安全类型列表。
     *
     * @return array
     */
    public static function getSafeTypeList(): array
    {
        return array_intersect_key(ConfigModel::getTypeList(), array_flip(self::SAFE_TYPES));
    }

    /**
     * 返回允许在平台配置中使用的验证规则名称。
     *
     * @return array
     */
    public static function getRuleNameList(): array
    {
        return ConfigModel::getRegexList();
    }

    /**
     * 校验并规范化配置分组提交数据。
     *
     * @param array $data 提交数据
     * @param int|null $id 当前编辑分组ID
     * @return array
     */
    public static function validateGroup(array $data, ?int $id = null): array
    {
        $identifier = trim((string)($data['identifier'] ?? ''));
        $name = trim((string)($data['name'] ?? ''));
        if (!preg_match('/^[a-z][a-z0-9_]{0,19}$/D', $identifier)) {
            throw new \think\Exception('分组标识须为小写字母开头的字母数字下划线，最多20个字符');
        }
        if ($name === '' || mb_strlen($name) > 10) {
            throw new \think\Exception('分组名称不能为空且不能超过10个字符');
        }
        $exists = Db::name('tenant_config_group')->where('identifier', $identifier);
        if ($id) {
            $exists->where('id', '<>', $id);
        }
        if ($exists->find()) {
            throw new \think\Exception('分组标识已存在');
        }
        return ['identifier' => $identifier, 'name' => $name];
    }

    /**
     * 校验并规范化配置项定义。
     *
     * @param array $data 提交数据
     * @param int|null $id 当前编辑配置ID
     * @return array
     */
    public static function validateDefinition(array $data, ?int $id = null): array
    {
        $existing = null;
        if ($id) {
            $existing = Db::name('tenant_config')->where('id', $id)->find();
            if (!$existing) {
                throw new \think\Exception('配置项不存在');
            }
        }
        $name = trim((string)($data['name'] ?? ''));
        if (!preg_match('/^[a-z][a-z0-9_]{0,29}$/D', $name)) {
            throw new \think\Exception('配置名称须为小写字母开头的字母数字下划线，最多30个字符');
        }
        $group = trim((string)($data['group'] ?? ''));
        if ($group === '' || !Db::name('tenant_config_group')->where('identifier', $group)->find()) {
            throw new \think\Exception('请选择有效的配置分组');
        }
        $title = trim((string)($data['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 100) {
            throw new \think\Exception('配置标题不能为空且不能超过100个字符');
        }
        $tip = trim((string)($data['tip'] ?? ''));
        if (mb_strlen($tip) > 100) {
            throw new \think\Exception('配置描述不能超过100个字符');
        }
        $type = trim((string)($data['type'] ?? ''));
        if (!in_array($type, self::SAFE_TYPES, true)) {
            throw new \think\Exception('不支持的配置类型');
        }
        $rule = self::normalizeRule($data['rule'] ?? '');
        $content = self::normalizeContent($data['content'] ?? '', $type);
        $extend = self::normalizeExtend($data['extend'] ?? '');
        $setting = self::normalizeSetting($data['setting'] ?? '');
        $default = self::normalizeDefault($data['default'] ?? '');

        $query = Db::name('tenant_config')->where('name', $name);
        if ($id) {
            $query->where('id', '<>', $id);
        }
        if ($query->find()) {
            throw new \think\Exception('配置名称已存在');
        }
        if ($existing) {
            $hasValues = (bool)Db::name('tenant_value')->where('config_id', $id)->count();
            if ($hasValues && $name !== $existing['name']) {
                throw new \think\Exception('已有租户配置值，不能修改配置名称');
            }
            if ($hasValues && $type !== $existing['type']) {
                throw new \think\Exception('已有租户配置值，不能修改配置类型');
            }
        }

        $definition = [
            'name'    => $name,
            'group'   => $group,
            'title'   => $title,
            'tip'     => $tip,
            'type'    => $type,
            'content' => $content,
            'rule'    => $rule,
            'extend'  => $extend,
            'setting' => $setting,
            'default' => $default,
        ];
        if ($default !== '') {
            try {
                $definition['default'] = self::validateValue($definition, $default);
            } catch (\Throwable $e) {
                throw new \think\Exception('默认值无效：' . $e->getMessage());
            }
        }
        return $definition;
    }

    /**
     * 校验并按定义返回租户配置值。
     *
     * @param array $definition 公共配置定义
     * @param mixed $value 提交值
     * @return string
     */
    public static function validateValue(array $definition, $value): string
    {
        $type = (string)($definition['type'] ?? '');
        if (!in_array($type, self::SAFE_TYPES, true)) {
            throw new \think\Exception('不支持的配置类型');
        }
        if ($type === 'array') {
            $value = self::normalizeArrayValue($value);
        } elseif (is_array($value)) {
            if (!in_array($type, ['selects', 'checkbox'], true)) {
                throw new \think\Exception('配置值类型错误');
            }
            foreach ($value as $item) {
                if (!is_scalar($item)) {
                    throw new \think\Exception('配置值类型错误');
                }
            }
            $value = implode(',', $value);
        }
        if (!is_scalar($value) || mb_strlen((string)$value) > 16000) {
            throw new \think\Exception('配置值无效或过长');
        }
        $value = (string)$value;
        $name = (string)($definition['name'] ?? '');
        if ($name === 'name' && trim($value) === '') {
            throw new \think\Exception('租户名称不能为空');
        }
        $limits = ['name' => 100, 'logo' => 255, 'contact_name' => 50, 'contact_mobile' => 30];
        if (isset($limits[$name]) && mb_strlen($value) > $limits[$name]) {
            throw new \think\Exception('配置值超出长度限制');
        }
        if ($value !== '' && in_array($type, self::OPTION_TYPES, true)) {
            $options = self::decodeOptions((string)($definition['content'] ?? ''));
            $selected = explode(',', $value);
            if (in_array($type, ['select', 'radio'], true) && count($selected) !== 1) {
                throw new \think\Exception('配置选项无效');
            }
            foreach ($selected as $key) {
                if ($key === '' || !array_key_exists($key, $options)) {
                    throw new \think\Exception('配置选项无效');
                }
            }
        }
        if (in_array($type, ['bool', 'switch'], true) && !in_array($value, ['0', '1'], true)) {
            throw new \think\Exception('开关值无效');
        }
        if ($type === 'number' && !is_numeric($value)) {
            throw new \think\Exception('数值配置无效');
        }
        self::assertRule((string)($definition['rule'] ?? ''), $value, (string)($definition['title'] ?? '配置值'));
        return $value;
    }

    /**
     * 按白名单校验验证规则字符串并规范化。
     *
     * @param mixed $rule 原始规则
     * @return string
     */
    public static function normalizeRule($rule): string
    {
        if (!is_scalar($rule) && $rule !== null && $rule !== '') {
            throw new \think\Exception('验证规则格式无效');
        }
        $rule = trim((string)$rule);
        if ($rule === '') {
            return '';
        }
        $regexList = ConfigModel::getRegexList();
        $canonical = [];
        foreach (array_keys($regexList) as $key) {
            $canonical[strtolower((string)$key)] = (string)$key;
        }
        $tokens = [];
        foreach (explode(';', $rule) as $rawToken) {
            $token = trim($rawToken);
            if ($token === '') {
                continue;
            }
            $lower = strtolower($token);
            if (isset($canonical[$lower])) {
                $tokens[] = $canonical[$lower];
                continue;
            }
            if (preg_match('/^length\(\s*(~\d+|\d+\s*~\s*\d+|\d+)\s*\)$/D', $token, $matches)) {
                $tokens[] = 'length(' . preg_replace('/\s+/', '', $matches[1]) . ')';
                continue;
            }
            throw new \think\Exception('验证规则不在白名单内');
        }
        return implode(';', array_values(array_unique($tokens)));
    }

    /**
     * 校验配置值是否满足白名单验证规则。
     *
     * @param string $rule 规范化规则
     * @param string $value 配置值
     * @param string $label 字段名称
     * @return void
     */
    public static function assertRule(string $rule, string $value, string $label = '配置值'): void
    {
        if ($rule === '') {
            return;
        }
        foreach (explode(';', $rule) as $token) {
            $token = trim($token);
            if ($token === '') {
                continue;
            }
            $lower = strtolower($token);
            if ($lower === 'required') {
                if (trim($value) === '') {
                    throw new \think\Exception($label . '不能为空');
                }
                continue;
            }
            if (preg_match('/^length\(\s*(~(\d+)|(\d+)\s*~\s*(\d+)|(\d+))\s*\)$/D', $token, $matches)) {
                if (isset($matches[2]) && $matches[2] !== '') {
                    if (mb_strlen($value) > (int)$matches[2]) {
                        throw new \think\Exception($label . '长度不能超过' . (int)$matches[2] . '个字符');
                    }
                } elseif (isset($matches[3]) && $matches[3] !== '') {
                    $length = mb_strlen($value);
                    if ($length < (int)$matches[3] || $length > (int)$matches[4]) {
                        throw new \think\Exception($label . '长度须在' . (int)$matches[3] . '至' . (int)$matches[4] . '个字符之间');
                    }
                } elseif (isset($matches[5]) && $matches[5] !== '' && mb_strlen($value) !== (int)$matches[5]) {
                    throw new \think\Exception($label . '长度须为' . (int)$matches[5] . '个字符');
                }
                continue;
            }
            if ($value === '') {
                continue;
            }
            switch ($lower) {
                case 'digits':
                    if (!ctype_digit($value)) {
                        throw new \think\Exception($label . '只能为数字');
                    }
                    break;
                case 'letters':
                    if (!preg_match('/^[A-Za-z]+$/D', $value)) {
                        throw new \think\Exception($label . '只能为字母');
                    }
                    break;
                case 'date':
                    if (strtotime($value) === false) {
                        throw new \think\Exception($label . '日期格式无效');
                    }
                    break;
                case 'time':
                    if (!preg_match('/^\d{1,2}:\d{2}(?::\d{2})?$/D', $value)) {
                        throw new \think\Exception($label . '时间格式无效');
                    }
                    break;
                case 'email':
                    if (!Validate::is($value, 'email')) {
                        throw new \think\Exception($label . '邮箱格式无效');
                    }
                    break;
                case 'url':
                    if (filter_var($value, FILTER_VALIDATE_URL) === false) {
                        throw new \think\Exception($label . '网址格式无效');
                    }
                    break;
                case 'qq':
                    if (!preg_match('/^[1-9]\d{4,10}$/D', $value)) {
                        throw new \think\Exception($label . 'QQ号格式无效');
                    }
                    break;
                case 'idcard':
                    if (!preg_match('/^\d{17}[\dXx]$/D', $value)) {
                        throw new \think\Exception($label . '身份证格式无效');
                    }
                    break;
                case 'tel':
                    if (!preg_match('/^[0-9+\-() ]{3,20}$/D', $value)) {
                        throw new \think\Exception($label . '电话格式无效');
                    }
                    break;
                case 'mobile':
                    if (!preg_match('/^1[3-9]\d{9}$/D', $value)) {
                        throw new \think\Exception($label . '手机号格式无效');
                    }
                    break;
                case 'zipcode':
                    if (!preg_match('/^\d{6}$/D', $value)) {
                        throw new \think\Exception($label . '邮编格式无效');
                    }
                    break;
                case 'chinese':
                    if (!preg_match('/^[\x{4e00}-\x{9fa5}]+$/u', $value)) {
                        throw new \think\Exception($label . '只能为中文');
                    }
                    break;
                case 'username':
                    if (!preg_match('/^\w{3,30}$/D', $value)) {
                        throw new \think\Exception($label . '用户名格式无效');
                    }
                    break;
                case 'password':
                    if (!preg_match('/^\S{6,30}$/D', $value)) {
                        throw new \think\Exception($label . '密码格式无效');
                    }
                    break;
                default:
                    throw new \think\Exception('验证规则不在白名单内');
            }
        }
    }

    /**
     * 规范化选项字典内容，拒绝脚本或非键值结构。
     *
     * @param mixed $content 提交内容
     * @param string $type 配置类型
     * @return string
     */
    protected static function normalizeContent($content, string $type): string
    {
        if (!in_array($type, self::OPTION_TYPES, true) && $type !== 'array') {
            return '';
        }
        if (is_string($content)) {
            $content = trim($content);
            if ($content === '') {
                if ($type === 'array') {
                    return '{}';
                }
                throw new \think\Exception('请填写配置选项');
            }
            $decoded = json_decode($content, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $rawObject = json_decode($content, false);
                if (!is_object($rawObject) && !empty($rawObject)) {
                    throw new \think\Exception('配置选项须为键值映射');
                }
                $options = $decoded;
            } else {
                $options = ConfigModel::decode($content);
            }
        } elseif (is_array($content)) {
            $options = ConfigModel::getArrayData($content);
        } else {
            throw new \think\Exception('配置选项格式无效');
        }
        $items = [];
        foreach ($options as $key => $item) {
            if (!is_scalar($key) || !is_scalar($item)) {
                throw new \think\Exception('配置选项须为键值映射');
            }
            $key = trim((string)$key);
            if ($key === '' || mb_strlen($key) > 100 || mb_strlen((string)$item) > 255
                || (in_array($type, self::OPTION_TYPES, true) && strpos($key, ',') !== false)) {
                throw new \think\Exception('配置选项键值无效');
            }
            $items[$key] = (string)$item;
        }
        if (!$items && in_array($type, self::OPTION_TYPES, true)) {
            throw new \think\Exception('请填写配置选项');
        }
        $encoded = json_encode($items, JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT | JSON_THROW_ON_ERROR);
        if (mb_strlen($encoded) > 16000) {
            throw new \think\Exception('配置选项过长');
        }
        return $encoded;
    }

    /**
     * 读取定义中的选项字典，兼容历史 '{}' 空内容。
     *
     * @param string $content 定义内容
     * @return array
     */
    protected static function decodeOptions(string $content): array
    {
        $decoded = json_decode($content, true);
        if (!is_array($decoded)) {
            return [];
        }
        $options = [];
        foreach ($decoded as $key => $item) {
            if (is_scalar($key) && is_scalar($item)) {
                $options[(string)$key] = $item;
            }
        }
        return $options;
    }

    /**
     * 安全过滤输出到页面的扩展属性，非法内容返回空字符串。
     *
     * @param mixed $extend 原始扩展属性
     * @return string
     */
    public static function sanitizeExtend($extend): string
    {
        try {
            return self::normalizeExtend($extend);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * 规范化扩展属性，限制为安全 HTML 属性片段。
     *
     * @param mixed $extend 原始扩展属性
     * @return string
     */
    protected static function normalizeExtend($extend): string
    {
        if (!is_scalar($extend) && $extend !== null && $extend !== '') {
            throw new \think\Exception('扩展属性格式无效');
        }
        $extend = trim((string)$extend);
        if ($extend === '') {
            return '';
        }
        if (mb_strlen($extend) > 255 || preg_match('/[<>\x00-\x1f\x7f]/', $extend)
            || preg_match('/\bon[a-z]+\s*=/i', $extend) || preg_match('/\bstyle\s*=/i', $extend)
            || stripos($extend, 'javascript:') !== false) {
            throw new \think\Exception('扩展属性包含不安全内容');
        }
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_:\-]*(?:=(?:"[^"]*"|\'[^\']*\'|[^\s"\'<>`]+))?(?:\s+[A-Za-z_][A-Za-z0-9_:\-]*(?:=(?:"[^"]*"|\'[^\']*\'|[^\s"\'<>`]+))?)*$/D', $extend)) {
            throw new \think\Exception('扩展属性格式无效');
        }
        return $extend;
    }

    /**
     * 规范化 setting 配置为标量键值 JSON。
     *
     * @param mixed $setting 原始 setting
     * @return string
     */
    protected static function normalizeSetting($setting): string
    {
        if ($setting === null || $setting === '') {
            return '{}';
        }
        if (is_string($setting)) {
            $trimmed = trim($setting);
            if ($trimmed === '') {
                return '{}';
            }
            try {
                $decoded = json_decode($trimmed, true, 16, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new \think\Exception('配置 setting 格式无效');
            }
            if (!is_array($decoded)) {
                throw new \think\Exception('配置 setting 须为键值对象');
            }
            $setting = $decoded;
        }
        if (!is_array($setting)) {
            throw new \think\Exception('配置 setting 须为键值对象');
        }
        $items = [];
        foreach ($setting as $key => $item) {
            if (!is_scalar($key) || !is_scalar($item)) {
                throw new \think\Exception('配置 setting 须为标量键值');
            }
            $key = (string)$key;
            if ($key !== '') {
                $items[$key] = (string)$item;
            }
        }
        $encoded = json_encode($items, JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT | JSON_THROW_ON_ERROR);
        if (mb_strlen($encoded) > 255) {
            throw new \think\Exception('配置 setting 过长');
        }
        return $encoded;
    }

    /**
     * 规范化默认值文本。
     *
     * @param mixed $default 默认值
     * @return string
     */
    protected static function normalizeDefault($default): string
    {
        if ($default === null) {
            return '';
        }
        if (is_array($default)) {
            foreach ($default as $item) {
                if (!is_scalar($item)) {
                    throw new \think\Exception('默认值格式无效');
                }
            }
            $default = implode(',', $default);
        }
        if (!is_scalar($default) || mb_strlen((string)$default) > 16000) {
            throw new \think\Exception('默认值无效或过长');
        }
        return trim((string)$default);
    }

    /**
     * 校验并规范化数组配置值，仅保留键值均为标量的映射结构。
     *
     * @param mixed $value 表单文本或提交数组
     * @return string
     */
    public static function normalizeArrayValue($value): string
    {
        $isJsonObject = null;
        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return '{}';
            }
            try {
                $raw = json_decode($trimmed, false, 512, JSON_THROW_ON_ERROR);
                $decoded = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new \think\Exception('数组配置格式无效');
            }
            if (!is_array($decoded) || (!is_object($raw) && !is_array($raw))) {
                throw new \think\Exception('数组配置格式无效');
            }
            $value = $decoded;
            $isJsonObject = is_object($raw);
        } elseif (!is_array($value)) {
            throw new \think\Exception('配置值类型错误');
        }

        $items = [];
        if (array_key_exists('field', $value) && array_key_exists('value', $value) && count($value) === 2
            && is_array($value['field']) && is_array($value['value'])) {
            foreach ($value['field'] as $index => $key) {
                if (!array_key_exists($index, $value['value']) || !is_scalar($key) || !is_scalar($value['value'][$index])) {
                    throw new \think\Exception('数组配置格式无效');
                }
                $key = (string)$key;
                if ($key !== '') {
                    $itemValue = $value['value'][$index];
                    $items[$key] = is_bool($itemValue) ? ($itemValue ? '1' : '0') : (string)$itemValue;
                }
            }
        } elseif ($value && array_keys($value) === range(0, count($value) - 1) && is_array($value[0]) && array_key_exists('key', $value[0]) && array_key_exists('value', $value[0])) {
            foreach ($value as $item) {
                if (!is_array($item) || !array_key_exists('key', $item) || !array_key_exists('value', $item)
                    || !is_scalar($item['key']) || !is_scalar($item['value'])) {
                    throw new \think\Exception('数组配置格式无效');
                }
                $key = (string)$item['key'];
                if ($key !== '') {
                    $itemValue = $item['value'];
                    $items[$key] = is_bool($itemValue) ? ($itemValue ? '1' : '0') : (string)$itemValue;
                }
            }
        } else {
            if ($value && array_keys($value) === range(0, count($value) - 1) && $isJsonObject !== true) {
                throw new \think\Exception('数组配置格式无效');
            }
            foreach ($value as $key => $item) {
                if (!is_scalar($key) || !is_scalar($item)) {
                    throw new \think\Exception('数组配置格式无效');
                }
                $key = (string)$key;
                if ($key !== '') {
                    $items[$key] = is_bool($item) ? ($item ? '1' : '0') : (string)$item;
                }
            }
        }
        try {
            return json_encode($items, JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT | JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \think\Exception('数组配置格式无效');
        }
    }
}
