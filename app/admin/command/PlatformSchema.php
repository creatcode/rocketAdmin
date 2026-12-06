<?php

namespace app\admin\command;

use app\common\service\PlatformSchema as Schema;
use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\facade\Cache;
use think\facade\Db;

class PlatformSchema extends Command
{
    protected function configure()
    {
        $this->setName('schema:upgrade')->setDescription('补齐平台功能和密码存储结构');
    }

    protected function execute(Input $input, Output $output)
    {
        $connection = Db::connect();
        $connection->query('SELECT 1');
        (new Schema())->upgrade($connection->getPdo(), $connection->getConfig('prefix'));
        Cache::delete('__menu__');
        $output->info('平台数据库结构已更新');
        return 0;
    }
}
