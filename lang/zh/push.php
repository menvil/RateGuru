<?php

return [
    'menu' => '通知',
    'refused' => '无法开启通知，请稍后再试。',
    'settings' => [
        'title' => '通知',
        'lead' => '每天最多一条，在你当地时间的晚上发送。只有一行文字，不会有图片。',
        'unavailable' => '通知功能暂不可用。',
        'unsupported' => '此浏览器无法接收通知。',
        'ios_home_screen' => '在 iPhone 和 iPad 上，通知由添加到主屏幕的网站发送：先添加网站，从主屏幕打开它，再开启通知。',
        'blocked' => '此浏览器已屏蔽通知。要允许通知，请打开地址栏旁的网站设置，将“通知”设为“允许”。',
        'off' => '此设备上的通知已关闭。',
        'turn_on' => '开启通知',
        'on' => '已在此浏览器中开启。',
        'on_app' => '已在此应用中开启。',
        'paused_until' => '暂停至 :date。',
        'kinds_heading' => '你会收到什么',
        'pause' => '暂停 7 天',
        'resume' => '恢复',
        'turn_off' => '关闭此设备上的通知',
        'guest' => '这些选项仅保存在此设备上。登录后，就能在所有设备上保留这些设置，以及你的投票和结果。',
        'saved' => '已保存。',
        'turned_off' => '此设备上的通知已关闭。',
        'failed' => '出了点问题，请重试。',
    ],
    'kinds' => [
        'new_duel' => ['title' => '新对决', 'description' => '有新对决时通知你。'],
        'rematch' => ['title' => '再战一场', 'description' => '输给过你的对手准备好再战时通知你。'],
        'votes_waiting' => ['title' => '待关联的投票', 'description' => '你以访客身份投的票还未关联到账号时通知你。'],
        'come_back' => ['title' => '新鲜事', 'description' => '你有几天没来时通知你。'],
        'top_of_day' => ['title' => '今日热门', 'description' => '当天获得最多投票的帖子。'],
    ],
];
