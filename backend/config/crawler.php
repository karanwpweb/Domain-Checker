<?php

return [

    // spec §17/§11 "Maximum crawl depth/pages" — settings-editable later, env default for now.
    'max_pages' => env('CRAWLER_MAX_PAGES', 15),

    'timeout_seconds' => env('CRAWLER_TIMEOUT_SECONDS', 10),

    'user_agent' => env('CRAWLER_USER_AGENT', 'DomainCheckerBot/1.0 (+backlink qualification)'),

    // Fetched directly rather than discovered by following nav links — cheaper and more
    // reliable than parsing arbitrary site navigation for these specific page types
    // (spec §4/§17: Write for Us, Guest Post, Contributor, Sponsored Content, Advertise,
    // Editorial Policy, About).
    'policy_page_slugs' => [
        'write-for-us', 'write-for-us/', 'guest-post', 'guest-posting', 'contribute',
        'contributors', 'sponsored-content', 'sponsored-post', 'advertise', 'advertising',
        'editorial-policy', 'editorial-guidelines', 'about', 'about-us',
    ],

    'max_excerpt_length' => 2000,
];
