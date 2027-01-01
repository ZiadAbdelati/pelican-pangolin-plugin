<?php

return [
    'api_url' => env('PANGOLIN_API_URL', ''),
    'api_key' => env('PANGOLIN_API_KEY', ''),
    'org_id' => env('PANGOLIN_ORG_ID', ''),
    'site_id' => env('PANGOLIN_SITE_ID') !== null && env('PANGOLIN_SITE_ID') !== ''
        ? (int) env('PANGOLIN_SITE_ID')
        : null,
    'node_site_map' => env('PANGOLIN_NODE_SITE_MAP', ''),
    'label_ids' => env('PANGOLIN_LABEL_IDS', ''),
    'domain' => env('PANGOLIN_DOMAIN', ltrim((string) env('PANGOLIN_DOMAIN_SUFFIX', ''), '.')),
    'egg_tag' => env('PANGOLIN_EGG_TAG', 'pangolin'),
    'default_protocol' => env('PANGOLIN_DEFAULT_PROTOCOL', 'both'),
];
