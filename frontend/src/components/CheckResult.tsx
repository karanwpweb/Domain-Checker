"use client";

import {
  classifierErrorLabel,
  classifierErrorNeedsAction,
  classifierErrorShort,
  crawlStatusLabel,
  describeReason,
  nicheCategoryLabel,
} from "@/lib/explain";
import type { ContentAnalysis, DomainCheck, Metrics, Verdict } from "@/lib/types";
import { VerdictBadge } from "./VerdictBadge";

const num = (v: number | null | undefined) =>
  v === null || v === undefined ? "—" : v.toLocaleString("en-US");

const VERDICT_SUMMARY: Record<Verdict, string> = {
  pass: "Good to use for backlinks.",
  review: "Needs a human decision.",
  fail: "Do not use for backlinks.",
  error: "Could not check this domain.",
};

const PANEL: Record<Verdict, string> = {
  pass: "border-[color-mix(in_srgb,var(--pass)_30%,var(--rule))] bg-[var(--pass-bg)]",
  review: "border-[color-mix(in_srgb,var(--review)_30%,var(--rule))] bg-[var(--review-bg)]",
  fail: "border-[color-mix(in_srgb,var(--fail)_30%,var(--rule))] bg-[var(--fail-bg)]",
  error: "border-[var(--rule)] bg-[var(--surface-2)]",
};

export function CheckResult({ check }: { check: DomainCheck }) {
  const verdict = check.qualification?.automated_status;
  const metrics = check.metrics;
  const content = check.content_analysis;
  const reason = check.qualification
    ? describeReason(check.qualification.reason)
    : null;

  return (
    <div className="space-y-5">
      <section
        className={`rounded-2xl border p-5 sm:p-6 ${
          verdict ? PANEL[verdict] : "border-[var(--rule)] bg-[var(--surface-2)]"
        }`}
      >
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div className="min-w-0 space-y-2">
            <p className="break-all font-mono text-lg font-semibold tracking-tight sm:text-xl">
              {check.domain ?? check.raw_input}
            </p>
            {verdict && (
              <p className="text-sm text-[var(--ink-soft)]">{VERDICT_SUMMARY[verdict]}</p>
            )}
          </div>
          {verdict && <VerdictBadge verdict={verdict} large />}
        </div>

        {reason && (
          <p className="mt-4 text-sm font-medium leading-relaxed text-[var(--foreground)]">
            {reason}
          </p>
        )}

        {check.submitted_at && (
          <p className="mt-2 text-xs text-[var(--ink-faint)]">
            Checked {new Date(check.submitted_at).toLocaleString()}
          </p>
        )}
      </section>

      <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
        <Fact
          label="Category"
          value={content?.niche ?? "—"}
          hint={
            content?.classifier_error
              ? (classifierErrorShort(content.classifier_error) ?? undefined)
              : [nicheCategoryLabel(content?.niche_category ?? null), content?.niche_reason]
                  .filter(Boolean)
                  .join(" · ") || undefined
          }
        />
        <Fact
          label="Restricted"
          value={restrictedLabel(content)}
          tone={
            content?.status === "found"
              ? "bad"
              : content?.status === "unclear"
                ? "warn"
                : "ok"
          }
        />
        <Fact label="Domain Rating" value={metrics?.dr ?? "—"} hint={drHint(check, metrics)} />
        <Fact
          label="US traffic"
          value={metrics ? num(metrics.us_traffic) : "—"}
          hint={usHint(check, metrics, content)}
        />
      </div>

      {content?.classifier_error && (
        <p
          className={`rounded-xl border px-3.5 py-2.5 text-sm ${
            classifierErrorNeedsAction(content.classifier_error)
              ? "border-[color-mix(in_srgb,var(--fail)_35%,transparent)] bg-[var(--fail-bg)] text-[var(--fail)]"
              : "border-[var(--rule)] bg-[var(--surface-2)]/50 text-[var(--ink-soft)]"
          }`}
        >
          <span className="font-semibold">
            {classifierErrorNeedsAction(content.classifier_error)
              ? "Action needed · "
              : "Niche unavailable · "}
          </span>
          {classifierErrorLabel(content.classifier_error)}
          <span className="mt-1 block text-[var(--ink-soft)]">
            The verdict below used the keyword rules only — no AI second opinion was
            applied.
          </span>
        </p>
      )}

      {crawlStatusLabel(check.qualification?.reason) && (
        <p className="rounded-xl border border-[color-mix(in_srgb,var(--review)_35%,transparent)] bg-[var(--review-bg)] px-3.5 py-2.5 text-sm text-[var(--review)]">
          <span className="font-semibold uppercase tracking-[0.06em]">
            {crawlStatusLabel(check.qualification?.reason)}
          </span>
          <span className="mt-1 block text-[var(--ink-soft)]">
            The crawler never read this site, so no content judgement was possible. Metrics
            below were still fetched.
          </span>
        </p>
      )}

      {content?.is_multi_topic && (
        <p className="rounded-xl border border-[var(--rule)] bg-[var(--surface-2)]/50 px-3.5 py-2.5 text-sm text-[var(--ink-soft)]">
          <span className="font-semibold text-[var(--foreground)]">Multi-topic site.</span>{" "}
          {content.multi_topic_reason ??
            "Publishes across unrelated subjects, typical of a paid guest-post farm."}
        </p>
      )}

      {shouldShowException(check, metrics) && (
        <p className="rounded-xl border border-[var(--rule)] bg-[var(--surface-2)]/50 px-3.5 py-2.5 text-sm text-[var(--ink-soft)]">
          Low DR exception: worldwide {num(metrics?.worldwide_traffic)}, US share{" "}
          {metrics?.us_share == null ? "—" : `${(metrics.us_share * 100).toFixed(0)}%`}
        </p>
      )}

      {coverageLine(content) && (
        <p className="text-xs text-[var(--ink-faint)]">{coverageLine(content)}</p>
      )}

      {content?.status === "found" &&
        content.evidence_refs &&
        content.evidence_refs.length > 0 && (
          <details className="rounded-xl border border-[var(--rule)] px-3.5 py-2.5 text-sm">
            <summary className="cursor-pointer font-medium text-[var(--foreground)]">
              Evidence ({Math.min(content.evidence_refs.length, 5)} pages)
            </summary>
            <ul className="mt-2 max-h-28 space-y-1 overflow-y-auto font-mono text-xs">
              {content.evidence_refs.slice(0, 5).map((url) => (
                // Linked, not printed: the first thing a reviewer does with a rejection
                // is open the page and see the content for themselves.
                <li key={url} className="truncate">
                  <a
                    href={url}
                    target="_blank"
                    rel="noreferrer noopener"
                    className="text-[var(--accent)] hover:underline"
                  >
                    {url}
                  </a>
                </li>
              ))}
            </ul>
          </details>
        )}

      {check.manual_review && (
        <section className="rounded-xl border border-[var(--rule)] px-4 py-3">
          <p className="text-sm">
            <span className="text-[var(--ink-soft)]">Human decision: </span>
            <strong className="capitalize">{check.manual_review.decision}</strong>
            {check.manual_review.notes ? ` — ${check.manual_review.notes}` : ""}
          </p>
        </section>
      )}
    </div>
  );
}

