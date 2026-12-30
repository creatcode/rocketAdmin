<?php

namespace app\admin\library;

use think\console\Input;
use think\console\Output;
use think\facade\Log;
use think\Model;
use Throwable;

/** 平台和租户后台共用的在线命令执行器。 */
final class CommandRunner
{
    /** 预览生成或删除范围，不把服务器绝对路径返回给网页。 */
    public static function preview(string $type, array $argv, bool $tenant = false): array
    {
        if ($type === 'crud') {
            $crud = $tenant ? new \app\admin\tenantcommand\Crud() : new \app\admin\command\Crud();
            $prefix = (string)\think\facade\Db::connect()->getConfig('prefix');
            return $crud->previewFiles($argv, $tenant ? 'tenant' : 'admin', $prefix);
        }
        $lines = [];
        if ($type === 'menu') {
            foreach ($argv as $arg) {
                if (strpos($arg, '--controller=') === 0) {
                    $lines[] = '菜单及操作：' . substr($arg, 13);
                }
            }
        }
        return $lines;
    }

    /** 按最终编码字节数限制预览、首次执行和历史重跑。 */
    public static function assertHistorySize(string $command, string $encoded): void
    {
        if (strlen($command) > 65535 || strlen($encoded) > 65535) {
            throw new \InvalidArgumentException('命令或参数超过 65535 字节');
        }
    }

    /** 区分历史记录写入失败和命令运行失败，避免向网页返回数据库异常详情。 */
    public static function saveHistory(Model $record, array $data = []): bool
    {
        try {
            // 旧表未升级时 ORM 可能静默丢弃新字段，须在实际执行前确认结构。
            if ($data) {
                self::assertHistorySize($data['command'], $data['params']);
                $query = $record->db();
                $connection = $query->getConnection();
                $fields = $connection->getFields($query->getTable());
                if (empty($data['admin_id']) || !isset($fields['admin_id'])) {
                    return false;
                }
                if ($connection->getConfig('type') === 'mysql') {
                    foreach (['params', 'command', 'content'] as $name) {
                        if (!in_array(strtolower($fields[$name]['type'] ?? ''), ['mediumtext', 'longtext'], true)) {
                            return false;
                        }
                    }
                }
            }
            return $record->save($data);
        } catch (Throwable $e) {
            Log::error('在线命令历史写入失败 ' . get_class($record) . ' ' . get_class($e) . ' ' . $e->getCode());
            return false;
        }
    }

    /** 运行调用方选定的命令类，返回执行状态和纯文本输出。 */
    public static function run(string $class, array $argv): array
    {
        $output = new class('buffer') extends Output {
            /** 保留消息文本，不向网页输出控制台样式标签。 */
            protected function block(string $style, string $message): void
            {
                $this->writeln($message);
            }
        };

        try {
            $command = new $class();
            $code = $command->run(new Input($argv), $output);
            if ($code !== 0) {
                $output->writeln('命令退出码：' . $code);
            }
            $success = $code === 0;
        } catch (Throwable $e) {
            $output->writeln($e->getMessage());
            $success = false;
        }

        return [$success, trim($output->fetch())];
    }
}
