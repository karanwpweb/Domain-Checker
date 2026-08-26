import type { DomainCheck } from "./types";

export interface ExplanationLine {
  ok: boolean;
  text: string;
}

const number = (value: number | null | undefined) =>
  value === null || value === undefined ? "—" : value.toLocaleString("en-US");

const percent = (share: number | null | undefined) =>
  share === null || share === undefined ? "—" : `${(share * 100).toFixed(1)}%`;

/**
 * Builds the ✓/✕ decision explanation from task(20260819-055811).md §12. Reads only
 * the stored thresholds — never re-derives the verdict, so the UI can't disagree with
 * the backend's rules engine.
 */
export function explain(check: DomainCheck): ExplanationLine[] {
  const lines: ExplanationLine[] = [];
  const content = check.content_analysis;
  const metrics = check.metrics;
  const thresholds = check.qualification?.thresholds_used ?? {};

  if (content) {
    if (content.status === "found") {
      lines.push({
        ok: false,
        text: `Restricted content detected: ${content.category ?? "unknown"}`,
      });
      lines.push({
        ok: false,
        text: "Restricted content is a hard rejection — DR and traffic cannot override it.",
      });
      return lines;
    }

    lines.push(
      content.status === "not_found"
        ? { ok: true, text: "No restricted content found" }
        : { ok: false, text: `Content policy unclear (${content.reason})` },
    );
  }

  if (metrics) {
    const drMin = thresholds.dr_min;
    const usMin = thresholds.us_traffic_min;

    if (metrics.dr !== null) {
      lines.push({
        ok: drMin !== undefined ? metrics.dr >= drMin : true,
        text: `DR: ${metrics.dr}${drMin !== undefined ? ` (minimum: ${drMin})` : ""}`,
      });
    } else {
      lines.push({ ok: false, text: "DR: unavailable" });
    }

    if (metrics.us_traffic !== null) {
      lines.push({
        ok: usMin !== undefined ? metrics.us_traffic >= usMin : true,
        text: `US traffic: ${number(metrics.us_traffic)}${
          usMin !== undefined ? ` (minimum: ${number(usMin)})` : ""
        }`,
      });
    } else {
      lines.push({ ok: false, text: "US traffic: unavailable" });
    }

    if (metrics.worldwide_traffic !== null) {
      lines.push({
        ok: true,
        text: `Worldwide traffic: ${number(metrics.worldwide_traffic)}`,
      });
      lines.push({ ok: true, text: `US traffic share: ${percent(metrics.us_share)}` });
    } else {
      lines.push({
        ok: true,
        text: "Worldwide traffic: not fetched (only needed when DR is below the minimum)",
      });
    }
  }

  if (check.qualification?.exception_triggered) {
    lines.push({ ok: true, text: "Low-DR high-traffic exception passed" });
  }

  return lines;
}

export const REASON_LABELS: Record<string, string> = {
  dr_and_us_traffic_meet_minimum: "Domain meets both the DR and US-traffic minimums.",
  dr_and_traffic_below_threshold:
    "Metrics fall below the required thresholds and no exception applies.",
  low_dr_high_traffic_exception:
    "Manual approval is required for the low-DR high-traffic exception.",
  content_policy_unclear:
    "The crawler could not determine the site's content policy reliably.",
  dr_unavailable: "Domain Rating could not be retrieved — not a rejection.",
  us_traffic_unavailable: "US traffic could not be retrieved — not a rejection.",
  worldwide_traffic_unavailable:
    "Worldwide traffic could not be retrieved, so the exception could not be evaluated.",
  multi_topic_content_farm:
    "The site publishes across many unrelated subjects, which is the signature of a paid guest-post farm. Rejected on content grounds, so metrics cannot override it.",
  bot_protected_not_crawlable:
    "Non-crawlable — bot protected. The site blocked the crawler (Cloudflare, CAPTCHA or similar), so its content could not be read. Not a rejection: review the site manually.",
  crawl_timed_out:
    "The site did not respond in time, so its content could not be read. Worth re-running before reviewing manually.",
  site_unreachable:
    "The site could not be reached at all — DNS, TLS or server failure. Check the domain is live.",
  no_readable_content:
    "The site responded but served no readable content, so the content policy could not be judged.",
  sitemap_partially_read:
    "Part of the site's sitemap could not be read, so the content check covered only some of its pages. No restricted content was found in what was read — review manually or re-run.",
};

