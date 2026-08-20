<?php

namespace App\Services\Qualification;

enum ContentStatus: string
{
    case Found = 'found';
    case NotFound = 'not_found';
    case Unclear = 'unclear';
}
