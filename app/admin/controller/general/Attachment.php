<?php

namespace app\admin\controller\general;

use app\common\controller\Backend;
use app\common\model\Attachment as AttachmentModel;

/**
 * 附件管理
 *
 * @icon   fa fa-circle-o
 * @remark 主要用于管理上传到服务器或第三方存储的数据
 */
class Attachment extends Backend
{
    /** 菜单仅收录本控制器支持的业务操作。 */
    protected const ALLOWED_ACTIONS = ['index', 'select', 'add', 'edit', 'del', 'classify'];


    /** 列表页独立令牌字段，避免与弹窗表单令牌互相覆盖 */
    public const INDEX_TOKEN = '__token_general_attachment_index__';

    /**
     * @var \app\common\model\Attachment
     */
    protected $model = null;

    protected $searchFields = 'id,filename,url';
    protected $noNeedRight = ['classify'];

    public function initialize()
    {
        parent::initialize();
        $this->model = new AttachmentModel();
        $this->view->assign("mimetypeList", \app\common\model\Attachment::getMimetypeList());
        $this->view->assign("categoryList", \app\common\model\Attachment::getCategoryList());
        $this->assignconfig("categoryList", \app\common\model\Attachment::getCategoryList());
    }

    /**
     * 查看
     */
    public function index()
    {
        //设置过滤方法
        $this->request->filter(['strip_tags', 'trim']);
        if ($this->request->isAjax()) {
            $mimetypeQuery = [];
            $filter = $this->request->request('filter');
            $filterArr = (array)json_decode($filter, true);
            if (isset($filterArr['category']) && $filterArr['category'] == 'unclassed') {
                $filterArr['category'] = ',unclassed';

            }
            if (isset($filterArr['mimetype']) && preg_match("/(\/|\,|\*)/", $filterArr['mimetype'])) {
                $mimetype = $filterArr['mimetype'];
                $filterArr = array_diff_key($filterArr, ['mimetype' => '']);
                $mimetypeQuery = function ($query) use ($mimetype) {
                    $mimetypeArr = array_filter(explode(',', $mimetype));
                    foreach ($mimetypeArr as $index => $item) {
                        $query->whereOr('mimetype', 'like', '%' . str_replace("/*", "/", $item) . '%');
                    }
                };
            }
            $this->request->withGet(array_replace($this->request->get(false), ['filter' => json_encode($filterArr)]));

            list($where, $sort, $order, $offset, $limit) = $this->buildparams();
            $total = $this->model
                ->where($mimetypeQuery)
                ->where($where)
                ->count();
            $list = $this->model
                ->where($mimetypeQuery)
                ->where($where)
                ->order($sort, $order)
                ->limit($offset, $limit)
                ->select();

            $cdnurl = preg_replace("/\/(\w+)\.php$/i", '', $this->request->domain());
            foreach ($list as $k => &$v) {
                $v['fullurl'] = ($v['storage'] == 'local' ? $cdnurl : $this->view->config['upload']['cdnurl']) . $v['url'];
            }
            unset($v);
            $result = array("total" => $total, "rows" => $list);

            return json($result);
        }
        // 列表页渲染时由固定名称生成独立随机令牌，不接受请求指定键
        $this->view->assign('indexToken', $this->rotateListToken(self::INDEX_TOKEN));
        return $this->view->fetch();
    }

    /**
     * 选择附件
     */
    public function select()
    {
        if ($this->request->isAjax()) {
            return $this->index();
        }
        $mimetype = $this->request->get('mimetype', '');
        $mimetype = substr($mimetype, -1) === '/' ? $mimetype . '*' : $mimetype;
        $this->view->assign('mimetype', $mimetype);
        return $this->view->fetch();
    }

    /**
     * 添加
     */
    public function add()
    {
        if ($this->request->isAjax()) {
            $this->error(__('Operation failed'));
        }
        return $this->view->fetch();
    }

    /** 禁止通过编辑表单更改文件元数据及所属账号。 */
    protected function preExcludeEditFields(array $params): array
    {
        return array_intersect_key(parent::preExcludeEditFields($params), ['category' => true, 'filename' => true]);
    }

