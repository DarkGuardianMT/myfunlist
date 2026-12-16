<?php

declare(strict_types=1);

return [
    'login_ip' => ['limit' => 20, 'window' => 900],
    'login_account' => ['limit' => 10, 'window' => 900],
    'register_ip' => ['limit' => 10, 'window' => 3600],
    'discover_ip' => ['limit' => 60, 'window' => 60],
    'media_detail_ip' => ['limit' => 30, 'window' => 60],
    ...(require __DIR__ . '/resource_limits.php')['rates'],
    'tier_list_prepare_user' => ['limit' => 20, 'window' => 60],
    'tier_list_cover_user' => ['limit' => 30, 'window' => 60],
    'tier_cover_custom_minute' => ['limit' => 5, 'window' => 60],
    'tier_cover_custom_day' => ['limit' => 50, 'window' => 86400],
    'tier_cover_reset_minute' => ['limit' => 10, 'window' => 60],
    'tier_list_cover_download_ip' => ['limit' => 180, 'window' => 60],
    'list_share_ip' => ['limit' => 60, 'window' => 60],
    'public_profile_ip' => ['limit' => 60, 'window' => 60],
    'community_ip' => ['limit' => 60, 'window' => 60],
    'profile_availability_user' => ['limit' => 30, 'window' => 60],
    'password_user' => ['limit' => 10, 'window' => 900],
    'reset_request_ip' => ['limit' => 10, 'window' => 3600],
    'reset_queue_global' => ['limit' => 120, 'window' => 60],
    'reset_submit_ip' => ['limit' => 20, 'window' => 900],
    'verify_request_user' => ['limit' => 5, 'window' => 900],
    'verify_queue_global' => ['limit' => 20, 'window' => 600],
    'verify_submit_user' => ['limit' => 10, 'window' => 900],
    'reset_recipient_quarter_hour' => ['limit' => 1, 'window' => 900],
    'reset_recipient_day' => ['limit' => 3, 'window' => 86400],
    'verify_recipient_day' => ['limit' => 3, 'window' => 86400],
    // Reserveer binnen het dagtotaal capaciteit voor zowel herstellinks als resetmeldingen.
    'account_mail_verify_day' => ['limit' => 10, 'window' => 86400],
    'account_mail_reset_day' => ['limit' => 20, 'window' => 86400],
    'account_mail_notice_day' => ['limit' => 20, 'window' => 86400],
    'account_mail_total_day' => ['limit' => 50, 'window' => 86400],
];
