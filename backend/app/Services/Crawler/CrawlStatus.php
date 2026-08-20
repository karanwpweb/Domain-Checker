<?php

namespace App\Services\Crawler;

enum CrawlStatus: string
{
    case Completed = 'completed';
    case Blocked = 'blocked';
    case Timeout = 'timeout';
    case Error = 'error';
}
