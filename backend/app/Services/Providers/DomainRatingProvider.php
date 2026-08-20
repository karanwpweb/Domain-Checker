<?php

namespace App\Services\Providers;

interface DomainRatingProvider
{
    public function getDomainRating(string $domain): DomainRatingResult;
}