    /** 校验编辑表单令牌后沿用后台的数据范围和事务。 */
    public function edit($ids = null)
    {
        if ($this->request->isPost()) {
            $this->token();
        }
        return parent::edit($ids);
    }

    /**
     * 仅按 POST 请求体校验独立列表令牌或标准表单令牌，忽略请求头与查询参数，校验后刷新令牌。
     *
     * @return void
     */
    protected function verifyPostToken(): void
    {
        if ($this->request->method(true) !== 'POST' || $this->request->method() !== 'POST') {
            $this->error(__('Invalid parameters'));
        }
        $post = $this->request->post();
        $post = is_array($post) ? $post : [];
        $field = self::INDEX_TOKEN;
        $value = null;
        if (array_key_exists(self::INDEX_TOKEN, $post) && is_string($post[self::INDEX_TOKEN]) && $post[self::INDEX_TOKEN] !== '') {
            $value = $post[self::INDEX_TOKEN];
        } elseif (array_key_exists('__token__', $post) && is_string($post['__token__']) && $post['__token__'] !== '') {
            $field = '__token__';
            $value = $post['__token__'];
        }
        if ($field === self::INDEX_TOKEN) {
            $this->rotateListToken($field, true, true);
            return;
        }
        // 直接比对 POST 体字段与会话令牌，避免框架 checkToken 优先接受 X-CSRF-TOKEN 及合并查询参数
        $stored = $value === null ? null : $this->request->session($field);
        $valid = is_string($stored) && $stored !== '' && hash_equals($stored, $value);
        $token = $this->buildCsrfToken($field);
        header('__token__:' . $token);
        if (!$valid) {
            $this->error(__('Token verification error'), '', ['__token__' => $token]);
        }
    }

    /**
     * 删除
     * @param array $ids
     */
    public function del($ids = "")
    {
        if (!$this->request->isPost()) {
            $this->error(__("Invalid parameters"));
        }
        $this->verifyPostToken();
        $ids = $ids ?: $this->request->post("ids");
        if ($ids) {
            \think\facade\Event::listen('upload_delete', function ($params) {
                if ($params['storage'] == 'local') {
                    $publicPath = realpath(root_path() . '/public/uploads');
                    $attachmentFile = realpath(root_path() . '/public' . $params['url']);
                    $publicPath = $publicPath ? rtrim($publicPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR : '';
                    if ($publicPath && $attachmentFile && strpos($attachmentFile, $publicPath) === 0 && is_file($attachmentFile)) {
                        if (!unlink($attachmentFile)) {
                            $this->error('附件文件删除失败');
                        }
                    }
                }
            });
            $ids = array_filter(array_unique(explode(',', $ids)), function ($id) {
                return preg_match('/^\d+$/', (string)$id);
            });
            $attachmentlist = $this->model->where('id', 'in', $ids)->select();
            foreach ($attachmentlist as $attachment) {
                if (!AttachmentModel::where('url', $attachment['url'])->where('storage', $attachment['storage'])->where('id', '<>', $attachment['id'])->find()) {
                    \think\facade\Event::trigger("upload_delete", $attachment);
                }
                $attachment->delete();
            }
            $this->success();
        }
        $this->error(__('Parameter %s can not be empty', 'ids'));
    }

    /**
     * 归类
     */
    public function classify()
    {
        if (!$this->auth->check('general.attachment/edit')) {
            \think\facade\Event::trigger('admin_nopermission', $this);
            $this->error(__('You have no permission'), '');
        }
        if (!$this->request->isPost()) {
            $this->error(__("Invalid parameters"));
        }
        $this->verifyPostToken();
        $category = $this->request->post('category', '');
        $ids = $this->request->post('ids');
        if (!$ids) {
            $this->error(__('Parameter %s can not be empty', 'ids'));
        }
        $categoryList = \app\common\model\Attachment::getCategoryList();
        if ($category && !isset($categoryList[$category])) {
            $this->error(__('Category not found'));
        }
        $category = $category == 'unclassed' ? '' : $category;
        \app\common\model\Attachment::where('id', 'in', $ids)->update(['category' => $category]);
        $this->success();
    }
}
