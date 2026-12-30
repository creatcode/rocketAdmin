<?php

namespace app\admin\tenantcommand;

use ReflectionClass;
use think\helper\Str;
use ReflectionMethod;
use app\admin\model\TenantAuthRule as AuthRule;
use app\common\service\TenantPermissionService;
use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\console\input\Option;
use think\Exception;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;

class Menu extends Command
{
    protected $model = null;

    protected function configure()
    {
        $this->setName('tenant:menu')
            ->addOption('controller', 'c', Option::VALUE_REQUIRED | Option::VALUE_IS_ARRAY, 'controller name,use \'all-controller\' when build all menu', null)
            ->addOption('delete', 'd', Option::VALUE_OPTIONAL, 'delete the specified menu', '')
            ->addOption('force', 'f', Option::VALUE_OPTIONAL, 'force delete menu,without tips', null)
            ->addOption('equal', 'e', Option::VALUE_OPTIONAL, 'the controller must be equal', null)
            ->setDescription('Build auth menu from controller');
    }

    /**
     * 生成或删除租户控制器权限菜单
     * @param Input $input 命令输入
     * @param Output $output 命令输出
     * @return void
     */
    protected function execute(Input $input, Output $output)
    {
        $this->model = new AuthRule();
        $runtime = app()->getRuntimePath();
        if (!is_dir($runtime) && !@mkdir($runtime, 0755, true) && !is_dir($runtime)) {
            throw new Exception('无法创建菜单生成运行目录');
        }
        $modulePath = app()->getBasePath() . 'tenant' . DIRECTORY_SEPARATOR;
        $controller = $input->getOption('controller') ?: '';
        if (!$controller) {
            throw new Exception("please input controller name");
        }
        $force = $input->getOption('force');
        $delete = $input->getOption('delete');
        $equal = $input->getOption('equal');

        if ($delete) {
            if (in_array('all-controller', $controller)) {
                throw new Exception("could not delete all menu");
            }
            $ids = [];
            $list = $this->model->where(function ($query) use ($controller, $equal) {
                foreach ($controller as $item) {
                    $controllerArr = explode('/', str_replace(['.', '\\'], '/', $item));
                    $item = implode('.', array_map([Str::class, 'snake'], $controllerArr));
                    $query->whereOr('name', '=', $item);
                    if (!$equal) {
                        // 只匹配本控制器下的操作，避免连带删除同名前缀的其他控制器。
                        $pattern = str_replace(['_', '%'], ['\\_', '\\%'], $item);
                        $query->whereOr('name', 'like', $pattern . '/%');
                    }
                }
            })->select();
            foreach ($list as $v) {
                $output->warning($v->name);
                $ids[] = $v->id;
            }
            if (!$ids) {
                throw new Exception("There is no menu to delete");
            }
            if (!$force) {
                $output->info("Are you sure you want to delete all those menu?  Type 'yes' to continue: ");
                $line = fgets(defined('STDIN') ? STDIN : fopen('php://stdin', 'r'));
                if (trim($line) != 'yes') {
                    throw new Exception("Operation is aborted!");
                }
            }
            TenantPermissionService::deleteUnusedRules($ids);

            Cache::delete('__tenant_menu__');
            $output->info("Delete Successed");
            return;
        }

        if (!in_array('all-controller', $controller)) {
            foreach ($controller as $item) {
                Db::transaction(function () use ($item) {
                    $this->importRule($item);
                });
            }
        } else {
            $authRuleList = AuthRule::select();
            $backup = json_encode($authRuleList->toArray(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if (file_put_contents(app()->getRuntimePath() . 'tenant_authrule.json', $backup) === false) {
                throw new Exception('租户权限规则备份失败');
            }
            // 更新已有节点并保留主键，避免套餐、角色授权及增值授权关联失效。
            $controllerDir = $modulePath . 'controller' . DIRECTORY_SEPARATOR;
            $controllers = $this->scandir($controllerDir);
            Db::transaction(function () use ($controllers) {
                $this->import($controllers);
            });
        }
        Cache::delete("__tenant_menu__");
        $output->info("Build Successed!");
    }

    public function scandir($dir)
    {
        $result = [];
        $cdir = scandir($dir);
        foreach ($cdir as $value) {
            if (!in_array($value, [".", ".."])) {
                if (is_dir($dir . DIRECTORY_SEPARATOR . $value)) {
                    $result[$value] = $this->scandir($dir . DIRECTORY_SEPARATOR . $value);
                } else {
                    $result[] = $value;
                }
            }
        }
        return $result;
    }

    public function import($dirarr, $parentdir = [])
    {
        $menuarr = [];
        foreach ($dirarr as $k => $v) {
            if (is_array($v)) {
                $nowparentdir = array_merge($parentdir, [$k]);
                $this->import($v, $nowparentdir);
            } else {
                if (!preg_match('/^(\w+)\.php$/', $v, $matchone)) {
                    continue;
                }
                $controller = ($parentdir ? implode('/', $parentdir) . '/' : '') . $matchone[1];
                $this->importRule($controller);
            }
        }

        return $menuarr;
    }

    /**
     * 读取租户控制器并更新权限节点
     * @param string $controller 控制器路径
     * @return void
     */
    protected function importRule($controller)
    {
        $controllerArr = explode('/', str_replace(['.', '\\'], '/', $controller));
        $key = count($controllerArr) - 1;
        $controllerArr[$key] = Str::studly($controllerArr[$key]);
        $controllerPath = implode('/', array_map([Str::class, 'snake'], $controllerArr));
        if (TenantPermissionService::isRuleHardDeniedForNormalShop($controllerPath)) {
            return;
        }
        $classSuffix = Config::get('route.controller_suffix') ? ucfirst(Config::get('route.controller_layer')) : '';

        $pathArr = $controllerArr;
        array_unshift($pathArr, '', 'app', 'tenant', 'controller');
        $classFile = app()->getRootPath() . implode(DIRECTORY_SEPARATOR, $pathArr) . $classSuffix . ".php";
        // 优先读取现有目录，未找到时按 CRUD 的下划线目录规则定位。
        if (!is_file($classFile)) {
            $controllerArr = array_merge(array_map([Str::class, 'snake'], array_slice($controllerArr, 0, $key)), [$controllerArr[$key]]);
            $classFile = app()->getBasePath() . 'tenant' . DIRECTORY_SEPARATOR . 'controller' . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $controllerArr) . $classSuffix . '.php';
        }
        if (!is_file($classFile)) {
            throw new Exception("controller file not found: {$classFile}");
        }

        $classContent = file_get_contents($classFile);
        $uniqueName = uniqid("FastAdmin") . $classSuffix;
        $classContent = str_replace("class " . $controllerArr[$key] . $classSuffix . " ", 'class ' . $uniqueName . ' ', $classContent);
        $classContent = preg_replace("/namespace\s(.*);/", 'namespace ' . __NAMESPACE__ . ";", $classContent);

        $tempClassFile = app()->getRuntimePath() . $uniqueName . '.php';
        if (file_put_contents($tempClassFile, $classContent) === false) {
            throw new Exception('临时控制器文件写入失败');
        }
        $className = "\\app\\admin\\tenantcommand\\" . $uniqueName;

        register_shutdown_function(function () use ($tempClassFile) {
            if ($tempClassFile) {
                @unlink($tempClassFile);
            }
        });
        require_once $tempClassFile;

        $reflector = new ReflectionClass($className);
        $methods = $reflector->getMethods(ReflectionMethod::IS_PUBLIC);
        $classComment = $reflector->getDocComment() ?: '';

        $softDeleteMethods = ['destroy', 'restore', 'recyclebin'];
        $withSofeDelete = false;
        $modelRegexArr = ["/\\\$this\->model\s*=\s*model\(['|\"](\w+)['|\"]\);/", "/\\\$this\->model\s*=\s*new\s+([a-zA-Z\\\]+);/"];
        $modelRegex = preg_match($modelRegexArr[0], $classContent) ? $modelRegexArr[0] : $modelRegexArr[1];
        preg_match_all($modelRegex, $classContent, $matches);
        if (isset($matches[1][0]) && $matches[1][0]) {
            $modelClass = $this->resolveModelClass($matches[1][0], $classContent);
            if (!$modelClass) {
                throw new Exception("model class not found: {$matches[1][0]}");
            }
            if (in_array('trashed', get_class_methods($modelClass), true)) {
                $withSofeDelete = true;
            }
        }

        if ($classComment && stripos($classComment, "@internal") !== false) {
            return;
        }

        preg_match_all('#(@.*?)\n#s', $classComment, $annotations);
        $controllerIcon = 'fa fa-circle-o';
        $controllerRemark = '';
        if (isset($annotations[1])) {
            foreach ($annotations[1] as $tag) {
                if (stripos($tag, '@icon') !== false) {
                    $controllerIcon = substr($tag, stripos($tag, ' ') + 1);
                }
                if (stripos($tag, '@remark') !== false) {
                    $controllerRemark = substr($tag, stripos($tag, ' ') + 1);
                }
            }
        }
        $controllerTitle = $classComment ? trim(preg_replace(
            ['/^\/\*\*(.*)[\n\r\t]/u', '/[\s]+\*\//u', '/\*\s@(.*)/u', '/[\s|\*]+/u'],
            '',
            $classComment
        )) : '';

        \think\facade\Lang::load(app()->getBasePath() . 'tenant' . DIRECTORY_SEPARATOR . 'lang' . DIRECTORY_SEPARATOR . 'zh-cn.php');

        $pid = 0;
        foreach ($controllerArr as $k => $v) {
            $key = $k + 1;
            $controllerNameArr = array_slice($controllerArr, 0, $key);
            $controllerNameArr = array_map([Str::class, 'snake'], $controllerNameArr);
            $name = implode('.', $controllerNameArr);
            if (TenantPermissionService::isRuleHardDeniedForNormalShop($name)) {
                continue;
            }

            $title = (!isset($controllerArr[$key]) ? $controllerTitle : '');
            $icon = (!isset($controllerArr[$key]) ? $controllerIcon : 'fa fa-list');
            $remark = (!isset($controllerArr[$key]) ? $controllerRemark : '');
            $title = $title ? $title : $v;
            // 按别名规则查找已有记录，兼容旧节点名并保留角色与套餐关联主键。
            $rulemodel = $this->findRuleByName($name, false);
            if ($rulemodel && $rulemodel['name'] !== $name) {
                $rulemodel->save(['name' => $name]);
            }
            if (!$rulemodel) {
                $this->model->insert([
                    'pid'    => $pid,
                    'name'   => $name,
                    'title'  => $title,
                    'icon'   => $icon,
                    'remark' => $remark,
                    'ismenu' => 1,
                    'status' => 'normal',
                ]);
                $pid = $this->model->getLastInsID();
            } else {
                $pid = $rulemodel->id;
            }
        }

        $ruleArr = [];
        $allowed = $reflector->getConstant('ALLOWED_ACTIONS');
        foreach ($methods as $m => $n) {
            if ($n->isStatic() || (is_array($allowed) && !in_array(strtolower($n->name), $allowed, true))) {
                continue;
            }
            if (substr($n->name, 0, 2) == '__' || $n->name == 'initialize') {
                continue;
            }
            if (!$withSofeDelete && in_array($n->name, $softDeleteMethods)) {
                continue;
            }
            if (!preg_match('/^(\w+)' . Config::get('route.action_suffix') . '/', $n->name, $matchtwo)) {
                unset($methods[$m]);
                continue;
            }

            $comment = $reflector->getMethod($n->name)->getDocComment();
            if ($comment && stripos($comment, "@internal") !== false) {
                continue;
            }
            $comment = $comment ? preg_replace(
                ['/^\/\*\*(.*)[\n\r\t]/u', '/[\s]+\*\//u', '/\*\s@(.*)/u', '/[\s|\*]+/u'],
                '',
                $comment
            ) : '';
            $title = $comment ? $comment : ucfirst($n->name);
            if (TenantPermissionService::isRuleHardDeniedForNormalShop($name . '/' . strtolower($n->name))) {
                continue;
            }

            $actionName = $name . "/" . strtolower($n->name);
            $id = $this->getAuthRulePK($actionName, true);
            $rule = [
                'id'     => $id,
                'pid'    => $pid,
                'name'   => $actionName,
                'icon'   => 'fa fa-circle-o',
                'title'  => $title,
                'ismenu' => 0,
            ];
            // 仅新增动作初始化状态，已有动作保留原有状态（含 hidden）。
            if (!$id) {
                $rule['status'] = 'normal';
            }
            $ruleArr[] = $rule;
        }

        // 重复生成时更新已有动作节点，保留授权引用的主键。
        $this->model->saveAll($ruleArr);
    }

    /**
     * 按规则名称或兼容别名查找已有动作节点主键。
     *
     * @param string $name 规则名称
     * @param bool $isAction 是否为方法动作节点
     * @return int|null
     */
    protected function getAuthRulePK($name, $isAction = true)
    {
        if (!empty($name)) {
            $rule = $this->findRuleByName($name, $isAction);
            return $rule ? $rule->id : null;
        }
        return null;
    }

    /**
     * 按点号、斜杠及旧模块别名查找已有规则记录，优先精确匹配当前名称。
     *
     * @param string $name 规则名称
     * @param bool $isAction 是否为方法动作节点
     * @return \app\admin\model\TenantAuthRule|null
     */
    protected function findRuleByName($name, $isAction = false)
    {
        foreach ($this->getRuleNameCandidates($name, $isAction) as $candidate) {
            $rule = $this->model->where('name', $candidate)->find();
            if ($rule) {
                return $rule;
            }
        }
        return null;
    }

    /**
     * 生成规则名称候选集，覆盖历史斜杠命名及租户模块别名映射。
     *
     * @param string $name 规则名称
     * @param bool $isAction 是否为方法动作节点
     * @return array
     */
    protected function getRuleNameCandidates($name, $isAction = false)
    {
        $name = strtolower(trim((string)$name));
        $normalized = str_replace('.', '/', $name);
        $candidates = [$name, $normalized];
        $auth = new \app\tenant\library\AdminAuth();
        foreach ($auth->getRuleNameAliases($normalized) as $alias) {
            $alias = strtolower(trim((string)$alias));
            if ($alias === '') {
                continue;
            }
            $candidates[] = $alias;
            if ($isAction) {
                $actionPos = strrpos($alias, '/');
                if ($actionPos !== false) {
                    $candidates[] = str_replace('/', '.', substr($alias, 0, $actionPos)) . substr($alias, $actionPos);
                }
            } else {
                $candidates[] = str_replace('/', '.', $alias);
            }
        }
        return array_values(array_unique(array_filter($candidates, static function ($candidate) {
            return $candidate !== '';
        })));
    }

    /**
     * 解析控制器中的模型类与导入别名，兼容租户及公共模型命名空间。
     *
     * @param string $name 模型名称或别名
     * @param string $classContent 控制器源码
     * @return string|null
     */
    protected function resolveModelClass($name, $classContent)
    {
        $name = trim((string)$name, '\\');
        if (class_exists('\\' . $name)) {
            return '\\' . $name;
        }
        if (preg_match_all('/^use\s+([^;]+);/mi', $classContent, $uses)) {
            foreach ($uses[1] as $use) {
                $use = trim($use);
                if (stripos($use, ' as ') !== false) {
                    [$class, $alias] = preg_split('/\s+as\s+/i', $use);
                } else {
                    $class = $use;
                    $parts = explode('\\', $class);
                    $alias = end($parts);
                }
                if (strcasecmp($alias, $name) === 0 && class_exists('\\' . ltrim($class, '\\'))) {
                    return '\\' . ltrim($class, '\\');
                }
            }
        }
        foreach (["\\app\\tenant\\model\\{$name}", "\\app\\common\\model\\{$name}"] as $candidate) {
            if (class_exists($candidate)) {
                return $candidate;
            }
        }
        return null;
    }
}
