<?php
/**
 * 配置示例：复制为 config.php 后填写真实值。
 * config.php 已加入 .gitignore，请勿把真实密钥提交到公开仓库。
 */
return [
    'db' => [
        'host' => '127.0.0.1',
        'port' => 8889,
        'name' => 'smart_customer_service',
        'user' => 'root',
        'pass' => 'root',
        'charset' => 'utf8mb4',
    ],
    'spark' => [
        'endpoint' => 'https://maas-api.cn-huabei-1.xf-yun.com/v2/chat/completions',
        'model' => 'spark-x2.6-4b',
        'api_password' => 'YOUR_APIPASSWORD_HERE',
        'timeout' => 180,
        'temperature' => 0.7,
        'max_tokens' => 1024,
    ],
    'site' => [
        'name' => 'Smart Customer Service',
        'default_avatar' => 'assets/img/avatar.png',
    ],
];
