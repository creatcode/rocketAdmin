<?php

namespace app\admin\library;

use think\console\Input;
use think\helper\Str;

/** 两套 CRUD 命令共用的目标路径计算与只读预览。 */
trait CrudTargets
{
    /** 以控制器实际目录生成视图、语言和脚本路径。 */
    protected function resourcePaths(string $module, array $parts): array
    {
        $parts = array_map([Str::class, 'snake'], $parts);
        $path = strtolower(implode(DIRECTORY_SEPARATOR, $parts));
        $base = app()->getBasePath() . $module . DIRECTORY_SEPARATOR;
        $view = $base . 'view' . DIRECTORY_SEPARATOR . $path . DIRECTORY_SEPARATOR;
        $js = $module === 'tenant' ? 'tenant' : 'backend';
        return [
            array_merge(['view'], $parts), implode('.', $parts),
            app()->getRootPath() . implode(DIRECTORY_SEPARATOR, ['public', 'assets', 'js', $js, $path . '.js']),
            $view . 'add.html', $view . 'edit.html', $view . 'index.html', $view . 'recyclebin.html',
            $base . 'lang' . DIRECTORY_SEPARATOR . 'zh-cn' . DIRECTORY_SEPARATOR . $path . '.php',
        ];
    }

    /** 按控制台实际选项预览相对路径，不写入任何文件。 */
    public function previewFiles(array $argv, string $module, string $prefix): array
    {
        $input = new Input($argv);
        $input->bind($this->getDefinition());
        $table = CrudGuard::baseTable($input->getOption('table'), $prefix);
        $controller = $input->getOption('controller');
        $model = $input->getOption('model') ?: $controller;
        $local = $module === 'tenant' || $input->getOption('local');
        $target = $local ? $module : 'common';
        [, , $controllerFile, $parts] = $this->getControllerData($module, $controller, $table);
        [, , $modelFile] = $this->getModelData($target, $model, $table);
        [, , $validateFile] = $this->getValidateData($target, $model, $table);
        $paths = $this->resourcePaths($module, $parts);
        $files = array_merge([$controllerFile, $modelFile, $validateFile], array_slice($paths, 2));
        $relations = [];
        if (!$input->getOption('delete')) {
            foreach ((array)$input->getOption('relation') as $relation) {
                $name = CrudGuard::baseTable($relation, $prefix);
                [, , $relations[]] = $this->getModelData($target, '', $name);
            }
        }
        $root = str_replace('\\', '/', app()->getRootPath());
        $lines = [];
        foreach (array_unique(array_merge($files, $relations)) as $file) {
            $relative = substr(str_replace('\\', '/', $file), strlen($root));
            $label = (file_exists($file) || is_link($file)) ? '已存在' : '未创建';
            if (in_array($file, $relations, true)) {
                $label .= '，关联模型仅在缺失时生成';
            } elseif (basename($file) === 'recyclebin.html' && !$input->getOption('delete')) {
                $label .= '，仅软删除表生成';
            }
            $lines[] = $relative . '（' . $label . '）';
        }
        if ($input->getOption('menu')) {
            $lines[] = '同步菜单及操作：' . $paths[1];
        }
        return $lines;
    }

    /** 普通模式不能覆盖残留模板、脚本或语言文件。 */
    protected function checkResourceConflicts(array $files): void
    {
        foreach ($files as $file) {
            if (file_exists($file) || is_link($file)) {
                throw new \think\Exception('文件已存在，请先核对生成范围：' . basename($file));
            }
        }
    }
}
