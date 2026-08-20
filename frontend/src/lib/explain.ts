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
};

export function describeReason(reason: string): string {
  if (reason.startsWith("restricted_content:")) {
    return `Restricted content detected (${reason.split(":")[1]}). This is a hard rejection.`;
  }
  return REASON_LABELS[reason] ?? reason;
}
