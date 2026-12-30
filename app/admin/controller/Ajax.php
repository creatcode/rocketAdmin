<?php

namespace app\admin\controller;

use app\admin\model\AdminLog;
use app\common\controller\Backend;
use app\common\exception\UploadException;
use app\common\library\Upload;
use creatcode\easyaddons\addons\Service;
use app\common\service\RuntimeCache;
use think\facade\Config;
use think\facade\Db;
use think\facade\Lang;
use think\facade\Session;
use think\facade\Validate;
use think\Response;

/**
 * Ajax异步请求接口
 * @internal
 */
class Ajax extends Backend
{

    protected $noNeedLogin = ['lang'];
    protected $noNeedRight = ['*'];
    protected $layout = '';

    public function initialize()
    {
        parent::initialize();

        //设置过滤方法
        $this->request->filter(['trim', 'strip_tags', 'htmlspecialchars']);
    }

    /**
     * 加载语言包
     */
    public function lang()
    {
        $header = ['Content-Type' => 'application/javascript'];
        if (!env('app_debug')) {
            $offset = 30 * 60 * 60 * 24; // 缓存一个月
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

        $className = $this->app->parseClass('controller', $controllername);

        //存在对应的类才加载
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
        Config::set(['default_return_type' => 'json']);

        //必须还原upload配置,否则分片及cdnurl函数计算错误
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
                $attachment = null;
                //合并分片文件
                try {
                    AdminLog::setTitle(__('Merge Chunk File'));
                    $upload = new Upload();
                    $attachment = $upload->merge($chunkid, $chunkcount, $filename);
                } catch (UploadException $e) {
                    $this->error($e->getMessage());
                }
                $this->success(__('Uploaded successful'), '', ['url' => $attachment->url, 'fullurl' => cdnurl($attachment->url, true)]);
            } elseif ($method == 'clean') {
                //删除冗余的分片文件
                try {
                    $upload = new Upload();
                    $upload->clean($chunkid);
                } catch (UploadException $e) {
                    $this->error($e->getMessage());
                }
                $this->success();
            } else {
                //上传分片文件
                //默认普通上传文件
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
            $attachment = null;
            //默认普通上传文件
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
        $this->error(__('You have no permission'));
    }

    /** 校验全局清缓存权限，未配置 ajax/wipecache 规则的普通角色默认拒绝 */
    protected function requireWipecachePermission(): void
    {
        if (!$this->auth->isSuperAdmin() && !$this->auth->check('ajax/wipecache')) {
            $this->error(__('You have no permission'));
        }
    }

    /** 校验并刷新独立随机命名的全局清缓存令牌，仅接受 POST 中的令牌 */
    protected function verifyWipecacheToken(): void
    {
        $tokenName = Session::get('wipecache_token_name');
        if (!is_string($tokenName) || !preg_match('/^__token_wipecache_[a-f0-9]{32}__$/D', $tokenName)) {
            $this->error(__('Token verification error'));
        }
        $postData = $this->request->post(false);
        $postData = is_array($postData) ? $postData : [];
        $bodyToken = array_key_exists($tokenName, $postData) ? $postData[$tokenName] : null;
        $sessionToken = Session::get($tokenName);
        // 仅比对 POST 体命名字段与会话值，避免框架 checkToken 优先接受 X-CSRF-TOKEN 请求头
        $check = is_string($sessionToken) && $sessionToken !== ''
            && is_string($bodyToken) && $bodyToken !== ''
            && hash_equals($sessionToken, $bodyToken);
        $token = $this->buildCsrfToken($tokenName);
        header('__token__:' . $token);
        if (!$check) {
            $this->error(__('Token verification error'), '', ['__token__' => $token]);
        }
    }

    /**
     * 清空系统缓存
     */
    public function wipecache()
    {
        if ($this->request->method(true) !== 'POST' || !$this->request->isPost()) {
            $this->error(__('Invalid request'));
        }
        $this->requireWipecachePermission();
        $this->verifyWipecacheToken();
        $type = $this->request->post('type', '', null);
        if (!is_string($type) || !in_array($type, ['all', 'content', 'template', 'addons', 'browser'], true)) {
            $this->error(__('Invalid parameters'));
        }
        try {
            if (in_array($type, ['all', 'content', 'template'], true)) {
                RuntimeCache::clear($type !== 'template', $type !== 'content');
            }
            if ($type === 'all' || $type === 'addons') {
                Service::refresh();
            }
            if (($type === 'all' || $type === 'browser') && !env('app_debug')) {
                \app\common\model\Config::advanceVersion();
            }
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
        }

        \think\facade\Event::trigger('wipecache_after');
        $this->success();
    }

    /**
     * 读取分类数据,联动列表
     */
    public function category()
    {
        $type = $this->request->get('type', '');
        $pid = $this->request->get('pid', '');
        if ($type !== '' && !preg_match('/^[a-zA-Z0-9_\-]+$/', (string)$type)) {
            $this->error(__('Invalid parameters'));
        }
        if ($pid !== '' && !preg_match('/^\d+$/', (string)$pid)) {
            $this->error(__('Invalid parameters'));
        }
        $where = ['status' => 'normal'];
        $categorylist = null;
        if ($pid || $pid === '0') {
            $where['pid'] = $pid;
        }
        if ($type) {
            $where['type'] = $type;
        }

        $categorylist = Db::name('category')->where($where)->field('id as value,name')->order('weigh desc,id desc')->select();

        $this->success('', '', $categorylist);
    }

    /**
     * 读取省市区数据,联动列表
     */
    public function area()
    {
        $params = $this->request->get("row/a");
        if (!empty($params)) {
            $province = isset($params['province']) ? $params['province'] : null;
            $city = isset($params['city']) ? $params['city'] : null;
        } else {
            $province = $this->request->get('province');
            $city = $this->request->get('city');
        }
        if ($province !== null && $province !== '' && !preg_match('/^\d+$/', (string)$province)) {
            $this->error(__('Invalid parameters'));
        }
        if ($city !== null && $city !== '' && !preg_match('/^\d+$/', (string)$city)) {
            $this->error(__('Invalid parameters'));
        }
        $where = ['pid' => 0, 'level' => 1];
        $provincelist = null;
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
        $suffix = $suffix ?: "FILE";
        $suffix = strtoupper(preg_replace('/[^a-zA-Z0-9]/', '', (string)$suffix));
        $suffix = $suffix ? substr($suffix, 0, 10) : "FILE";
        $data = build_suffix_image($suffix);
        $header = ['Content-Type' => 'image/svg+xml'];
        $offset = 30 * 60 * 60 * 24; // 缓存一个月
        $header['Cache-Control'] = 'public';
        $header['Pragma'] = 'cache';
        $header['Expires'] = gmdate("D, d M Y H:i:s", time() + $offset) . " GMT";
        $response = Response::create($data)->header($header);
        return $response;
    }
}
