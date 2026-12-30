<?php
// 运行：对应版本 PHP tests/addon-policy/run.php。仅在独立临时目录启动框架。
use app\admin\service\AddonPolicy;
use PhpZip\ZipFile;
use think\console\Input;
use think\console\Output;

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
// 用两个模拟发送方通过真实的 easyaddons 类查找和框架事件调度。
class DeliveryFixture
{
    public static $result;
    public static $calls = [];

    /** 模拟短信发送。 */
    public function smsSend(&$params)
    {
        self::$calls[] = 'sms';
        return self::$result;
    }

    /** 模拟邮件发送。 */
    public function emsSend(&$params)
    {
        self::$calls[] = 'ems';
        return self::$result;
    }

    /** 模拟短信通知。 */
    public function smsNotice(&$params)
    {
        self::$calls[] = 'sms_notice';
        return self::$result;
    }

    /** 模拟邮件通知。 */
    public function emsNotice(&$params)
    {
        self::$calls[] = 'ems_notice';
        return self::$result;
    }

    /** 模拟普通插件引用修改文本。 */
    public function viewFilter(&$text)
    {
        $text .= 'A';
        return false;
    }
}

class SecondFixture
{
    /** 第一个发送方未处理时发送。 */
    public function smsSend(&$params)
    {
        DeliveryFixture::$calls[] = 'second';
        return true;
    }

    /** 检查普通插件链的执行顺序。 */
    public function viewFilter(&$text)
    {
        $text .= 'B';
    }
}

class_alias(DeliveryFixture::class, 'addons\testsender\Testsender');
class_alias(SecondFixture::class, 'addons\testsecond\Testsecond');

$tmp = __DIR__ . '/sandbox-' . bin2hex(random_bytes(8));
if (!mkdir($tmp)) {
    throw new RuntimeException('无法创建测试目录');
}
register_shutdown_function(static function () use ($tmp) {
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        if ($item->isDir() && !$item->isLink()) {
            rmdir($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }
    rmdir($tmp);
});
$count = 0;
$check = static function ($condition, $message) use (&$count) {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    ++$count;
};
try {
    mkdir($tmp . '/app');
    mkdir($tmp . '/vendor');
    copy($root . '/app/service.php', $tmp . '/app/service.php');
    file_put_contents($tmp . '/vendor/services.php', '<?php return [\creatcode\easyaddons\AddonService::class];');
    $app = new think\App($tmp);
    $app->config->set(['default' => 'file', 'stores' => ['file' => ['type' => 'File', 'path' => $tmp . '/cache/']]], 'cache');
    $app->config->set(['hooks' => [
        'sms_send' => 'testsender, testsender, testsecond',
        'ems_send' => ['testsender'],
        'sms_notice' => ['testsender'],
        'ems_notice' => ['testsender'],
        'view_filter' => ['testsender', 'testsecond'],
    ]], 'addons');
    $app->initialize();
    foreach ([false, true, null] as $status) {
        DeliveryFixture::$result = $status;
        DeliveryFixture::$calls = [];
        $check(think\facade\Event::trigger('sms_send', new stdClass(), true) === ($status !== false), '短信发送结果错误');
        $check(DeliveryFixture::$calls === ($status === null ? ['sms', 'second'] : ['sms']), '短信发送顺序错误或重复发送');
        $check(think\facade\Event::trigger('ems_send', new stdClass(), true) === (bool)$status, '邮件发送结果错误');
        $check(app\common\library\Sms::notice('test', 'test') === (bool)$status, '短信通知结果错误');
        $check(app\common\library\Ems::notice('test', 'test') === (bool)$status, '邮件通知结果错误');
        $check(array_slice(DeliveryFixture::$calls, -3) === ['ems', 'sms_notice', 'ems_notice'], '发送事件未被正确调用');
    }
    $check(think\facade\Event::trigger('view_filter', 'text', true) === 'textAB', '普通钩子未保留引用修改');
    $console = new think\Console($app);
    $check($app->getService(creatcode\easyaddons\AddonService::class) instanceof app\common\service\AddonService, '插件服务未复用');
    foreach (['addon' => app\admin\command\Addon::class, 'tenant:addon' => app\admin\tenantcommand\Addon::class] as $id => $class) {
        $command = $console->getCommand($id);
        $check(get_class($command) === $class, $id . ' 注册类型不符');
        // 只调用输入初始化，绝不执行插件生命周期。
        $initialize = new ReflectionMethod($command, 'initialize');
        $initialize->setAccessible(true);
        foreach (['command', 'COMMAND', 'addons' . DIRECTORY_SEPARATOR . 'Command', 'command2', 'demo', ''] as $name) {
            $input = new Input(['--name=' . $name, '--action=refresh']);
            $input->bind($command->getDefinition());
            try {
                $initialize->invoke($command, $input, new Output('buffer'));
                $allowed = true;
            } catch (InvalidArgumentException $e) {
                $allowed = false;
            }
            $check($allowed === in_array($name, ['command2', 'demo', ''], true), $id . ' 名称判断错误 ' . $name);
        }
    }
    foreach (['command', 'CoMmaNd', [], null, '../bad', "command\n"] as $name) {
        $check(!AddonPolicy::allows($name), '非法名称未拒绝');
    }
    foreach ([['command', null, false], ['Command', 'demo', false], ['demo', 'other', false], ['demo', 'demo', true], ['demo', null, true]] as $i => [$name, $expected, $want]) {
        $path = $tmp . '/' . $i . '.zip';
        $zip = new ZipFile();
        $zip->addFromString('info.ini', 'name = "' . $name . '"')->saveAsFile($path);
        $zip->close();
        try {
            AddonPolicy::checkPackage($path, $expected);
            $ok = true;
        } catch (InvalidArgumentException $e) {
            $ok = false;
        }
        $check($ok === $want, '安装包标识检查错误 ' . $i);
    }
    echo "addon-policy: {$count} passed\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
