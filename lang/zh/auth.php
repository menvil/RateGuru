<?php

return [
    'failed' => '您输入的登录信息与我们的记录不符。',
    'password' => '密码错误。',
    'throttle' => '登录尝试次数过多，请在 :seconds 秒后重试。',
    'username_unavailable' => '无法生成唯一的用户名，请尝试其他名称。',
    'session_ended' => '由于此账号的登录信息已更改，您的会话已结束。请重新登录。',

    'prompts' => [
        'no_account' => '还没有账号？',
        'have_account' => '已有账号？',
        'remembered_password' => '想起密码了？',
    ],

    'fields' => [
        'name' => '姓名',
        'username' => '用户名',
        'email' => '电子邮箱',
        'password' => '密码',
        'password_confirmation' => '确认密码',
    ],

    'login' => [
        'title' => '登录',
        'action' => '登录',
        'remember' => '记住我',
        'forgot_password' => '忘记密码？',
    ],

    'register' => [
        'title' => '注册',
        'action' => '注册',
        'refused' => '无法完成注册，请稍后重试。',
        'javascript_required' => '安全检查未能加载。请启用 JavaScript 或刷新页面以完成注册。',
        'age_terms' => '我已年满 18 岁，并接受:terms和:privacy。',
        'age_terms_required' => '请确认你已年满 18 岁，并接受使用条款和隐私政策。',
        'terms_link' => '使用条款',
        'privacy_link' => '隐私政策',
    ],

    'divider' => '或',

    'email_first' => [

        'continue' => '继续',

        'change' => '更改',

        'signs_in_with' => '此邮箱通过 :provider 登录。',

        'failed' => '无法检查此邮箱，请重试。',

        'too_many' => '尝试次数过多，请等待一分钟后重试。',

    ],

    'forgot_password' => [
        'title' => '重置密码',
        'intro' => '忘记密码？没关系。只需告诉我们您的电子邮箱地址，我们会向您发送一封包含密码重置链接的邮件，您可以通过该链接设置新密码。',
        'action' => '发送密码重置链接',
    ],

    'reset_password' => [
        'action' => '重置密码',
    ],

    'confirm_password' => [
        'intro' => '这是应用的安全区域。请在继续之前确认您的密码。',
        'action' => '确认',
    ],

    'confirm_identity' => [
        'intro' => '为了您的安全，请确认是您本人：使用与您的个人资料关联的账号重新登录。',
        'continue_with' => '使用 :provider 继续',
        'mismatch' => '该 :provider 账号不是与您的个人资料关联的账号。',
        'no_method' => '您的账号没有密码，目前也没有可用的登录方式。请先设置密码——我们会通过电子邮件向您发送链接。',
        'confirmed' => '已确认。现在可以继续了。',
    ],

    'verify_email' => [
        'intro' => '感谢注册！开始使用之前，请点击我们刚刚发送到您邮箱的链接，验证您的电子邮箱地址。如果您没有收到邮件，我们很乐意再发送一封。',
        'link_sent' => '新的确认链接已发送到您当前的电子邮箱地址。',
        'resend' => '重新发送验证邮件',
        'confirmed' => '您的电子邮箱地址已确认。',
        'link_expired' => '此确认链接已过期，请在下方申请新的链接。',
        'throttled' => '您可以在 :minutes 分钟后申请新链接。',
        'notice_changed_address' => '请确认您的新电子邮箱地址 :email，才能发帖、评论、投票和关注他人。如果没有链接，请申请新的链接。',
    ],

    'social' => [
        'continue_with' => '使用 :provider 继续',
        'age_terms' => '继续即表示你确认已年满 18 岁，并接受:terms和:privacy。',
        'unavailable' => '目前无法使用 :provider 登录。',
        'unavailable_notice' => ':provider 登录已关闭。如果您之前使用 :provider 登录，请为账号设置密码——我们会通过邮件向您发送链接。',
        'unavailable_set_password' => '设置密码',
        'cancelled' => '已取消使用 :provider 登录，请重试。',
        'failed' => '无法使用 :provider 为您登录，请重试。',
        'expired' => '您的 :provider 登录在完成前已过期，请重新开始。',
        'email_missing' => '您的 :provider 账号未提供电子邮箱地址，因此无法用于登录。',
        'email_taken' => '此 :provider 账号的电子邮箱地址已属于另一个 :site 账号。请登录该账号，并在那里关联 :provider。',
        'link_expired' => '您的账号关联会话已过期或已更改，请重新开始关联账号。',
        'already_signed_in' => '您已登录。如需同时使用 :provider 登录，请在“已关联账号”中进行关联。',
        'already_linked' => '此 :provider 账号已关联到其他账号。',
        'provider_already_linked' => '您的账号已关联到另一个 :provider 账号。',
        'pending_link' => '此电子邮箱地址已注册账号。请使用之前的方式登录（使用密码或其他社交账号），您的 :provider 账号将自动关联。',
        'password_removed' => '您的电子邮箱已通过 :provider 验证。此前为该电子邮箱地址设置的密码已被移除——您可以在个人资料中设置新密码。',
        'address_unconfirmed' => '请先确认您的电子邮箱地址，然后再关联 :provider。',
    ],
];
