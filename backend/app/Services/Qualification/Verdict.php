<?php

namespace App\Services\Qualification;

enum Verdict: string
{
    case Pass = 'pass';
    case Review = 'review';
    case Fail = 'fail';
    case Error = 'error';
}
