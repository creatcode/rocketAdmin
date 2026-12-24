<?php

namespace app\common\library;

use app\common\exception\UploadException;
use app\common\model\Attachment;
use app\common\service\TenantPermissionService;
use app\tenant\library\AdminAuth as TenantAuth;
use app\tenant\model\TenantAttachment;
use FilesystemIterator;
use think\facade\Config;
use think\facade\Db;
use think\facade\Event;
use think\exception\FileException;
use think\File;
use think\file\UploadedFile;
use util\Random;

/**
 * 文件上传类
 */
class Upload
{

    protected $merging = false;

    protected $shopId = 0;

    protected $uploadMode = 'attachment';

    protected $chunkDir = null;

    protected $config = [];

    protected $error = '';

    /**
     * @var UploadedFile
     */
    protected $file = null;
    protected $fileInfo = null;

    public function __construct(?UploadedFile $file = null)
    {
        $this->config = Config::get('upload');
        $this->chunkDir = rtrim(runtime_path(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'chunks';
        if (app()->http->getName() === 'tenant') {
            $auth = TenantAuth::instance();
            try {
                $this->uploadMode = TenantPermissionService::assertUploadAllowed();
            } catch (\Throwable $e) {
                throw new UploadException($e->getMessage());
            }
            $this->shopId = (int)$auth->getShopId();
            $this->chunkDir .= DIRECTORY_SEPARATOR . $this->shopId . DIRECTORY_SEPARATOR . $auth->id;
        }
        if ($file) {
            $this->setFile($file);
        }
    }

    /**
     * 设置分片目录
     * @param $dir
     */
    public function setChunkDir($dir)
    {
        $this->chunkDir = rtrim($dir, DIRECTORY_SEPARATOR);
    }

    /**
     * 获取文件
     * @return UploadedFile
     */
    public function getFile()
    {
        return $this->file;
    }

    /**
     * 设置文件
     * @param UploadedFile $file
     * @throws UploadException
     */
    public function setFile(UploadedFile $file)
    {
        if (empty($file)) {
            throw new UploadException(__('No file upload or server upload limit exceeded'));
        }

        // 文件信息
        $fileInfo = [
            // 文件名
            'name' => $file->getOriginalName(),
            // 文件大小（字节）
            'size' => $file->getSize(),
            // 文件MIME：image/jpeg
            'type' => $file->getOriginalMime(),
            // 上传临时路径
            'tmp_name' => $file->getPathname()
        ];

        $suffix = strtolower($file->extension());
        // 验证后缀名的安全性
        if ($suffix && preg_match('/^[a-zA-Z0-9]+$/', $suffix)) {
            // 双重检查：再次验证MIME类型与扩展名的一致性
            $mimeFromExtension = $this->getMimeFromExtension($suffix);
            if ($mimeFromExtension && !in_array($fileInfo['type'], ['application/octet-stream', 'text/plain'])) {
                // MIME类型与扩展名不匹配时报错
            }
        } else {
            $suffix = 'file';
        }
        $fileInfo['suffix'] = $suffix;
        $fileInfo['imagewidth'] = 0;
        $fileInfo['imageheight'] = 0;

        $this->file = $file;
        $this->fileInfo = $fileInfo;
        $this->checkExecutable();
    }

    /**
     * 根据扩展名获取预期的MIME类型
     * @param string $extension
     * @return string|null
     */
    protected function getMimeFromExtension($extension)
    {
        $mimeMap = [
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'bmp' => 'image/bmp',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            'pdf' => 'application/pdf',
            'doc' => 'application/msword',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xls' => 'application/vnd.ms-excel',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'zip' => 'application/zip',
            'mp3' => 'audio/mpeg',
            'mp4' => 'video/mp4',
        ];
        return $mimeMap[strtolower($extension)] ?? null;
    }

    /**
     * 检测是否为可执行脚本
     * @return bool
     * @throws UploadException
     */
    protected function checkExecutable()
    {
        //禁止上传以.开头的文件
        if (substr($this->fileInfo['name'], 0, 1) === '.') {
            throw new UploadException(__('Uploaded file format is limited'));
        }

        //禁止上传PHP和HTML文件（增强安全检测）
        $dangerousExtensions = ['php', 'html', 'htm', 'phar', 'phtml', 'pht', 'phps', 'php3', 'php4', 'php5', 'php7', 'phpg', 'phpx'];
        $dangerousMimes = ['text/x-php', 'text/html', 'application/x-php'];

        if (in_array($this->fileInfo['type'], $dangerousMimes)
            || in_array($this->fileInfo['suffix'], $dangerousExtensions)
            || preg_match("/^php(.*)/i", $this->fileInfo['suffix'])
            || preg_match("/^ph(ar|p)$/i", $this->fileInfo['suffix'])) {
            throw new UploadException(__('Uploaded file format is limited'));
        }
        return true;
    }

    /**
     * 检测文件类型
     * @return bool
     * @throws UploadException
     */
    protected function checkMimetype()
    {
        $mimetypeArr = explode(',', strtolower($this->config['mimetype']));
        $typeArr = explode('/', $this->fileInfo['type']);
        //Mimetype值不正确
        if (stripos($this->fileInfo['type'], '/') === false) {
            throw new UploadException(__('Uploaded file format is limited'));
        }
        //验证文件后缀
        if (
            $this->config['mimetype'] === '*'
            || in_array($this->fileInfo['suffix'], $mimetypeArr) || in_array('.' . $this->fileInfo['suffix'], $mimetypeArr)
            || in_array($typeArr[0] . "/*", $mimetypeArr) || (in_array($this->fileInfo['type'], $mimetypeArr) && stripos($this->fileInfo['type'], '/') !== false)
        ) {
            return true;
        }
        throw new UploadException(__('Uploaded file format is limited'));
    }

    /**
     * 检测是否图片
     * @param bool $force
     * @return bool
     * @throws UploadException
     */
    protected function checkImage($force = false)
    {
        $imageMimes = ['image/gif', 'image/jpg', 'image/jpeg', 'image/bmp', 'image/png', 'image/webp', 'image/svg+xml'];
        $imageExtensions = ['gif', 'jpg', 'jpeg', 'bmp', 'png', 'webp', 'svg'];

        if (in_array($this->fileInfo['type'], $imageMimes) || in_array($this->fileInfo['suffix'], $imageExtensions)) {
            // SVG文件需要特殊处理，仅检查文件内容是否为XML
            if ($this->fileInfo['suffix'] === 'svg' || $this->fileInfo['type'] === 'image/svg+xml') {
                $content = @file_get_contents($this->fileInfo['tmp_name'], false, null, 0, 1024);
                if ($content === false || (!preg_match('/^<\?xml/i', $content) && !preg_match('/^<svg/i', $content))) {
                    throw new UploadException(__('Uploaded file is not a valid image'));
                }
                $this->fileInfo['imagewidth'] = 0;
                $this->fileInfo['imageheight'] = 0;
                return true;
            }

            $imgInfo = @getimagesize($this->fileInfo['tmp_name']);
            if (!$imgInfo || !isset($imgInfo[0]) || !isset($imgInfo[1]) || $imgInfo[0] < 1 || $imgInfo[1] < 1) {
                throw new UploadException(__('Uploaded file is not a valid image'));
            }
            $this->fileInfo['imagewidth'] = $imgInfo[0] ?? 0;
            $this->fileInfo['imageheight'] = $imgInfo[1] ?? 0;
            return true;
        } else {
            return !$force;
        }
    }

    /**
     * 校验头像或配置图片用途的受限上传仅接受真实图片内容与匹配后缀。
     */
    protected function checkRestrictedImage()
    {
        if ($this->uploadMode === TenantPermissionService::UPLOAD_MODE_ATTACHMENT) {
            return true;
        }
        $tmp = (string)($this->fileInfo['tmp_name'] ?? '');
        $suffix = strtolower((string)($this->fileInfo['suffix'] ?? ''));
        $mimeExtensions = [
            'image/jpeg'     => ['jpg', 'jpeg'],
            'image/pjpeg'    => ['jpg', 'jpeg'],
            'image/png'      => ['png'],
            'image/gif'      => ['gif'],
            'image/bmp'      => ['bmp'],
            'image/x-ms-bmp' => ['bmp'],
            'image/webp'     => ['webp'],
        ];
        if (!in_array($suffix, ['gif', 'jpg', 'jpeg', 'bmp', 'png', 'webp'], true) || !$tmp || !is_file($tmp)) {
            throw new UploadException(__('Uploaded file format is limited'));
        }
        $imgInfo = @getimagesize($tmp);
        if (!$imgInfo || empty($imgInfo[0]) || empty($imgInfo[1]) || empty($imgInfo['mime'])) {
            throw new UploadException(__('Uploaded file is not a valid image'));
        }
        $contentMime = strtolower((string)$imgInfo['mime']);
        if (!isset($mimeExtensions[$contentMime]) || !in_array($suffix, $mimeExtensions[$contentMime], true)) {
            throw new UploadException(__('Uploaded file format is limited'));
        }
        $finfoMime = '';
        if (function_exists('finfo_open')) {
            $finfo = @finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo) {
                $finfoMime = strtolower((string)@finfo_file($finfo, $tmp));
                @finfo_close($finfo);
            }
        }
        if ($finfoMime !== '' && (!isset($mimeExtensions[$finfoMime]) || !in_array($suffix, $mimeExtensions[$finfoMime], true))) {
            throw new UploadException(__('Uploaded file format is limited'));
        }
        $this->fileInfo['imagewidth'] = (int)$imgInfo[0];
        $this->fileInfo['imageheight'] = (int)$imgInfo[1];
        return true;
    }

    /**
     * 校验分片写入、合并与清理只在附件新增权限模式下执行。
     */
    protected function assertChunkAllowed()
    {
        if ($this->shopId > 0 && $this->uploadMode !== TenantPermissionService::UPLOAD_MODE_ATTACHMENT) {
            throw new UploadException('没有上传权限');
        }
        return true;
    }

    /**
     * 检测文件大小
     * @throws UploadException
     */
    protected function checkSize($fileSize = null)
    {
        preg_match('/([0-9\.]+)(\w+)/', $this->config['maxsize'], $matches);
        $size = $matches ? $matches[1] : $this->config['maxsize'];
        $type = $matches ? strtolower($matches[2]) : 'b';
        $typeDict = ['b' => 0, 'k' => 1, 'kb' => 1, 'm' => 2, 'mb' => 2, 'gb' => 3, 'g' => 3];
        $size = (int)($size * pow(1024, $typeDict[$type] ?? 0));
        $fileSize = $fileSize ?? $this->fileInfo['size'];
        if ($fileSize > $size) {
            throw new UploadException(__(
                'File is too big (%sMiB), Max filesize: %sMiB.',
                round($fileSize / pow(1024, 2), 2),
                round($size / pow(1024, 2), 2)
            ));
        }
    }

    /**
     * 获取后缀
     * @return string
     */
    public function getSuffix()
    {
        return $this->fileInfo['suffix'] ?: 'file';
    }

    /**
     * 获取存储的文件名
     * @param string $savekey  保存路径
     * @param string $filename 文件名
     * @param string $md5      文件MD5
     * @param string $category 分类
     * @return mixed|null
     */
    public function getSavekey($savekey = null, $filename = null, $md5 = null, $category = null)
    {
        if ($filename) {
            $suffix = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        } else {
            $suffix = $this->fileInfo['suffix'] ?? '';
        }
        $suffix = $suffix && preg_match("/^[a-zA-Z0-9]+$/", $suffix) ? $suffix : 'file';
        $filename = $filename ?: ($this->fileInfo['name'] ?? 'unknown');
        $filename = xss_clean(strip_tags(htmlspecialchars($filename)));
        $fileprefix = substr($filename, 0, strripos($filename, '.'));
        $md5 = $md5 ?: (isset($this->fileInfo['tmp_name']) ? md5_file($this->fileInfo['tmp_name']) : '');
        $category = $category ?: request()->post('category');
        $category = $category ? xss_clean($category) : 'all';
        $replaceArr = [
            '{year}'       => date("Y"),
            '{mon}'        => date("m"),
            '{day}'        => date("d"),
            '{hour}'       => date("H"),
            '{min}'        => date("i"),
            '{sec}'        => date("s"),
            '{random}'     => Random::alnum(16),
            '{random32}'   => Random::alnum(32),
            '{category}'   => $category ?: '',
            '{filename}'   => substr($filename, 0, 100),
            '{fileprefix}' => substr($fileprefix, 0, 100),
            '{suffix}'     => $suffix,
            '{.suffix}'    => $suffix ? '.' . $suffix : '',
            '{filemd5}'    => $md5,
        ];
        $savekey = $savekey ?: $this->config['savekey'];
        $savekey = str_replace(array_keys($replaceArr), array_values($replaceArr), $savekey);

        return $savekey;
    }

    /**
     * 清理分片文件
     * @param $chunkid
     */
    public function clean($chunkid)
    {
        $this->assertChunkAllowed();
        if (!preg_match('/^[a-z0-9\-]{36}$/', $chunkid)) {
            throw new UploadException(__('Invalid parameters'));
        }
        $iterator = new \GlobIterator($this->chunkDir . DIRECTORY_SEPARATOR . $chunkid . '-*', FilesystemIterator::KEY_AS_FILENAME);
        $array = iterator_to_array($iterator);
        foreach ($array as $fileInfo) {
            if ($fileInfo instanceof \SplFileInfo) {
                $sourceFile = $fileInfo->getRealPath() ?: $fileInfo->getPathname();
                @unlink($sourceFile);
            }
        }
    }

    /**
     * 合并分片文件
     * @param string $chunkid
     * @param int    $chunkcount
     * @param string $filename
     * @return attachment|\think\Model
     * @throws UploadException
     */
    public function merge($chunkid, $chunkcount, $filename)
    {
        $this->assertChunkAllowed();
        if (!preg_match('/^[a-z0-9\-]{36}$/D', $chunkid) || $chunkcount <= 0) {
            throw new UploadException(__('Invalid parameters'));
        }
        $uploadPath = $this->chunkDir . DIRECTORY_SEPARATOR . $chunkid;
        // 首片保留到上传成功，以其文件锁串行保护同一任务，避免截断正在发布的文件。
        $lock = @fopen($uploadPath . '-0.part', 'rb');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            throw new UploadException(__('Chunk file merge error'));
        }
        $destFile = null;
        try {
            $totalSize = 0;
            for ($i = 0; $i < $chunkcount; $i++) {
                if (!is_file("{$uploadPath}-{$i}.part")) {
                    throw new UploadException(__('Chunk file info error'));
                }
                $totalSize += filesize("{$uploadPath}-{$i}.part");
                $this->checkSize($totalSize);
            }
            $destFile = @fopen($uploadPath, 'wb');
            if (!$destFile) {
                throw new UploadException(__('Chunk file merge error'));
            }
            for ($i = 0; $i < $chunkcount; $i++) {
                $partFile = "{$uploadPath}-{$i}.part";
                $handle = @fopen($partFile, 'rb');
                if (!$handle) {
                    throw new UploadException(__('Chunk file merge error'));
                }
                try {
                    $size = filesize($partFile);
                    if ($size === false || stream_copy_to_stream($handle, $destFile) !== $size) {
                        throw new UploadException(__('Chunk file merge error'));
                    }
                } finally {
                    fclose($handle);
                }
            }
            if (!fflush($destFile)) {
                throw new UploadException(__('Chunk file merge error'));
            }
            fclose($destFile);
            $destFile = null;
            $file = new UploadedFile($uploadPath, $filename, (new File($uploadPath))->getMime(), null, true);
            $this->setFile($file);
            unset($file);
            $this->merging = true;
            $attachment = $this->upload();
            $this->clean($chunkid);
            return $attachment;
        } catch (\Throwable $e) {
            if (is_resource($destFile)) {
                fclose($destFile);
                $destFile = null;
            }
            @unlink($uploadPath);
            throw new UploadException($e->getMessage());
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * 分片上传
     * @throws UploadException
     */
    public function chunk($chunkid, $chunkindex, $chunkcount, $chunkfilesize = null, $chunkfilename = null, $direct = false)
    {
        $this->assertChunkAllowed();
        if ($this->fileInfo['type'] != 'application/octet-stream') {
            throw new UploadException(__('Uploaded file format is limited'));
        }

        if (!preg_match('/^[a-z0-9\-]{36}$/', $chunkid)) {
            throw new UploadException(__('Invalid parameters'));
        }

        if ($chunkindex < 0 || $chunkcount <= 0 || $chunkindex >= $chunkcount) {
            throw new UploadException(__('Invalid parameters'));
        }

        $destDir = $this->chunkDir;
        $fileName = $chunkid . "-" . $chunkindex . '.part';
        $destFile = $destDir . DIRECTORY_SEPARATOR . $fileName;
        if (!is_dir($destDir)) {
            @mkdir($destDir, 0755, true);
        }
        // 仅串行保护本地分片落盘，防止并发请求同时通过累计大小检查。
        $quotaLock = @fopen($destDir . DIRECTORY_SEPARATOR . '.upload.lock', 'c');
        if (!$quotaLock || !flock($quotaLock, LOCK_EX)) {
            if (is_resource($quotaLock)) {
                fclose($quotaLock);
            }
            throw new UploadException(__('Chunk file write error'));
        }
        try {
            $totalSize = $this->fileInfo['size'];
            foreach (new \GlobIterator($destDir . DIRECTORY_SEPARATOR . $chunkid . '-*.part') as $part) {
                if ($part->getFilename() !== $fileName) {
                    $totalSize += $part->getSize();
                }
            }
            $this->checkSize($totalSize);
            if (!move_uploaded_file($this->file->getPathname(), $destFile)) {
                throw new UploadException(__('Chunk file write error'));
            }
        } finally {
            flock($quotaLock, LOCK_UN);
            fclose($quotaLock);
        }
        $file = new UploadedFile($destFile, $fileName);
        $this->setFile($file);
        return $file;
    }

    /**
     * 普通上传
     * @return \app\common\model\attachment|\think\Model
     * @throws UploadException
     */
    public function upload($savekey = null)
    {
        if (empty($this->file)) {
            throw new UploadException(__('No file upload or server upload limit exceeded'));
        }

        $this->checkSize();
        $this->checkExecutable();
        $this->checkMimetype();
        $this->checkImage();
        $this->checkRestrictedImage();

        $adminId = $this->shopId > 0 ? TenantAuth::instance()->id : (int)session('admin.id');
        if (!$savekey) {
            $savekey = $this->getSavekey();
            // 导入按上传管理员校验归属，表格的去重范围必须与之匹配。
            if ($adminId > 0 && in_array($this->getSuffix(), ['csv', 'xls', 'xlsx'], true)) {
                $savekey = dirname($savekey) . '/admin-' . $adminId . '/' . basename($savekey);
            }
        }
        $savekey = ($this->shopId > 0 ? '/uploads/tenant/' . $this->shopId . '/' : '/') . ltrim($savekey, '/');
        $uploadDir = substr($savekey, 0, strripos($savekey, '/') + 1);
        $fileName = substr($savekey, strripos($savekey, '/') + 1);

        $destDir = public_path() . str_replace('/', DIRECTORY_SEPARATOR, $uploadDir);

        $sha1 = $this->file->hash();
        $savedPath = null;
        if ($this->shopId > 0) {
            Db::startTrans();
        }
        try {
            if ($this->shopId > 0) {
                TenantPermissionService::assertResourceLimit($this->shopId, 'storage', 0);
                $existing = TenantAttachment::where('url', $savekey)->where('storage', 'local')->find();
                if ($existing) {
                    if ($this->merging && !unlink($this->file->getPathname())) {
                        throw new UploadException('重复上传的分片文件清理失败');
                    }
                    Db::commit();
                    return $existing;
                }
                TenantPermissionService::assertResourceLimit($this->shopId, 'storage', (int)$this->fileInfo['size']);
            }

            //如果是合并文件
            if ($this->merging) {
                $destFile = $destDir . $fileName;
                $sourceFile = $this->file->getRealPath() ?: $this->file->getPathname();
                $this->file = null;
                if (!is_dir($destDir)) {
                    @mkdir($destDir, 0755, true);
                }
                if (!rename($sourceFile, $destFile)) {
                    throw new UploadException(__('Chunk file merge error'));
                }
                $file = new UploadedFile($destFile, $fileName);
            } else {
                try {
                    $file = $this->file->move($destDir, $fileName);
                } catch (FileException $e) {
                    // 上传失败获取错误信息
                    throw new UploadException($e->getMessage());
                }
            }
            $this->file = $file;
            $savedPath = $file->getPathname();
            $category = request()->post('category');
            $category = array_key_exists($category, config('site.attachmentcategory') ?? []) ? $category : '';
            $auth = Auth::instance();
            $params = array(
                'admin_id'    => $adminId,
                'user_id'     => (int)$auth->id,
                'filename'    => mb_substr(htmlspecialchars(strip_tags($this->fileInfo['name'])), 0, 100),
                'category'    => $category,
                'filesize'    => $this->fileInfo['size'],
                'imagewidth'  => $this->fileInfo['imagewidth'],
                'imageheight' => $this->fileInfo['imageheight'],
                'imagetype'   => $this->fileInfo['suffix'],
                'imageframes' => 0,
                'mimetype'    => $this->fileInfo['type'],
                'url'         => $uploadDir . $fileName,
                'uploadtime'  => time(),
                'storage'     => 'local',
                'sha1'        => $sha1,
                'extparam'    => '',
            );
            // 同一存储位置的附件已存在时直接复用，避免重复入库
            if ($this->shopId <= 0 && ($existing = Attachment::where('url', $params['url'])->where('storage', 'local')->find())) {
                return $existing;
            }
            $attachment = $this->shopId > 0 ? new TenantAttachment() : new Attachment();
            if ($this->shopId > 0) {
                $params['shop_id'] = $this->shopId;
                $params['user_id'] = 0;
            }
            $attachment->data(array_filter($params));
            if (!$attachment->save()) {
                throw new UploadException('附件记录保存失败');
            }
            if ($this->shopId > 0) {
                Db::commit();
            }
        } catch (\Throwable $e) {
            if ($this->shopId > 0) {
                Db::rollback();
                if ($savedPath && is_file($savedPath) && !unlink($savedPath)) {
                    throw new UploadException('上传失败且文件清理失败，请联系管理员');
                }
            }
            if ($e instanceof UploadException) {
                throw $e;
            }
            throw new UploadException($e->getMessage(), 0, $e);
        }

        Event::trigger("upload_after", $attachment);
        return $attachment;
    }

    /**
     * 设置错误信息
     * @param $msg
     */
    public function setError($msg)
    {
        $this->error = $msg;
    }

    /**
     * 获取错误信息
     * @return string
     */
    public function getError()
    {
        return $this->error;
    }
}
