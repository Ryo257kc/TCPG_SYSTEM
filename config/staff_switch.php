<?php

return [
    // 無効化すると切替欄・切替処理を停止し、切替セッションは再ログインを要求する。
    'enabled' => env('STAFF_SWITCH_ENABLED', true),
];
