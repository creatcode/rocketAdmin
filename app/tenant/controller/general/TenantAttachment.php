<?php

namespace app\tenant\controller\general;

use app\common\controller\TenantBackend;
use app\tenant\model\TenantAttachment as TenantAttachmentModel;

/**
 * 附件管理
 *
 * @icon   fa fa-circle-o
 * @remark 主要用于管理上传到服务器或第三方存储的数据
 */
class TenantAttachment extends TenantBackend
{
    /** 菜单仅收录本控制器支持的业务操作。 */
    protected const ALLOWED_ACTIONS = ['index', 'select', 'add', 'edit', 'del', 'classify'];


    /** 列表页独立令牌字段，避免与弹窗表单令牌互相覆盖 */
    public const INDEX_TOKEN = '__token_general_tenant_attachment_index__';

    /**
     * @var \app\tenant\model\TenantAttachment
     */
    protected $model = null;

    protected $searchFields = 'id,filename,url';
    protected $noNeedRight = ['classify'];

    public function initialize()
    {
        parent::initialize();
        $this->model = new TenantAttachmentModel;
        $this->view->assign("mimetypeList", TenantAttachmentModel::getMimetypeList());
        $this->view->assign("categoryList", TenantAttachmentModel::getCategoryList());
        $this->assignconfig("categoryList", TenantAttachmentModel::getCategoryList());
    }

    /**
     * 获取当前管理员可操作的附件ID
     *
     * @param array $ids
     * @return array
     */
    protected function getAllowedIds(array $ids)
    {
        return $this->model->where($this->getDataLimitWhere())->whereIn('id', $ids)->column('id');
    }

    /**
     * 查看
     */
    public function index()
    {
        // 设置过滤方法
        $this->request->filter(['strip_tags', 'trim']);
        if ($this->request->isAjax()) {
            $mimetypeQuery = [];
            $filter = $this->request->request('filter', '{}');
            $filterArr = (array)json_decode($filter, true);

            if (isset($filterArr['category']) && $filterArr['category'] == 'unclassed') {
                $filterArr['category'] = ',unclassed';
            }

            if (isset($filterArr['mimetype']) && preg_match("/(\/|\,|\*)/", $filterArr['mimetype'])) {
                $mimetype = $filterArr['mimetype'];
                $filterArr = array_diff_key($filterArr, ['mimetype' => '']);
                $mimetypeQuery = function ($query) use ($mimetype) {
                    $mimetypeArr = array_filter(explode(',', $mimetype));
                    foreach ($mimetypeArr as $item) {
                        $query->whereOr('mimetype', 'like', '%' . str_replace("/*", "/", $item) . '%');
                    }
                };
            }

            $this->request->withGet(array_replace($this->request->get(false), ['filter' => json_encode($filterArr)]));

            list($where, $sort, $order, $offset, $limit) = $this->buildparams();
            $total = $this->model->where($mimetypeQuery)->where($where)->count();
            $list = $this->model
                ->where($mimetypeQuery)
                ->where($where)
                ->order($sort, $order)
                ->limit($offset, $limit)
                ->select();

            $cdnurl = preg_replace("/\/(\w+)\.php$/i", '', $this->request->domain());
            $uploadConfig = $this->view->config['upload'] ?? [];
            foreach ($list as &$v) {
                $v['fullurl'] = ($v['storage'] == 'local' ? $cdnurl : ($uploadConfig['cdnurl'] ?? '')) . $v['url'];
            }
            unset($v);

            return json(["total" => $total, "rows" => $list]);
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
            $this->error();
        }
        return $this->view->fetch();
    }

    /** 附件只允许修改分类和文件名。 */
    protected function preExcludeEditFields(array $params): array
    {
        return array_intersect_key(parent::preExcludeEditFields($params), ['category' => true, 'filename' => true]);
    }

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
        $ids = $ids ? $ids : $this->request->post("ids");
        $ids = array_values(array_unique(array_filter(explode(',', (string)$ids))));
        if ($ids) {
            \think\facade\Event::listen('upload_delete', function ($params) {
                if ($params['storage'] == 'local') {
                    $shopId = $this->auth->getShopId();
                    $publicPath = realpath(public_path() . 'uploads/tenant/' . $shopId);
                    $attachmentFile = realpath(public_path() . ltrim($params['url'], '/\\'));
                    $publicPath = $publicPath ? rtrim($publicPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR : false;
                    if ($publicPath && $attachmentFile && strpos($attachmentFile, $publicPath) === 0 && is_file($attachmentFile)) {
                        if (!unlink($attachmentFile)) {
                            $this->error('附件文件删除失败');
                        }
                    }
                }
            });
            $allowedIds = $this->getAllowedIds($ids);
            if (count($allowedIds) !== count($ids)) {
                $this->error(__('You have no permission'));
            }
            $attachmentlist = $this->model->where('id', 'in', $allowedIds)->select();
            foreach ($attachmentlist as $attachment) {
                \think\facade\Event::trigger("upload_delete", $attachment);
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
        if (!$this->auth->check('general.tenant_attachment/edit')) {
            \think\facade\Event::trigger('tenant_nopermission', $this);
            $this->error(__('You have no permission'), '');
        }
        if (!$this->request->isPost()) {
            $this->error(__("Invalid parameters"));
        }
        $this->verifyPostToken();
        $category = $this->request->post('category', '');
        $ids = $this->request->post('ids');
        $ids = array_values(array_unique(array_filter(explode(',', (string)$ids))));
        if (!$ids) {
            $this->error(__('Parameter %s can not be empty', 'ids'));
        }
        $categoryList = TenantAttachmentModel::getCategoryList();
        if ($category && !isset($categoryList[$category])) {
            $this->error(__('Category not found'));
        }
        $category = $category == 'unclassed' ? '' : $category;
        $allowedIds = $this->getAllowedIds($ids);
        if (count($allowedIds) !== count($ids)) {
            $this->error(__('You have no permission'));
        }
        $this->model->where('id', 'in', $allowedIds)->update(['category' => $category]);
        $this->success();
    }
}
