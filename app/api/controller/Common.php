<?php

namespace app\api\controller;

use app\common\controller\Api;
use app\common\exception\UploadException;
use app\common\library\Upload;
use app\common\model\Area;
use app\common\model\Version;
use think\facade\Config;
use think\facade\Event;

/**
 * 公共接口
 */
class Common extends Api
{
    protected $noNeedLogin = ['init', 'captcha'];
    protected $noNeedRight = '*';

    public function initialize()
    {

        if ($this->request->server('HTTP_ORIGIN')) {
            header('Access-Control-Expose-Headers: __token__'); //跨域让客户端获取到
        }
        //跨域检测
        check_cors_request();

        if (!$this->request->cookie('PHPSESSID') && $this->request->server("HTTP_SID")) {
            Config::set(['id' => $this->request->server("HTTP_SID")], 'session');
        }
        parent::initialize();
    }

    /**
     * 加载初始化
     *
     * @param string $version 版本号
     * @param string $lng 经度
     * @param string $lat 纬度
     */
    public function init()
    {
        if ($version = $this->request->request('version')) {
            $lng = $this->request->request('lng');
            $lat = $this->request->request('lat');

            //构造当前请求所需的上传配置，不修改插件配置（云上传模式由插件事件按自身配置注入）
            $upload = \app\common\model\Config::upload();
            // 上传信息配置后
            $upload = Event::trigger("upload_config_init", $upload, true) ?: $upload;

            $upload = array_merge(Config::get('upload') ?: [], $upload);

            $upload['cdnurl'] = $upload['cdnurl'] ?: cdnurl('', true);
            $upload['uploadurl'] = $upload['uploadurl'] ?? '/api/common/upload';
            $upload['storage'] = $upload['storage'] ?? 'local';
            $upload['uploadurl'] = preg_match("/^((?:[a-z]+:)?\/\/)(.*)/i", $upload['uploadurl']) ? $upload['uploadurl'] : (string)url($upload['storage'] == 'local' ? '/api/common/upload' : $upload['uploadurl'], [], false, true);

            //仅输出客户端上传所需字段，避免暴露内部上传配置
            $uploaddata = [
                'cdnurl'    => $upload['cdnurl'],
                'uploadurl' => $upload['uploadurl'],
            ];
            $content = [
                'citydata'    => Area::getCityFromLngLat($lng, $lat),
                'versiondata' => Version::check($version),
                'uploaddata'  => $uploaddata,
                'coverdata'   => Config::get("cover"),
            ];
            $this->success('', $content);
        } else {
            $this->error(__('Invalid parameters'));
        }
    }

    /**
     * 上传文件
     * @ApiMethod (POST)
     * @param File $file 文件流
     */
    public function upload()
    {
        //必须设定cdnurl为空,否则cdnurl函数计算错误
        Config::set(['cdnurl' => ''], 'upload');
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
                    $upload = new Upload();
                    $attachment = $upload->merge($chunkid, $chunkcount, $filename);
                } catch (UploadException $e) {
                    $this->error($e->getMessage());
                }
                $this->success(__('Uploaded successful'), ['url' => $attachment->url, 'fullurl' => cdnurl($attachment->url, true)]);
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
                $upload = new Upload($file);
                $attachment = $upload->upload();
            } catch (UploadException $e) {
                $this->error($e->getMessage());
            } catch (\Exception $e) {
                $this->error($e->getMessage());
            }

            $this->success(__('Uploaded successful'), ['url' => $attachment->url, 'fullurl' => cdnurl($attachment->url, true)]);
        }
    }

    /**
     * 验证码
     * @param $id
     * @return \think\Response
     */
    public function captcha($id = "")
    {
        // Config::set(array_merge(config('captcha'), [
        //     'fontSize' => 44,
        //     'imageH'   => 150,
        //     'imageW'   => 35110,
        // ]), 'captcha');

        // 当前验证码组件的参数是配置组名，未指定时使用全局配置。
        $group = is_scalar($id) ? (string) $id : '';
        return captcha($group !== '' && is_array(config('captcha.' . $group)) ? $group : null);
    }
}