function Fact({
  label,
  value,
  hint,
  tone,
}: {
  label: string;
  value: string | number;
  hint?: string;
  tone?: "ok" | "warn" | "bad";
}) {
  const valueClass =
    tone === "bad"
      ? "text-[var(--fail)]"
      : tone === "warn"
        ? "text-[var(--warn)]"
        : tone === "ok"
          ? "text-[var(--pass)]"
          : "text-[var(--foreground)]";

  return (
    <div className="rounded-xl border border-[var(--rule)] bg-[var(--surface)] px-3.5 py-3">
      <p className="text-[11px] font-medium uppercase tracking-[0.08em] text-[var(--ink-faint)]">
        {label}
      </p>
      <p className={`mt-1.5 text-base font-semibold capitalize ${valueClass}`}>{value}</p>
      {hint && <p className="mt-1 text-xs text-[var(--ink-faint)]">{hint}</p>}
    </div>
  );
}

/**
 * What the check actually read. "No restricted content found" is worth only as much as
 * the coverage behind it, and article pages are the part that reads words rather than
 * URLs — so a reviewer can see whether body text was examined at all.
 */
function coverageLine(content: ContentAnalysis | null | undefined): string | null {
  if (!content) return null;

  const urls = content.sitemap_urls_seen ?? 0;
  const articles = content.article_pages_read ?? 0;

  if (urls === 0 && articles === 0) return null;

  const parts: string[] = [];
  if (urls > 0) parts.push(`${urls.toLocaleString()} sitemap URLs`);
  if (articles > 0) parts.push(`${articles} article ${articles === 1 ? "page" : "pages"} read in full`);

  return `Scanned ${parts.join(" · ")}`;
}

function restrictedLabel(content: ContentAnalysis | null | undefined): string {
  if (!content) return "—";
  if (content.status === "found") return content.category ?? "Found";
  if (content.status === "unclear") return "Unclear";
  return "Clear";
}

function drHint(check: DomainCheck, metrics: Metrics | null | undefined): string | undefined {
  if (!metrics) return metricsSkipped(check) ?? undefined;
  if (metrics.dr === null) return "Unavailable";
  const min = check.qualification?.thresholds_used?.dr_min;
  if (min === undefined) return undefined;
  return metrics.dr >= min ? `Need ≥ ${min}` : `Below ${min}`;
}

function usHint(
  check: DomainCheck,
  metrics: Metrics | null | undefined,
  content: ContentAnalysis | null | undefined,
): string | undefined {
  if (!metrics) {
    if (content?.status === "found") return "Skipped after fail";
    return undefined;
  }
  if (metrics.us_traffic === null) return "Unavailable";
  const min = check.qualification?.thresholds_used?.us_traffic_min;
  if (min === undefined) return undefined;
  return metrics.us_traffic >= min ? `Need ≥ ${num(min)}` : `Below ${num(min)}`;
}

function metricsSkipped(check: DomainCheck): string | null {
  return check.content_analysis?.status === "found" ? "Skipped after fail" : null;
}

function shouldShowException(check: DomainCheck, metrics: Metrics | null | undefined): boolean {
  return Boolean(
    check.qualification?.exception_triggered ||
      (metrics && metrics.worldwide_traffic !== null),
  );
}
