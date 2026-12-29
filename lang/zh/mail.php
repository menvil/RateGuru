<?php

return [
    'greeting' => ':name，您好！',
    'salutation' => '祝好，:app',
    'fallback_greeting' => '您好！',
    'error_greeting' => '出了点问题。',
    'rights_reserved' => '保留所有权利。',
    'action_fallback' => '如果“:action”按钮无法使用，请将此链接复制到浏览器中打开：',

    'verify' => [
        'subject' => '确认您的电子邮箱地址',
        'line' => '请确认您的电子邮箱地址，以完成账号设置。',
        'action' => '确认电子邮箱地址',
        'expires' => '注册后 :days 天内未确认的账号将被删除。',
        'ignore' => '如果您没有创建账号，则无需进行任何操作。',
    ],

    'reset' => [
        'subject' => '重置您的密码',
        'line' => '我们收到了重置您账号密码的请求。',
        'action' => '重置密码',
        'expire' => '此密码重置链接将在 :count 分钟后失效。',
        'ignore' => '如果这不是您本人的请求，无需进行任何操作。',
    ],

    'contact' => [
        'subject' => '新的网站留言：:subject',
        'heading' => '来自联系表单的新留言',
        'name' => '名字',
        'email' => '电子邮箱',
        'message_subject' => '主题',
        'body' => '消息',
    ],

    'challenge_prize' => [
        'subject' => '您在 :site 的奖品已准备好',
        'line' => '太棒了！您完成了挑战“:challenge”。这是您的奖品：',
        'action' => '查看奖品',
    ],
    'email_changed' => [
        'subject' => '您在 :site 的电子邮箱地址已更改',
        'line' => '您的 :site 账号的电子邮箱地址已更改为 :email。',
        'not_you' => '如果这不是您本人的操作，请登录并立即改回。如果无法登录，请联系我们：:contact',
        'action' => '打开您的个人资料',
    ],

    'social' => [
        'account' => ':provider 账号：:email',
        'action' => '查看已关联账号',
        'connected' => [
            'subject' => ':provider 已关联到您的账号',
            'line' => '有一个 :provider 账号已关联到您的 :site 账号，现在可以用它登录。',
            'not_you' => '如果这不是您本人的操作，请立即打开个人资料，取消关联该账号。',
        ],
        'disconnected' => [
            'subject' => ':provider 已与您的账号取消关联',
            'line' => '有一个 :provider 账号已与您的 :site 账号取消关联，此后无法再用它登录。',
            'not_you' => '如果这不是您本人的操作，请登录并检查您的已关联账号和密码。',
        ],
    ],
    'set_password' => [
        'subject' => '设置您的密码',
        'line' => '您请求为您的账号设置密码。设置完成后，您也可以使用电子邮箱和密码登录。',
        'action' => '设置密码',
        'expire' => '此链接将在 :count 分钟后失效。',
    ],
];
