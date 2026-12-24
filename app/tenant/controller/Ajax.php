<?php

namespace app\tenant\controller;

use app\tenant\model\TenantAdminLog as AdminLog;
use app\common\controller\TenantBackend;
use app\common\exception\UploadException;
use app\common\library\Upload;
use think\facade\Config;
use think\facade\Db;
use think\facade\Lang;
use think\facade\Validate;
use think\Response;

/**
 * Ajax异步请求接口
 * @internal
 */
class Ajax extends TenantBackend
{

    protected $noNeedLogin = ['lang'];
    protected $noNeedRight = ['*'];
    protected $layout = '';
    protected $weighTableRules = [];

    public function initialize()
    {
        parent::initialize();

        // 设置过滤方法
        $this->request->filter(['trim', 'strip_tags', 'htmlspecialchars']);
    }

    /**
     * 加载语言包
     */
    public function lang()
    {
        $header = ['Content-Type' => 'application/javascript'];
        if (!env('app_debug')) {
            $offset = 30 * 60 * 60 * 24;
            $header['Cache-Control'] = 'public';
            $header['Pragma'] = 'cache';
            $header['Expires'] = gmdate("D, d M Y H:i:s", time() + $offset) . " GMT";
        }

        $controllername = $this->request->get('controllername');
        $lang = $this->request->get('lang');

        if (
            !is_string($lang)
            || !is_string($controllername)
            || !$lang
            || (!empty(config('lang.allow_lang_list')) && !in_array($lang, config('lang.allow_lang_list')))
            || !$controllername
            || !preg_match("/^[a-z0-9_\.]+$/i", $controllername)
        ) {
            return $this->jsonpDefine(['errmsg' => '参数错误']);
        }

        $controllername = input("controllername");
        $className = $this->app->parseClass('controller', $controllername);

        if (class_exists($className)) {
            $this->loadlang($controllername);
        }

        return $this->jsonpDefine(Lang::get(), $header);
    }

    /**
     * 上传文件
     */
    public function upload()
    {
        try {
            \app\common\service\TenantPermissionService::assertUploadAllowed();
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
        }
        Config::set(['default_return_type' => 'json']);
        Config::load(config_path() . 'upload.php', 'upload');
        $chunkid = $this->request->post("chunkid");
        if ($chunkid) {
            if (!Config::get('upload.chunking')) {
                $this->error(__('Chunk file disabled'));
            }
            $action = $this->request->post("action");
            $chunkindex = $this->request->post("chunkindex/d");
            $chunkcount = $this->request->post("chunkcount/d");
            $filename = $this->request->post("filename");
            $method = $this->request->method(true);
            if ($action == 'merge') {
                try {
                    AdminLog::setTitle(__('Merge Chunk File'));
                    $upload = new Upload();
                    $attachment = $upload->merge($chunkid, $chunkcount, $filename);
                } catch (UploadException $e) {
                    $this->error($e->getMessage());
                }
                $this->success(__('Uploaded successful'), '', ['url' => $attachment->url, 'fullurl' => cdnurl($attachment->url, true)]);
            } elseif ($method == 'clean') {
                try {
                    $upload = new Upload();
                    $upload->clean($chunkid);
                } catch (UploadException $e) {
                    $this->error($e->getMessage());
                }
                $this->success();
            } else {
                $file = $this->request->file('file');
                try {
                    AdminLog::setTitle(__('File Chunk Upload %s', [$chunkindex]));
                    $upload = new Upload($file);
                    $upload->chunk($chunkid, $chunkindex, $chunkcount);
                } catch (UploadException $e) {
                    $this->error($e->getMessage());
                }
                $this->success();
            }
        } else {
            $file = $this->request->file('file');
            try {
                AdminLog::setTitle(__('File upload'));
                $upload = new Upload($file);
                $attachment = $upload->upload();
            } catch (UploadException $e) {
                $this->error($e->getMessage());
            }

            $this->success(__('Uploaded successful'), '', ['url' => $attachment->url, 'fullurl' => cdnurl($attachment->url, true)]);
        }
    }