/**
 * Short status label for the reasons that describe *why* a check could not read a site,
 * as opposed to a qualification outcome. Shown as a badge so a reviewer scanning a queue
 * can see at a glance that a domain was never actually read.
 */
export const CRAWL_STATUS_LABELS: Record<string, string> = {
  bot_protected_not_crawlable: "Non-crawlable · bot protected",
  crawl_timed_out: "Non-crawlable · timed out",
  site_unreachable: "Non-crawlable · unreachable",
  no_readable_content: "Non-crawlable · no content",
  sitemap_partially_read: "Partly read · sitemap incomplete",
};

export function crawlStatusLabel(reason: string | null | undefined): string | null {
  if (!reason) return null;
  return CRAWL_STATUS_LABELS[reason] ?? null;
}

/**
 * Why the niche/content classifier could not run. These are operational faults the
 * team can act on — a billing problem in particular is invisible if it is reported
 * as a bare "Unavailable".
 */
export const CLASSIFIER_ERROR_LABELS: Record<string, string> = {
  anthropic_insufficient_credits:
    "Claude API credit exhausted — add credit to the Anthropic account to restore niche detection.",
  anthropic_rate_limited:
    "Claude API rate limit reached — this resolves on its own; re-run the check shortly.",
  anthropic_overloaded:
    "Claude API temporarily overloaded — re-run the check shortly.",
  anthropic_unauthorized:
    "Claude API key rejected — check the key in Settings.",
  anthropic_api_key_not_configured:
    "No Claude API key configured — add one in Settings to enable niche detection.",
  anthropic_unavailable: "Claude API could not be reached.",
  anthropic_request_failed: "The request to the Claude API failed.",
  anthropic_unparsable_response: "The Claude API returned an unreadable response.",
  no_evidence_to_classify: "The crawler retrieved no content to classify.",
};

/** Short form for tables, where the full sentence will not fit. */
export const CLASSIFIER_ERROR_SHORT: Record<string, string> = {
  anthropic_insufficient_credits: "Claude credit exhausted",
  anthropic_rate_limited: "Claude rate limited",
  anthropic_overloaded: "Claude overloaded",
  anthropic_unauthorized: "Claude key rejected",
  anthropic_api_key_not_configured: "No Claude key",
  anthropic_unavailable: "Claude unreachable",
  anthropic_request_failed: "Claude request failed",
  anthropic_unparsable_response: "Claude response unreadable",
  no_evidence_to_classify: "No content to classify",
};

export function classifierErrorLabel(error: string | null | undefined): string | null {
  if (!error) return null;
  return CLASSIFIER_ERROR_LABELS[error] ?? error;
}

export function classifierErrorShort(error: string | null | undefined): string | null {
  if (!error) return null;
  return CLASSIFIER_ERROR_SHORT[error] ?? "Niche unavailable";
}

/** True for faults an operator must fix, as opposed to transient ones. */
export function classifierErrorNeedsAction(error: string | null | undefined): boolean {
  return (
    error === "anthropic_insufficient_credits" ||
    error === "anthropic_unauthorized" ||
    error === "anthropic_api_key_not_configured"
  );
}

/** Human-readable names for the fixed niche taxonomy. */
export const NICHE_CATEGORY_LABELS: Record<string, string> = {
  software_development: "Software Development",
  web_design_development: "Web Design & Development",
  technology_general: "Technology (general)",
  marketing_seo: "Marketing & SEO",
  business_finance: "Business & Finance",
  ecommerce: "E-commerce",
  news_media: "News & Media",
  health_wellness: "Health & Wellness",
  food_cooking: "Food & Cooking",
  travel_lifestyle: "Travel & Lifestyle",
  home_garden: "Home & Garden",
  education: "Education",
  entertainment_sports: "Entertainment & Sports",
  other: "Other / unclassified",
};

export function nicheCategoryLabel(value: string | null): string | null {
  if (!value) return null;
  return NICHE_CATEGORY_LABELS[value] ?? value.replace(/_/g, " ");
}

export function describeReason(reason: string): string {
  if (reason.startsWith("restricted_content:")) {
    return `Restricted content detected (${reason.split(":")[1]}). This is a hard rejection.`;
  }
  if (reason.startsWith("approved_niche_relaxed_dr:")) {
    const category = nicheCategoryLabel(reason.split(":")[1]);
    return `Passed on the relaxed DR floor for approved niches (${category}). US traffic still had to meet the standard minimum.`;
  }
  return REASON_LABELS[reason] ?? reason;
}
