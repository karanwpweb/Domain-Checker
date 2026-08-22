<?php

namespace App\Services\Qualification;

/**
 * Data already gathered for one domain check, handed to the engine post-crawl and
 * post-metric-fetch (or post-cache-hit). The engine itself does no I/O — see
 * PLAN.md §0 fix #1: the *caller* is responsible for skipping the metric fetch
 * entirely when $contentStatus is Found, but the engine still enforces the hard
 * override defensively even if metrics happen to be present (e.g. from a stale cache).
 */
final readonly class QualificationInput
{
    public function __construct(
        public ContentStatus $contentStatus,
        public ?string $contentCategory = null,
        public ?int $dr = null,
        public ?int $worldwideTraffic = null,
        public ?int $usTraffic = null,
        /**
         * The content layer's own reason string. Carried so an UNCLEAR verdict can say
         * *why* it could not be decided — "bot protected" and "policy unclear" both used
         * to collapse into one generic reason, which told a reviewer nothing.
         */
        public ?string $contentReason = null,
        /** NicheCategory value from the classifier; null when the AI layer did not run. */
        public ?string $nicheCategory = null,
        /** True when the classifier judged the site to cover many unrelated topics. */
        public bool $isMultiTopic = false,
    ) {
    }

    public function usShare(): ?float
    {
        if ($this->worldwideTraffic === null || $this->usTraffic === null || $this->worldwideTraffic === 0) {
            return null;
        }

        return $this->usTraffic / $this->worldwideTraffic;
    }
}