    /**
     * 通用排序
     */
    public function weigh()
    {
        $ids = $this->request->post("ids");
        $changeid = $this->request->post("changeid");
        $field = $this->request->post("field");
        $table = $this->request->post("table");
        if (!Validate::is($table, "alphaDash")) {
            $this->error();
        }
        if (!isset($this->weighTableRules[$table])) {
            $this->error(__('You have no permission'));
        }
        if ($this->auth->getShopId() > 0 && !$this->tableHasShopId($table)) {
            $this->error(__('You have no permission'));
        }
        if (!$this->auth->check($this->weighTableRules[$table])) {
            \think\facade\Event::trigger('tenant_nopermission', $this);
            $this->error(__('You have no permission'), '');
        }

        $pk = $this->request->post("pk");
        $orderway = strtolower($this->request->post("orderway", ""));
        $orderway = $orderway == 'asc' ? 'ASC' : 'DESC';
        $sour = $weighdata = [];
        $ids = array_values(array_unique(array_filter(explode(',', (string)$ids))));
        if (!$ids || !in_array($changeid, $ids)) {
            $this->error(__('Invalid parameters'));
        }
        $prikey = $pk && preg_match("/^[a-z0-9\-_]+$/i", $pk) ? $pk : (Db::name($table)->getPk() ?: 'id');
        $pid = $this->request->post("pid", "");
        $field = in_array($field, ['weigh']) ? $field : 'weigh';

        if ($pid !== '') {
            $hasids = [];
            $query = Db::name($table)->where($prikey, 'in', $ids)->where('pid', 'in', $pid);
            $query = $this->applyTenantShopWhere($query, $table);
            $list = $query->field("{$prikey},pid")->select();
            foreach ($list as $v) {
                $hasids[] = $v[$prikey];
            }
            $ids = array_values(array_intersect($ids, $hasids));
            if (!$ids || !in_array($changeid, $ids)) {
                $this->error(__('Invalid parameters'));
            }
        }

        $query = Db::name($table)->where($prikey, 'in', $ids);
        $query = $this->applyTenantShopWhere($query, $table);
        $list = $query->field("$prikey,$field")->order($field, $orderway)->select();
        foreach ($list as $v) {
            $sour[] = $v[$prikey];
            $weighdata[$v[$prikey]] = $v[$field];
        }
        if (!$sour) {
            $this->error(__('Invalid parameters'));
        }
        $position = array_search($changeid, $ids);
        $desc_id = $sour[$position] ?? end($sour);
        $sour_id = $changeid;
        $temp = array_values(array_diff_assoc($ids, $sour));
        foreach ($temp as $m => $n) {
            if ($n == $sour_id) {
                $offset = $desc_id;
            } else {
                if ($sour_id == $temp[0]) {
                    $offset = $temp[$m + 1] ?? $sour_id;
                } else {
                    $offset = $temp[$m - 1] ?? $sour_id;
                }
            }
            if (!isset($weighdata[$offset])) {
                continue;
            }
            $query = Db::name($table)->where($prikey, $n);
            $query = $this->applyTenantShopWhere($query, $table);
            $query->update([$field => $weighdata[$offset]]);
        }
        $this->success();
    }

    /**
     * 平台缓存只能由总后台维护。
     */
    public function wipecache()
    {
        $this->error('租户后台不允许清理平台缓存，请联系平台管理员');
    }

    /**
     * 读取省市区数据，联动列表
     */
    public function area()
    {
        $params = $this->request->get("row/a");
        if (!empty($params)) {
            $province = $params['province'] ?? null;
            $city = $params['city'] ?? null;
        } else {
            $province = $this->request->get('province');
            $city = $this->request->get('city');
        }
        $where = ['pid' => 0, 'level' => 1];
        if ($province !== null) {
            $where['pid'] = $province;
            $where['level'] = 2;
            if ($city !== null) {
                $where['pid'] = $city;
                $where['level'] = 3;
            }
        }
        $provincelist = Db::name('area')->where($where)->field('id as value,name')->select();
        $this->success('', '', $provincelist);
    }

    /**
     * 生成后缀图标
     */
    public function icon()
    {
        $suffix = $this->request->request("suffix");
        $suffix = $suffix ? $suffix : "FILE";
        $data = build_suffix_image($suffix);
        $header = ['Content-Type' => 'image/svg+xml'];
        $offset = 30 * 60 * 60 * 24;
        $header['Cache-Control'] = 'public';
        $header['Pragma'] = 'cache';
        $header['Expires'] = gmdate("D, d M Y H:i:s", time() + $offset) . " GMT";
        return Response::create($data)->header($header);
    }
}
