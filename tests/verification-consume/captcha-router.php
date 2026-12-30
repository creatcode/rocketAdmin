<?php

// 只在临时目录启动的本地测试服务中引导框架。
if (PHP_SAPI !== 'cli-server' || getenv('FA_CAPTCHA_TEST') !== getcwd() || $_SERVER['REMOTE_ADDR'] !== '127.0.0.1') {
    exit;
}
$runtime = getcwd();
$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$app = new \think\App($runtime);
$app->bind('request', \app\Request::class);
$app->config->set(['default' => 'file', 'stores' => ['file' => ['type' => 'File', 'path' => $runtime . '/cache/']]], 'cache');
$app->config->set(['default' => 'file', 'channels' => ['file' => ['type' => 'File', 'path' => $runtime . '/log/']]], 'log');
$app->initialize();
require_once $root . '/app/common.php';
$app->setNamespace('app\api');
$app->http->name('api');
$app->config->set(['type' => 'file', 'name' => 'FA_TEST', 'path' => $runtime . '/session/', 'expire' => 600], 'session');
$app->config->set(['codeSet' => 'a', 'length' => 4], 'captcha');
$app->config->set(['user_api_captcha' => true], 'rocket');
$app->config->set(['uploadurl' => '/upload', 'cdnurl' => '', 'maxsize' => '1M', 'mimetype' => 'png',
    'chunking' => false, 'chunksize' => 0, 'savekey' => '', 'multiple' => false], 'upload');
$app->config->set(['default' => 'sqlite', 'connections' => ['sqlite' => [
    'type' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'fields_cache' => false,
]]], 'database');
// 校验通过后在发送频率检查处停止，不连接外部服务。
$db = $app->db->connect();
$db->execute('CREATE TABLE ems (id INTEGER PRIMARY KEY, email TEXT, event TEXT, createtime INTEGER)');
$db->execute("INSERT INTO ems VALUES (1, 'sample@example.org', 'register', " . time() . ")");
(new \think\captcha\CaptchaService($app))->boot();
$app->route->get('common/captcha', 'Common/captcha');
$app->route->post('ems/send', 'Ems/send');
$app->route->post('sms/send', 'Sms/send');
$app->route->post('sms/check', 'Sms/check');
$app->route->post('ems/check', 'Ems/check');
$app->route->post('validate/check_sms_correct', 'Validate/check_sms_correct');
$app->route->post('validate/check_ems_correct', 'Validate/check_ems_correct');
$response = $app->http->run();
$response->send();
$app->http->end($response);
