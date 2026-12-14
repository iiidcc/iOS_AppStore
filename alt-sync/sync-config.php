<?php
// Fresh installs do not contact a source until an administrator chooses one.
return [
    'site_root'=>dirname(__DIR__), 'site_host'=>getenv('ALT_SYNC_SITE_HOST') ?: 'localhost',
    'source_url'=>getenv('ALT_SYNC_LEGACY_URL') ?: '', 'new_app_type'=>'1',
    'new_app_status'=>'normal','new_app_lock'=>'0','timeout_seconds'=>30,'max_json_bytes'=>20971520,'ca_file'=>'',
];
