<?php

return [
    'greeting' => 'Xin chào :name!',
    'salutation' => 'Trân trọng, :app',
    'fallback_greeting' => 'Xin chào!',
    'error_greeting' => 'Đã xảy ra lỗi.',
    'rights_reserved' => 'Bảo lưu mọi quyền.',
    'action_fallback' => 'Nếu nút “:action” không hoạt động, hãy sao chép liên kết này và dán vào thanh địa chỉ của trình duyệt:',

    'verify' => [
        'subject' => 'Xác nhận địa chỉ email của bạn',
        'line' => 'Vui lòng xác nhận địa chỉ email để hoàn tất thiết lập tài khoản.',
        'action' => 'Xác nhận địa chỉ email',
        'expires' => 'Tài khoản không được xác nhận trong vòng :days ngày kể từ khi đăng ký sẽ bị xóa.',
        'ignore' => 'Nếu bạn không tạo tài khoản, bạn không cần làm gì.',
    ],

    'reset' => [
        'subject' => 'Đặt lại mật khẩu của bạn',
        'line' => 'Chúng tôi đã nhận được yêu cầu đặt lại mật khẩu cho tài khoản của bạn.',
        'action' => 'Đặt lại mật khẩu',
        'expire' => 'Liên kết đặt lại mật khẩu này sẽ hết hạn sau :count phút.',
        'ignore' => 'Nếu bạn không yêu cầu đặt lại mật khẩu, bạn không cần làm gì.',
    ],

    'contact' => [
        'subject' => 'Tin nhắn mới từ trang web: :subject',
        'heading' => 'Tin nhắn mới từ biểu mẫu liên hệ',
        'name' => 'Tên',
        'email' => 'Địa chỉ email',
        'message_subject' => 'Chủ đề',
        'body' => 'Tin nhắn',
    ],

    'challenge_prize' => [
        'subject' => 'Giải thưởng của bạn từ :site đã sẵn sàng',
        'line' => 'Làm tốt lắm! Bạn đã hoàn thành thử thách “:challenge”. Đây là giải thưởng của bạn:',
        'action' => 'Xem giải thưởng',
    ],
    'email_changed' => [
        'subject' => 'Địa chỉ email của bạn trên :site đã được thay đổi',
        'line' => 'Địa chỉ email của tài khoản :site của bạn đã được đổi thành :email.',
        'not_you' => 'Nếu bạn không thực hiện thay đổi này, hãy đăng nhập và đổi lại địa chỉ cũ ngay. Nếu không đăng nhập được, hãy liên hệ với chúng tôi: :contact',
        'action' => 'Mở hồ sơ của bạn',
    ],

    'social' => [
        'account' => 'Tài khoản :provider: :email',
        'action' => 'Xem lại tài khoản đã liên kết',
        'connected' => [
            'subject' => ':provider đã được liên kết với tài khoản của bạn',
            'line' => 'Một tài khoản :provider đã được liên kết với tài khoản :site của bạn. Giờ đây bạn có thể dùng tài khoản này để đăng nhập.',
            'not_you' => 'Nếu bạn không thực hiện việc này, hãy mở hồ sơ và hủy liên kết tài khoản đó ngay.',
        ],
        'disconnected' => [
            'subject' => ':provider đã bị hủy liên kết khỏi tài khoản của bạn',
            'line' => 'Một tài khoản :provider đã bị hủy liên kết khỏi tài khoản :site của bạn. Tài khoản này không còn dùng để đăng nhập được nữa.',
            'not_you' => 'Nếu bạn không thực hiện việc này, hãy đăng nhập và kiểm tra các tài khoản đã liên kết cũng như mật khẩu của bạn.',
        ],
    ],
    'set_password' => [
        'subject' => 'Đặt mật khẩu của bạn',
        'line' => 'Bạn đã yêu cầu đặt mật khẩu cho tài khoản của mình. Sau khi đặt, bạn cũng có thể đăng nhập bằng email và mật khẩu.',
        'action' => 'Đặt mật khẩu',
        'expire' => 'Liên kết này sẽ hết hạn sau :count phút.',
    ],
];
